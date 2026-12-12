<?php
/**
 * Konfigurasjonen og stiene til oppdatereren.
 *
 * Oppdatereren ligger i <webrot>/oppdatering/. Konfigurasjonen står bare i <webrot>/kart-nokler.php under nøkkelen
 * «kart_oppdatering» (første linje i filen er en PHP-sperre, resten er JSON, samme format som kart_nokkelfil() i kartene):
 *
 *   {"kart_oppdatering": {"hemmelighet": "...", "github_token": "...", "repo": "magnehg/stokkoykartet",
 *                         "omrader": ["stoksund", "halten", "trondheim", "trondelag"], "forside": true}}
 *
 * «hemmelighet» (webhooken) må fylles ut, med minst MIN_HEMMELIGHET tegn; resten har standardverdier. Bare for testing: «github_url» (et etterlignet
 * GitHub-API, som github.url i Paragrafkarusellen) og «las_vent» (sekunder å vente på låsen).
 * Verdiene fra konfigurasjonen skal aldri skrives i loggen, tilstanden eller svarene.
 */
declare(strict_types=1);

defined('OPPDATERING') || exit;

date_default_timezone_set('Europe/Oslo'); // loggen og statussiden i norsk tid

const GITHUB_API = 'https://api.github.com';
const STANDARD_REPO = 'magnehg/stokkoykartet';
const STANDARD_OMRADER = ['stoksund', 'halten', 'trondheim', 'trondelag', 'norge'];
const LAS_VENT = 300;           // sekunder en ny oppdatering venter på at en annen blir ferdig
const BEHOLD_KOPIER = 3;        // sikkerhetskopier per område (og av forsiden)
const MAKS_ZIP = 300 * 1024 * 1024;        // største zipfil som lastes ned
const MAKS_UTPAKKET = 600 * 1024 * 1024;   // største samlede størrelse utpakket
const MAKS_FIL = 200 * 1024 * 1024;        // største enkeltfil i zipen
const MAKS_FILER = 20000;                  // flest filer i en zip
const MAKS_FORSIDE = 2 * 1024 * 1024;      // største forside
const MAKS_SJEKKSUMMER = 64 * 1024;
const MIN_HEMMELIGHET = 32;                // korteste hemmelighet som godtas (uten mellomrom i endene)
// Navn som ikke kan være områder: tilstandsfilene til oppdatereren (tilstand/<navn>.json) og mappene den bruker selv
const RESERVERTE_NAVN = ['oppdatering', 'forside', 'status', 'siste', 'journal', 'las', 'logg', 'nedlasting', 'tilstand', 'sikkerhetskopier'];

/** Mappen oppdatereren ligger i (…/oppdatering). */
function opp_mappe(): string
{
    return dirname(__DIR__);
}

/** Webroten (kart.magnehg.no/), mappen over oppdatereren. */
function opp_webrot(): string
{
    return dirname(opp_mappe());
}

function opp_tilstandmappe(): string
{
    return opp_mappe() . '/tilstand';
}

function opp_kopimappe(): string
{
    return opp_mappe() . '/sikkerhetskopier';
}

/** Lager mappen med en .htaccess som sperrer den (i tillegg til sperren i oppdatering/.htaccess). */
function opp_sikker_mappe(string $mappe): void
{
    if (!is_dir($mappe) && !@mkdir($mappe, 0750, true) && !is_dir($mappe)) {
        throw new RuntimeException('Fikk ikke laget en mappe for oppdatereren.');
    }
    $ht = "$mappe/.htaccess";
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n");
    }
}

/** Leser kart-nokler.php: første linje er en PHP-sperre, resten JSON. Tom tabell når filen mangler eller er ugyldig. */
function opp_les_nokkelfil(string $fil): array
{
    if (!is_file($fil)) return [];
    $t = (string) @file_get_contents($fil);
    $p = strpos($t, "\n");
    $json = $p === false ? '' : substr($t, $p + 1);
    if (str_starts_with($json, "\xEF\xBB\xBF")) $json = substr($json, 3);
    $d = $p === false ? null : json_decode($json, true);
    return is_array($d) ? $d : [];
}

/**
 * Et hint om hvor i en ugyldig JSON feilen trolig står (linjenummer i filen), uten å vise noe av innholdet: manglende
 * komma, komma for mye, klammer som ikke stemmer og typografiske anførselstegn. $forsteLinje er linjenummeret til
 * den første linjen i $json. Null når ingenting av dette finnes.
 */
