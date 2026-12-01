<?php
/**
 * Jobben: henter utgivelsen, sjekker den og legger den ut i områdene og forsiden, med sikkerhetskopi og tilbakerulling.
 *
 *   1. Låsen (tilstand/las): bare én oppdatering om gangen; en ny venter høyst las_vent sekunder.
 *   2. Hva som skal gjøres: områder der versjonen er nyere enn den installerte (tilstand/<omrade>.json, ellers
 *      KART4_VERSJON i <omrade>/api.php), og forsiden. Samme versjon gjør ingenting; en eldre legges ikke inn.
 *   3. Alt lastes ned og sjekkes (sjekksum og zip) før noe endres.
 *   4. Per område: sikkerhetskopi (zip) i sikkerhetskopier/, så skrives bare filer som er endret (midlertidig fil og rename),
 *      og filer oppdatereren selv la ut forrige gang, men som ikke er med nå, slettes. Så forsiden.
 *   5. Feiler noe underveis, rulles alle områdene (og forsiden) tilbake fra sikkerhetskopiene.
 *   6. Mens filene skrives, står sikkerhetskopiene og fillistene i tilstand/journal.json. Blir PHP stoppet midt i
 *      (tidsgrensen, minnet, en omstart), finner neste jobb journalen og ruller tilbake før den gjør noe annet.
 */
declare(strict_types=1);

defined('OPPDATERING') || exit;

/** Sletter de eldste sikkerhetskopiene som passer med mønsteret, så BEHOLD_KOPIER blir igjen. */
function opp_rydd_kopier(string $monster): void
{
    $alle = array_values(array_filter(scandir(opp_kopimappe()) ?: [], fn ($f) => preg_match($monster, $f) === 1));
    sort($alle);
    foreach (array_slice($alle, 0, max(0, count($alle) - BEHOLD_KOPIER)) as $gammel) @unlink(opp_kopimappe() . "/$gammel");
}

function opp_tidsmerke(): string
{
    $t = microtime(true);
    return date('Ymd-His', (int) $t) . '-' . sprintf('%06d', (int) (($t - floor($t)) * 1e6));
}

/** Alle filene i mappen som oppdatereren kan røre (ikke opp_urort()): [sti inne i mappen]. Symlenker følges ikke. */
function opp_filer_i(string $mappe): array
{
    $ut = [];
    if (!is_dir($mappe)) return $ut;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mappe, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isLink() || !$f->isFile()) continue;
        $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($mappe) + 1));
        if (!opp_urort($rel)) $ut[] = $rel;
    }
    sort($ut);
    return $ut;
}

