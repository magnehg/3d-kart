<?php
/**
 * Loggen og tilstanden i oppdatering/tilstand/ (sperret i .htaccess):
 *   logg.txt          én linje per hendelse, uten hemmeligheter og uten stier utenfor områdene
 *   status.json       siste resultat, vist på GET-siden: versjon, tid, resultat
 *   <omrade>.json     installert versjon og listen over filene oppdatereren la ut (brukes til å slette filer neste gang)
 *   forside.json      versjonen av forsiden
 *   siste.json        levering (X-GitHub-Delivery) og resultat for siste jobb, så testen ser når den er ferdig
 *   journal.json      finnes bare mens filene skrives: sikkerhetskopiene og filene per område, så en jobb som ble
 *                     avbrutt (PHP stoppet), kan rulles tilbake av neste jobb
 *   las               låsefilen
 */
declare(strict_types=1);

defined('OPPDATERING') || exit;

/** Fjerner hemmelighetene fra en tekst (vern i tillegg til at de aldri sendes inn). */
function opp_sladd(string $tekst): string
{
    static $hemmelige = null;
    if ($hemmelige === null) {
        $k = opp_konfig();
        $hemmelige = array_values(array_filter([$k['hemmelighet'], $k['token']], fn ($v) => strlen($v) >= 4));
    }
    foreach ($hemmelige as $h) $tekst = str_replace($h, '***', $tekst);
    // Ting som ser ut som tokener fra GitHub, og stier på webhotellet
    $tekst = (string) preg_replace('/\b(gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,})\b/', '***', $tekst);
    $tekst = str_replace(opp_webrot(), '…', $tekst);
    return $tekst;
}

/** Skriver en linje i logg.txt. Loggen kortes ned til de siste ca. 2000 linjene når den blir stor. */
function opp_logg(string $tekst, string $levering = ''): void
{
    try {
        opp_sikker_mappe(opp_tilstandmappe());
    } catch (Throwable) {
        return;
    }
    $fil = opp_tilstandmappe() . '/logg.txt';
    $linje = date('Y-m-d H:i:s') . ($levering !== '' ? " [$levering]" : '') . ' ' . str_replace(["\r", "\n"], ' ', opp_sladd($tekst)) . "\n";
    @file_put_contents($fil, $linje, FILE_APPEND | LOCK_EX);
    if (@filesize($fil) > 512 * 1024) {
        $linjer = @file($fil) ?: [];
        @file_put_contents($fil, implode('', array_slice($linjer, -2000)), LOCK_EX);
    }
}

function opp_les_json(string $navn): array
{
    $fil = opp_tilstandmappe() . "/$navn.json";
    $d = is_file($fil) ? json_decode((string) @file_get_contents($fil), true) : null;
    return is_array($d) ? $d : [];
}

/** Skriver tilstandsfilen via en midlertidig fil og rename. */
function opp_skriv_json(string $navn, array $data): void
{
    opp_sikker_mappe(opp_tilstandmappe());
    $fil = opp_tilstandmappe() . "/$navn.json";
    $tmp = $fil . '.ny';
    if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n") === false || !@rename($tmp, $fil)) {
        @unlink($tmp);
        throw new RuntimeException("Fikk ikke skrevet tilstanden ($navn).");
    }
}

/** Versjonen som er installert i området (tilstand/<omrade>.json, ellers KART4_VERSJON i <omrade>/api.php), eller null. */
function opp_installert(string $omrade): ?string
{
    $t = opp_les_json($omrade);
    if (is_string($t['versjon'] ?? null)) return $t['versjon'];
    $api = opp_webrot() . "/$omrade/api.php";
    if (is_file($api) && preg_match("/KART4_VERSJON\\s*=\\s*'([0-9]+(?:\\.[0-9]+)+)'/", (string) @file_get_contents($api), $m)) return $m[1];
    return null;
}

/** Den installerte versjonen per område og av forsiden (null = ukjent), til statussiden. */
function opp_installerte(array $k): array
{
    $ut = [];
    foreach ($k['omrader'] as $o) $ut[$o] = opp_installert($o);
    if ($k['forside']) {
        $f = opp_les_json('forside')['versjon'] ?? null;
        $ut['forsiden'] = is_string($f) ? $f : null;
    }
    return $ut;
}

/** Resultatet av siste jobb: resultat er pagar | lagt_ut | ingen_endring | avvist | feil | opptatt. */
function opp_status(string $levering, string $versjon, string $resultat, string $melding): void
{
    $d = ['versjon' => $versjon, 'tid' => date('c'), 'resultat' => $resultat];
    try {
        opp_skriv_json('status', $d);
        if ($resultat === 'pagar') return;
        opp_skriv_json('siste', ['levering' => $levering, 'versjon' => $versjon, 'resultat' => $resultat, 'melding' => opp_sladd($melding), 'tid' => date('c')]);
    } catch (Throwable $e) {
        opp_logg('Fikk ikke lagret statusen: ' . $e->getMessage(), $levering);
    }
}