function opp_json_hint(string $json, int $forsteLinje = 1): ?string
{
    $linje = $forsteLinje;
    $iStreng = false;
    $escape = false;
    $forrige = '';      // siste tegn utenfor strenger som ikke er mellomrom: " (slutt på streng), { } [ ] , : eller v (tall, true …)
    $stabel = [];
    $n = strlen($json);
    for ($i = 0; $i < $n; $i++) {
        $c = $json[$i];
        if ($c === "\n") $linje++;
        if ($iStreng) {
            if ($escape) { $escape = false; continue; }
            if ($c === '\\') { $escape = true; continue; }
            if ($c === '"') { $iStreng = false; $forrige = '"'; }
            elseif ($c === "\n") return "Linje " . ($linje - 1) . ': en tekst mangler " på slutten.';
            continue;
        }
        if (ctype_space($c)) continue;
        if (substr($json, $i, 3) === "\u{201C}" || substr($json, $i, 3) === "\u{201D}" || substr($json, $i, 3) === "\u{2018}" || substr($json, $i, 3) === "\u{2019}") {
            return "Linje $linje: typografiske anførselstegn (“ ” eller ‘ ’). Bruk vanlige \" i stedet.";
        }
        $verdiSlutt = in_array($forrige, ['"', '}', ']', 'v'], true);
        if ($c === '"') {
            if ($verdiSlutt) return "Linje $linje: det mangler et komma før denne linjen (eller tidligere på den).";
            $iStreng = true;
            continue;
        }
        if ($c === '{' || $c === '[') {
            if ($verdiSlutt) return "Linje $linje: det mangler et komma før denne linjen (eller tidligere på den).";
            $stabel[] = $c;
            $forrige = $c;
            continue;
        }
        if ($c === '}' || $c === ']') {
            if ($forrige === ',') return "Linje $linje: komma for mye foran $c (det skal ikke være komma etter det siste i en blokk).";
            $apen = array_pop($stabel);
            if ($apen === null) return "Linje $linje: en $c for mye (eller en { mangler tidligere).";
            if (($apen === '{') !== ($c === '}')) return "Linje $linje: $c lukker en " . $apen . ' som skulle vært lukket med ' . ($apen === '{' ? '}' : ']') . '.';
            $forrige = $c;
            continue;
        }
        if ($c === ',' || $c === ':') { $forrige = $c; continue; }
        if ($verdiSlutt && $forrige !== 'v') return "Linje $linje: det mangler et komma før denne linjen (eller tidligere på den).";
        $forrige = 'v';
    }
    if ($iStreng) return 'En tekst mangler " på slutten.';
    if ($stabel) return 'Det mangler ' . count($stabel) . ' lukkende } eller ] på slutten.';
    return null;
}

/**
 * Hva som er galt med oppsettet, til statussiden, eller null når det er i orden. Sier aldri noe om verdiene, bare
 * hva som mangler eller er ugyldig.
 */
function opp_oppsett_feil(): ?string
{
    $fil = opp_webrot() . '/kart-nokler.php';
    if (!is_file($fil)) return 'Finner ikke kart-nokler.php i rota på nettstedet (ved siden av oppdatering/).';
    $t = @file_get_contents($fil);
    if ($t === false) return 'kart-nokler.php kan ikke leses (sjekk tillatelsene på filen).';
    $p = strpos($t, "\n");
    if ($p === false) return 'kart-nokler.php har bare én linje: første linje skal være PHP-sperren, og JSON-en skal stå under den.';
    $json = substr($t, $p + 1);
    if (str_starts_with($json, "\xEF\xBB\xBF")) $json = substr($json, 3);
    $d = json_decode($json, true);
    if (!is_array($d)) {
        $feil = json_last_error() === JSON_ERROR_NONE ? 'ikke et JSON-objekt' : json_last_error_msg();
        $hint = opp_json_hint($json, 2);
        return "JSON-en i kart-nokler.php (alt under første linje) er ugyldig: $feil. " . ($hint ?? 'Sjekk kommaene og klammene { }.');
    }
    if (!array_key_exists('kart_oppdatering', $d)) return 'kart-nokler.php mangler nøkkelen «kart_oppdatering» på øverste nivå (ved siden av de andre nøklene, ikke inne i en av dem).';
    $k = $d['kart_oppdatering'];
    if (!is_array($k)) return '«kart_oppdatering» i kart-nokler.php skal være et objekt { … }.';
    $h = $k['hemmelighet'] ?? null;
    if (!is_string($h) || trim($h) === '') return '«hemmelighet» mangler under «kart_oppdatering».';
    if (strlen(trim($h)) < MIN_HEMMELIGHET) return '«hemmelighet» er for kort: den må ha minst ' . MIN_HEMMELIGHET . ' tegn.';
    $g = $k['github_token'] ?? null;
    if (!is_string($g) || trim($g) === '') return '«github_token» mangler under «kart_oppdatering».';
    return null;
}

/**
 * Konfigurasjonen med standardverdiene fylt inn:
 * ['hemmelighet', 'token', 'repo', 'omrader', 'forside', 'url', 'test', 'las_vent'].
 */
function opp_konfig(): array
{
    $k = opp_les_nokkelfil(opp_webrot() . '/kart-nokler.php')['kart_oppdatering'] ?? [];
    if (!is_array($k)) $k = [];
    $repo = is_string($k['repo'] ?? null) && preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $k['repo']) ? $k['repo'] : STANDARD_REPO;
    $omrader = [];
    foreach (is_array($k['omrader'] ?? null) ? $k['omrader'] : STANDARD_OMRADER as $o) {
        if (is_string($o) && preg_match('/^[a-z0-9][a-z0-9-]{0,40}$/D', $o) && !in_array($o, RESERVERTE_NAVN, true)) $omrader[] = $o;
    }
    $hemmelighet = is_string($k['hemmelighet'] ?? null) ? $k['hemmelighet'] : '';
    if (strlen(trim($hemmelighet)) < MIN_HEMMELIGHET) $hemmelighet = ''; // for kort: oppdatereren regnes som ikke satt opp (503)
    $url = is_string($k['github_url'] ?? null) && preg_match('~^https?://[^/\s]+~', $k['github_url']) ? rtrim($k['github_url'], '/') : '';
    return [
        'hemmelighet' => $hemmelighet,
        'token'       => is_string($k['github_token'] ?? null) ? $k['github_token'] : '',
        'repo'        => $repo,
        'omrader'     => array_values(array_unique($omrader)),
        'forside'     => array_key_exists('forside', $k) ? (bool) $k['forside'] : true,
        'url'         => $url !== '' ? $url : GITHUB_API,
        'test'        => $url !== '',   // et etterlignet API: da godtas http og omdirigering til en annen vert uten https
        'las_vent'    => is_int($k['las_vent'] ?? null) ? max(0, min(LAS_VENT, $k['las_vent'])) : LAS_VENT,
    ];
}