/** Sikkerhetskopi av området som zip. Gir filnavnet, eller null når det ikke er noe å ta kopi av. */
function opp_kopi_omrade(string $omrade, string $mappe): ?string
{
    $filer = opp_filer_i($mappe);
    if (!$filer) return null;
    opp_sikker_mappe(opp_kopimappe());
    $fil = opp_kopimappe() . "/$omrade-" . opp_tidsmerke() . '.zip';
    $z = new ZipArchive();
    if ($z->open($fil, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException("Fikk ikke laget sikkerhetskopien av $omrade.");
    foreach ($filer as $rel) {
        if (!$z->addFile("$mappe/$rel", $rel)) { $z->close(); @unlink($fil); throw new RuntimeException("Fikk ikke tatt med $rel i sikkerhetskopien av $omrade."); }
        // Uten komprimering: de fleste filene er bilder som ikke blir mindre, og det sparer det meste av tiden
        $z->setCompressionName($rel, ZipArchive::CM_STORE);
    }
    if (!$z->close()) { @unlink($fil); throw new RuntimeException("Fikk ikke skrevet sikkerhetskopien av $omrade."); }
    return $fil;
}

/** Lager mappene ned til $mappe under $rot og fører de nye i $nye (for tilbakerulling). */
function opp_lag_mapper(string $rot, string $rel, array &$nye): void
{
    $sti = $rot;
    foreach (explode('/', $rel) as $ledd) {
        if ($ledd === '') continue;
        $sti .= "/$ledd";
        if (is_link($sti)) throw new RuntimeException("En mappe i området er en symlenke ($rel).");
        if (is_dir($sti)) continue;
        if (file_exists($sti) || !@mkdir($sti, 0755)) throw new RuntimeException("Fikk ikke laget mappen $rel.");
        $nye[] = $sti;
    }
}

/** Ligger $sti (som kanskje ikke finnes ennå) i mappen $ekte (en realpath)? Mappene på veien må finnes. */
function opp_inne_i(string $sti, string $ekte): bool
{
    $foreldre = realpath(dirname($sti));
    return $foreldre !== false && ($foreldre === $ekte || str_starts_with($foreldre, $ekte . DIRECTORY_SEPARATOR));
}

/**
 * Legger ut zipen i områdets mappe. $j er journalen (fylles underveis, så en feil midt i kan rulles tilbake):
 * ['omrade', 'mappe', 'kopi', 'nye' => [rel], 'endret' => [rel], 'slettet' => [rel], 'mapper' => [abs], 'filer' => [rel]].
 * $etterKopi($j) kalles når sikkerhetskopien er laget, før noe endres (til journal.json på disken).
 */
function opp_legg_ut_omrade(string $omrade, ZipArchive $z, array $filer, array &$j, ?callable $etterKopi = null): void
{
    $rot = opp_webrot();
    $mappe = "$rot/$omrade";
    $j = ['omrade' => $omrade, 'mappe' => $mappe, 'kopi' => null, 'nye' => [], 'endret' => [], 'slettet' => [], 'mapper' => [], 'filer' => [], 'urort' => 0,
        'plan' => array_values(array_filter($filer, fn ($rel) => !opp_urort($rel)))];
    if (is_link($mappe)) throw new RuntimeException("Mappen $omrade er en symlenke.");
    $j['kopi'] = opp_kopi_omrade($omrade, $mappe);
    if ($etterKopi) $etterKopi($j);
    opp_lag_mapper($rot, $omrade, $j['mapper']);
    $ekte = realpath($mappe);
    if ($ekte === false) throw new RuntimeException("Fant ikke mappen $omrade.");

    foreach ($filer as $i => $rel) {
        if (opp_urort($rel)) { $j['urort']++; continue; }
        $j['filer'][] = $rel;
        $mal = "$mappe/$rel";
        $dir = dirname($rel);
        if ($dir !== '.') opp_lag_mapper($mappe, $dir, $j['mapper']);
        if (!opp_inne_i($mal, $ekte)) throw new RuntimeException("$rel havner utenfor området.");
        if (is_link($mal)) throw new RuntimeException("$rel er en symlenke på webhotellet.");
        if (file_exists($mal) && !is_file($mal)) throw new RuntimeException("$rel er ikke en vanlig fil på webhotellet.");
        // Størrelsen zipen oppgir (sjekket mot MAKS_FIL og MAKS_UTPAKKET i opp_sjekk_zip). Bytene telles også mens
        // filen pakkes ut, så en zip som oppgir feil størrelse, ikke kan fylle disken.
        $st = $z->statIndex($i);
        $oppgitt = is_array($st) ? (int) $st['size'] : -1;
        if ($oppgitt < 0 || $oppgitt > MAKS_FIL) throw new RuntimeException("Zipen har en ugyldig størrelse for $rel.");
        $inn = $z->getStream($z->getNameIndex($i));
        if (!$inn) throw new RuntimeException("Fikk ikke lest $rel fra zipen.");
        $tmp = $mal . '.oppdatering-ny';
        $ut = @fopen($tmp, 'wb');
        if (!$ut) { fclose($inn); throw new RuntimeException("Fikk ikke skrevet $rel."); }
        $h = hash_init('sha256');
        $ok = true;
        $lest = 0;
        while (!feof($inn)) {
            $bit = fread($inn, 1 << 16);
            if ($bit === false) { $ok = false; break; }
            $lest += strlen($bit);
            if ($lest > $oppgitt) { $ok = false; break; }
            hash_update($h, $bit);
            if (fwrite($ut, $bit) !== strlen($bit)) { $ok = false; break; }
        }
        fclose($inn);
        $ok = fclose($ut) && $ok;
        if ($ok && $lest !== $oppgitt) $ok = false;
        if (!$ok) {
            @unlink($tmp);
            throw new RuntimeException($lest !== $oppgitt ? "$rel i zipen har en annen størrelse enn zipen oppgir." : "Fikk ikke skrevet $rel.");
        }
        $fantes = is_file($mal);
        if ($fantes && hash_equals((string) hash_file('sha256', $mal), hash_final($h))) { @unlink($tmp); continue; } // uendret
        if (!@rename($tmp, $mal)) { @unlink($tmp); throw new RuntimeException("Fikk ikke skrevet $rel."); }
        $j[$fantes ? 'endret' : 'nye'][] = $rel;
    }

    // Filer som oppdatereren la ut i forrige utgivelse, men som ikke er med nå. Første gang (ingen liste) slettes ingenting.
    $forrige = opp_les_json($omrade)['filer'] ?? null;
    if (is_array($forrige)) {
        $nye = array_flip($j['filer']);
        foreach ($forrige as $rel) {
            if (!is_string($rel) || isset($nye[$rel]) || !opp_trygg_sti($rel) || opp_urort($rel)) continue;
            $mal = "$mappe/$rel";
            if (is_link($mal) || !is_file($mal)) continue;
            // Mappene på veien kan være gjort om til symlenker ut av området siden sist
            if (!opp_inne_i($mal, $ekte)) { opp_logg("$omrade: $rel ligger ikke lenger inne i området og er ikke slettet."); continue; }
            if (!@unlink($mal)) throw new RuntimeException("Fikk ikke slettet $rel.");
            $j['slettet'][] = $rel;
        }
    }
}

/** Ruller tilbake ett område fra journalen. Gir antall feil. */
function opp_rull_tilbake(array $j, string $levering): int
{
    $feil = 0;
    $mappe = $j['mappe'];
    foreach ($j['nye'] as $rel) if (!@unlink("$mappe/$rel")) $feil++;
    $gjenopprett = array_merge($j['endret'], $j['slettet']);
    if ($gjenopprett) {
        $z = new ZipArchive();
        if ($j['kopi'] === null || $z->open($j['kopi']) !== true) {
            opp_logg("Tilbakerulling av {$j['omrade']}: fant ikke sikkerhetskopien.", $levering);
            return $feil + count($gjenopprett);
        }
        foreach ($gjenopprett as $rel) {
            $innhold = $z->getFromName($rel);
            $mal = "$mappe/$rel";
            $tmp = $mal . '.oppdatering-ny';
            if (!is_string($innhold) || @file_put_contents($tmp, $innhold) === false || !@rename($tmp, $mal)) { @unlink($tmp); $feil++; }
        }
        $z->close();
    }
    foreach (array_reverse($j['mapper']) as $dir) @rmdir($dir); // bare tomme mapper forsvinner
    return $feil;
}

/** Skriver forsiden til webroten. Gir journalen ['kopi', 'fantes'] for tilbakerulling; $foer($j) kalles før den skrives. */
function opp_legg_ut_forside(string $fil, ?callable $foer = null): array
{
    $mal = opp_webrot() . '/index.html';
    $j = ['kopi' => null, 'fantes' => is_file($mal), 'endret' => false];
    $ny = (string) file_get_contents($fil);
    if ($j['fantes'] && hash_equals((string) hash_file('sha256', $mal), hash('sha256', $ny))) return $j;
    if ($j['fantes']) {
        opp_sikker_mappe(opp_kopimappe());
        $j['kopi'] = opp_kopimappe() . '/forside-' . opp_tidsmerke() . '.html';
        if (!@copy($mal, $j['kopi'])) throw new RuntimeException('Fikk ikke tatt sikkerhetskopi av forsiden.');
    }
    if ($foer) $foer($j);
    $tmp = $mal . '.oppdatering-ny';
    if (@file_put_contents($tmp, $ny) === false || !@rename($tmp, $mal)) { @unlink($tmp); throw new RuntimeException('Fikk ikke skrevet forsiden.'); }
    $j['endret'] = true;
    return $j;
}

function opp_rull_tilbake_forside(array $j): bool
{
    if (!$j['endret']) return true;
    $mal = opp_webrot() . '/index.html';
    if (!$j['fantes']) return @unlink($mal);
    return $j['kopi'] !== null && @copy($j['kopi'], $mal . '.oppdatering-ny') && @rename($mal . '.oppdatering-ny', $mal);
}

/** Tar låsen. Gir filhåndtaket, eller null når en annen oppdatering holder den lenger enn $vent sekunder. */
function opp_las(int $vent)
{
    opp_sikker_mappe(opp_tilstandmappe());
    $las = fopen(opp_tilstandmappe() . '/las', 'c');
    if (!$las) throw new RuntimeException('Fikk ikke åpnet låsefilen.');
    $slutt = microtime(true) + $vent;
    do {
        if (flock($las, LOCK_EX | LOCK_NB)) return $las;
        usleep(250000);
    } while (microtime(true) < $slutt);
    fclose($las);
    return null;
}

/** Skriver journal.json: det som trengs for å rulle tilbake om PHP stoppes midt i (bare filnavn, ingen stier). */
function opp_skriv_journal(string $versjon, string $levering, array $journaler, ?array $forside): void
{
    $omrader = [];
    foreach ($journaler as $j) {
        $omrader[] = ['omrade' => $j['omrade'], 'kopi' => $j['kopi'] !== null ? basename($j['kopi']) : null, 'plan' => $j['plan']];
    }
    opp_skriv_json('journal', ['versjon' => $versjon, 'levering' => $levering, 'tid' => date('c'), 'omrader' => $omrader,
        'forside' => $forside !== null ? ['kopi' => $forside['kopi'] !== null ? basename($forside['kopi']) : null, 'fantes' => $forside['fantes']] : null]);
}

function opp_slett_journal(): void
{
    $fil = opp_tilstandmappe() . '/journal.json';
    if (is_file($fil) && !@unlink($fil)) throw new RuntimeException('Fikk ikke slettet journalen.');
}

/** Sletter midlertidige filer (<fil>.oppdatering-ny) under $mappe. Symlenker følges ikke. */
function opp_rydd_midlertidige(string $mappe): void
{
    if (!is_dir($mappe) || is_link($mappe)) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($mappe, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if (!$f->isLink() && $f->isFile() && str_ends_with($f->getFilename(), '.oppdatering-ny')) @unlink($f->getPathname());
    }
}

/**
 * Finnes journal.json, ble forrige jobb stoppet mens filene ble skrevet. Områdene (og forsiden) som ikke fikk ny tilstand,
 * rulles tilbake til sikkerhetskopien. Rydder også midlertidige filer. Gir antall feil; journalen slettes bare uten feil.
 */
function opp_gjenopprett_avbrutt(string $levering): int
{
    $rot = opp_webrot();
    foreach (glob(opp_kopimappe() . '/*.zip.*') ?: [] as $f) if (is_file($f)) @unlink($f); // sikkerhetskopier libzip ikke ble ferdig med
    @unlink("$rot/index.html.oppdatering-ny");
    $jn = opp_les_json('journal');
    $omrader = is_array($jn['omrader'] ?? null) ? $jn['omrader'] : [];
    if (!$jn) {
        foreach (opp_konfig()['omrader'] as $o) opp_rydd_midlertidige("$rot/$o");
        return 0;
    }
    $versjon = (string) ($jn['versjon'] ?? '?');
    opp_logg("Forrige jobb ($versjon) ble avbrutt mens filene ble skrevet; ruller tilbake.", $levering);
    $feil = 0;
    foreach ($omrader as $o) {
        $omrade = (string) ($o['omrade'] ?? '');
        if (!in_array($omrade, opp_konfig()['omrader'], true)) continue;
        $mappe = "$rot/$omrade";
        opp_rydd_midlertidige($mappe);
        if ((opp_les_json($omrade)['versjon'] ?? null) === $versjon) continue; // ble ferdig før jobben stoppet
        $ekte = is_dir($mappe) && !is_link($mappe) ? realpath($mappe) : false;
        if ($ekte === false) continue;
        $kopi = is_string($o['kopi'] ?? null) && preg_match('/^[a-z0-9-]+-\d{8}-\d{6}-\d{6}\.zip$/D', $o['kopi']) ? opp_kopimappe() . '/' . $o['kopi'] : null;
        $iKopi = [];
        if ($kopi !== null) {
            $z = new ZipArchive();
            if ($z->open($kopi, ZipArchive::RDONLY) !== true) {
                opp_logg("$omrade: fant ikke sikkerhetskopien; se sikkerhetskopier/.", $levering);
                $feil++;
                continue;
            }
            for ($i = 0; $i < $z->numFiles; $i++) {
                $rel = (string) $z->getNameIndex($i);
                if (!opp_trygg_sti($rel) || str_ends_with($rel, '/') || opp_urort($rel)) continue;
                $iKopi[$rel] = true;
                $innhold = $z->getFromIndex($i);
                $mal = "$mappe/$rel";
                if (is_string($innhold) && is_file($mal) && !is_link($mal) && hash_equals(hash('sha256', $innhold), (string) hash_file('sha256', $mal))) continue;
                $tmp = $mal . '.oppdatering-ny';
                try {
                    $nye = [];
                    if (dirname($rel) !== '.') opp_lag_mapper($mappe, dirname($rel), $nye);
                    if (!is_string($innhold) || is_link($mal) || !opp_inne_i($mal, $ekte) || @file_put_contents($tmp, $innhold) === false || !@rename($tmp, $mal)) throw new RuntimeException('');
                } catch (Throwable) {
                    @unlink($tmp);
                    $feil++;
                }
            }
            $z->close();
        }
        // Filer som var nye i den avbrutte jobben
        foreach (is_array($o['plan'] ?? null) ? $o['plan'] : [] as $rel) {
            if (!is_string($rel) || isset($iKopi[$rel]) || !opp_trygg_sti($rel) || opp_urort($rel)) continue;
            $mal = "$mappe/$rel";
            if (is_link($mal) || !is_file($mal) || !opp_inne_i($mal, $ekte)) continue;
            if (!@unlink($mal)) $feil++;
        }
        opp_logg("$omrade: rullet tilbake etter den avbrutte jobben" . ($feil ? " ($feil feil)" : '') . '.', $levering);
    }
    $f = is_array($jn['forside'] ?? null) ? $jn['forside'] : null;
    if ($f !== null && (opp_les_json('forside')['versjon'] ?? null) !== $versjon) {
        $kopi = is_string($f['kopi'] ?? null) && preg_match('/^forside-\d{8}-\d{6}-\d{6}\.html$/D', $f['kopi']) ? opp_kopimappe() . '/' . $f['kopi'] : null;
        $mal = "$rot/index.html";
        if ($kopi !== null) {
            if (!@copy($kopi, "$mal.oppdatering-ny") || !@rename("$mal.oppdatering-ny", $mal)) { @unlink("$mal.oppdatering-ny"); $feil++; }
        } elseif (empty($f['fantes']) && is_file($mal) && !@unlink($mal)) {
            $feil++;
        }
        opp_logg('Forsiden: rullet tilbake etter den avbrutte jobben.', $levering);
    }
    if ($feil === 0) {
        opp_slett_journal();
    } else {
        opp_logg("Tilbakerullingen etter den avbrutte jobben hadde $feil feil; se sikkerhetskopiene.", $levering);
    }
    return $feil;
}

/** Rydder nedlastingsmappen. */
function opp_rydd_nedlasting(string $dir): void
{
    foreach (glob("$dir/*") ?: [] as $f) if (is_file($f)) @unlink($f);
}

/** Hele jobben for utgivelsen vX.Y. Kaster aldri; resultatet står i loggen og statusen. */
function opp_jobb(string $versjon, string $levering): void
{
    // Webhotell kan ha slått av disse (disable_functions); i PHP 8 er et kall til en avslått funksjon en fatal feil
    if (function_exists('ignore_user_abort')) ignore_user_abort(true);
    if (function_exists('set_time_limit')) @set_time_limit(900);
    $k = opp_konfig();
    try {
        $las = opp_las($k['las_vent']);
    } catch (Throwable $e) {
        opp_logg('Feil: ' . $e->getMessage(), $levering);
        opp_status($levering, $versjon, 'feil', $e->getMessage());
        return;
    }
    if ($las === null) {
        opp_logg("Utgivelsen $versjon ble ikke lagt ut: en annen oppdatering pågår.", $levering);
        opp_status($levering, $versjon, 'opptatt', 'En annen oppdatering pågår.');
        return;
    }
    $nedlasting = opp_tilstandmappe() . '/nedlasting';
    try {
        opp_logg("Utgivelsen $versjon fra {$k['repo']} er mottatt.", $levering);
        // En jobb som ble stoppet midt i, rulles tilbake først
        if (opp_gjenopprett_avbrutt($levering) > 0) throw new RuntimeException('Forrige jobb ble avbrutt, og tilbakerullingen hadde feil.');
        // Hva skal gjøres?
        $omrader = [];
        $eldre = [];
        $hoyeste = null; // den høyeste installerte versjonen i områdene
        foreach ($k['omrader'] as $o) {
            $inst = opp_installert($o);
            if ($inst !== null && ($hoyeste === null || version_compare($inst, $hoyeste, '>'))) $hoyeste = $inst;
            if ($inst !== null && version_compare($versjon, $inst, '<=')) {
                if (version_compare($versjon, $inst, '<')) $eldre[] = $o;
                opp_logg("$o: $inst er installert, " . ($versjon === $inst ? 'ingenting å gjøre.' : "$versjon er eldre og legges ikke inn."), $levering);
                continue;
            }
            $omrader[$o] = $inst;
        }
        $forsideInst = opp_les_json('forside')['versjon'] ?? null;
        // Uten forside.json (første gang, eller tilstanden er slettet) skrives forsiden bare når versjonen ikke er eldre enn områdene
        $forside = $k['forside'] && (is_string($forsideInst) ? version_compare($versjon, $forsideInst, '>') : ($hoyeste === null || version_compare($versjon, $hoyeste, '>=')));
        if (!$omrader && !$forside) {
            $resultat = $eldre ? 'avvist' : 'ingen_endring';
            opp_logg($eldre ? "Utgivelsen $versjon er eldre enn den installerte og er ikke lagt inn." : "Utgivelsen $versjon er allerede installert.", $levering);
            opp_status($levering, $versjon, $resultat, $eldre ? 'Eldre enn installert.' : 'Allerede installert.');
            return;
        }

        // Hent og sjekk alt før noe endres
        $u = opp_utgivelse($k, "v$versjon");
        $trengs = ["sjekksummer-$versjon.txt"];
        foreach (array_keys($omrader) as $o) $trengs[] = "$o-$versjon.zip";
        if ($forside) $trengs[] = "forside-$versjon.html";
        foreach ($trengs as $navn) if (!isset($u['vedlegg'][$navn])) throw new RuntimeException("Utgivelsen mangler vedlegget $navn.");
        opp_sikker_mappe($nedlasting);
        opp_rydd_nedlasting($nedlasting);
        $sumfil = "$nedlasting/sjekksummer.txt";
        opp_last_ned($k, $u['vedlegg']["sjekksummer-$versjon.txt"], $sumfil, MAKS_SJEKKSUMMER);
        $summer = opp_les_sjekksummer((string) file_get_contents($sumfil));
        $zipper = [];
        foreach (array_keys($omrader) as $o) {
            $fil = "$nedlasting/$o.zip";
            opp_last_ned($k, $u['vedlegg']["$o-$versjon.zip"], $fil, MAKS_ZIP);
            opp_sjekk_sum($fil, "$o-$versjon.zip", $summer);
            $z = new ZipArchive();
            if ($z->open($fil, ZipArchive::RDONLY) !== true) throw new RuntimeException("Zipen for $o kan ikke åpnes.");
            $zipper[$o] = [$z, opp_sjekk_zip($z, $o)];
        }
        $forsidefil = null;
        if ($forside) {
            $forsidefil = "$nedlasting/forside.html";
            opp_last_ned($k, $u['vedlegg']["forside-$versjon.html"], $forsidefil, MAKS_FORSIDE);
            opp_sjekk_sum($forsidefil, "forside-$versjon.html", $summer);
            $tekst = (string) file_get_contents($forsidefil);
            if (stripos($tekst, '<html') === false || !mb_check_encoding($tekst, 'UTF-8')) throw new RuntimeException('Forsiden ser ikke ut som en HTML-side.');
        }
        opp_logg('Vedleggene er lastet ned, og sjekksummene og zipfilene er i orden.', $levering);

        // Legg ut. Journalen på disken følger med, så en jobb som stoppes midt i, kan rulles tilbake av neste.
        $journaler = [];
        $forsideJ = null;
        opp_status($levering, $versjon, 'pagar', 'Legges ut.');
        opp_skriv_journal($versjon, $levering, [], null);
        try {
            foreach ($zipper as $o => [$z, $filer]) {
                $j = [];
                try {
                    opp_legg_ut_omrade($o, $z, $filer, $j, function (array $j) use ($versjon, $levering, &$journaler): void {
                        opp_skriv_journal($versjon, $levering, array_merge($journaler, [$j]), null);
                    });
                } finally {
                    if ($j) $journaler[] = $j;
                }
            }
            if ($forsidefil !== null) {
                $forsideJ = opp_legg_ut_forside($forsidefil, function (array $f) use ($versjon, $levering, &$journaler): void {
                    opp_skriv_journal($versjon, $levering, $journaler, $f);
                });
            }
        } catch (Throwable $e) {
            $feil = 0;
            if ($forsideJ !== null && !opp_rull_tilbake_forside($forsideJ)) $feil++;
            foreach (array_reverse($journaler) as $j) $feil += opp_rull_tilbake($j, $levering);
            if ($feil === 0) {
                try { opp_slett_journal(); } catch (Throwable) { $feil++; }
            } // med feil blir journalen liggende, så neste jobb prøver tilbakerullingen igjen
            opp_logg("Feil under utleggingen av $versjon: " . $e->getMessage() . ' ' . ($feil ? "Tilbakerullingen hadde $feil feil; se sikkerhetskopiene." : 'Alt er rullet tilbake.'), $levering);
            opp_status($levering, $versjon, 'feil', $e->getMessage());
            return;
        }

        // Ferdig: tilstanden (før journalen slettes), opprydding og loggen
        foreach ($journaler as $j) {
            opp_skriv_json($j['omrade'], ['versjon' => $versjon, 'tid' => date('c'), 'filer' => $j['filer']]);
            opp_logg("{$j['omrade']}: " . ($omrader[$j['omrade']] ?? 'ingen') . " → $versjon, " . count($j['nye']) . ' nye, ' . count($j['endret']) . ' endret, '
                . count($j['slettet']) . ' slettet' . ($j['urort'] ? ", {$j['urort']} hoppet over (nøkler og bufre)" : '') . '.', $levering);
        }
        if ($forsideJ !== null) {
            opp_skriv_json('forside', ['versjon' => $versjon, 'tid' => date('c')]);
            opp_logg('Forsiden: ' . ($forsideJ['endret'] ? 'skrevet' : 'uendret') . '.', $levering);
        }
        opp_slett_journal();
        if (function_exists('opcache_reset')) @opcache_reset();
        opp_status($levering, $versjon, 'lagt_ut', 'Lagt ut.');
        opp_logg("Utgivelsen $versjon er lagt ut.", $levering);
    } catch (Throwable $e) {
        opp_logg("Utgivelsen $versjon ble ikke lagt ut: " . $e->getMessage(), $levering);
        opp_status($levering, $versjon, 'avvist', $e->getMessage());
    } finally {
        foreach ($zipper ?? [] as [$z]) {
            try { $z->close(); } catch (Throwable) {}
        }
        // De BEHOLD_KOPIER siste sikkerhetskopiene per område og av forsiden (også etter en tilbakerulling)
        if (is_dir(opp_kopimappe())) {
            foreach ($k['omrader'] as $o) opp_rydd_kopier('/^' . preg_quote($o, '/') . '-\d{8}-\d{6}-\d{6}\.zip$/');
            opp_rydd_kopier('/^forside-\d{8}-\d{6}-\d{6}\.html$/');
        }
        opp_rydd_nedlasting($nedlasting);
        flock($las, LOCK_UN);
        fclose($las);
    }
}
