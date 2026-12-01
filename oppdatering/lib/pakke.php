<?php
/**
 * Sjekksummene og zipfilene fra utgivelsen.
 */
declare(strict_types=1);

defined('OPPDATERING') || exit;

/** sjekksummer-X.Y.txt (sha256sum-format «<hex>  <filnavn>») som [filnavn => hex]. */
function opp_les_sjekksummer(string $tekst): array
{
    $ut = [];
    foreach (preg_split('/\r?\n/', $tekst) ?: [] as $linje) {
        if (trim($linje) === '') continue;
        if (!preg_match('/^([0-9a-fA-F]{64}) [ *]([A-Za-z0-9._-]+)$/D', $linje, $m)) throw new RuntimeException('Sjekksumfilen har en ugyldig linje.');
        $ut[$m[2]] = strtolower($m[1]);
    }
    return $ut;
}

function opp_sjekk_sum(string $fil, string $navn, array $summer): void
{
    if (!isset($summer[$navn])) throw new RuntimeException("$navn står ikke i sjekksumfilen.");
    if (!hash_equals($summer[$navn], (string) hash_file('sha256', $fil))) throw new RuntimeException("Feil sjekksum for $navn.");
}

/**
 * Filer oppdatereren aldri rører i et område: nøklene, bufrene fra api.php og døgnene i data/historisk-cache/.
 * $rel er stien inne i områdets mappe.
 */
function opp_urort(string $rel): bool
{
    $navn = basename($rel);
    if (in_array($navn, ['konfig.php', 'kart-nokler.php'], true)) return true;
    if (preg_match('/(-cache|\.lock$|\.del$|\.ny-|\.tmp$|\.oppdatering-ny$)/', $navn)) return true;
    if ($rel === 'data/historisk-cache' || str_starts_with($rel, 'data/historisk-cache/')) return true;
    return false;
}

/** Er stien trygg: relativ, uten «..», «.», tomme ledd, bakstreker, kolon eller kontrolltegn? */
function opp_trygg_sti(string $sti): bool
{
    if ($sti === '' || $sti[0] === '/' || str_contains($sti, '\\') || str_contains($sti, ':') || preg_match('/[\x00-\x1f\x7f]/', $sti)) return false;
    foreach (explode('/', rtrim($sti, '/')) as $ledd) {
        if ($ledd === '' || $ledd === '.' || $ledd === '..') return false;
    }
    return true;
}

/**
 * Sjekker zipen for området og gir filene som skal legges ut: [indeks => sti inne i områdets mappe].
 * Avviser absolutte stier, «..», symlenker, filer utenfor <mappe>/ og zipfiler som er urimelig store.
 */
function opp_sjekk_zip(ZipArchive $z, string $mappe): array
{
    if ($z->numFiles < 1 || $z->numFiles > MAKS_FILER) throw new RuntimeException("Zipen for $mappe har urimelig mange filer.");
    $filer = [];
    $sum = 0;
    $sett = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $s = $z->statIndex($i);
        if ($s === false) throw new RuntimeException("Zipen for $mappe kan ikke leses.");
        $navn = (string) $s['name'];
        if (!opp_trygg_sti($navn)) throw new RuntimeException("Zipen for $mappe har en ugyldig sti.");
        if (!str_starts_with($navn, "$mappe/")) throw new RuntimeException("Zipen for $mappe har filer utenfor mappen $mappe/.");
        $opsys = 0;
        $attr = 0;
        if ($z->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
            $type = ($attr >> 16) & 0170000;
            if ($type === 0120000) throw new RuntimeException("Zipen for $mappe har en symlenke.");
            if ($type !== 0 && $type !== 0100000 && $type !== 0040000) throw new RuntimeException("Zipen for $mappe har en spesialfil.");
        }
        if (str_ends_with($navn, '/')) continue; // mappe
        $rel = substr($navn, strlen($mappe) + 1);
        if (isset($sett[strtolower($rel)])) throw new RuntimeException("Zipen for $mappe har samme fil to ganger.");
        $sett[strtolower($rel)] = true;
        if ($s['size'] > MAKS_FIL) throw new RuntimeException("Zipen for $mappe har en for stor fil.");
        $sum += (int) $s['size'];
        if ($sum > MAKS_UTPAKKET) throw new RuntimeException("Zipen for $mappe er for stor utpakket.");
        $filer[$i] = $rel;
    }
    if (!in_array('index.html', $filer, true)) throw new RuntimeException("Zipen for $mappe mangler index.html.");
    return $filer;
}
