<?php
/**
 * GitHub-API-et: utgivelsen for en tagg og nedlasting av vedleggene (også fra et privat repo, med token).
 * Adressene kommer alltid fra konfigurasjonen (standard https://api.github.com), aldri fra webhooken.
 * Omdirigeringer følges for hånd, og tokenet sendes bare til samme vert som API-et.
 */
declare(strict_types=1);

defined('OPPDATERING') || exit;

/** «https://api.github.com:443» for en adresse, til å sammenligne verter. */
function opp_opphav(string $url): string
{
    $p = parse_url($url);
    $skjema = strtolower((string) ($p['scheme'] ?? ''));
    $port = (int) ($p['port'] ?? ($skjema === 'https' ? 443 : 80));
    return $skjema . '://' . strtolower((string) ($p['host'] ?? '')) . ':' . $port;
}

/** En relativ Location gjort absolutt. */
function opp_absolutt(string $grunn, string $sted): string
{
    if (preg_match('~^https?://~i', $sted)) return $sted;
    $p = parse_url($grunn);
    $start = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($sted, '//')) return $p['scheme'] . ':' . $sted;
    if (str_starts_with($sted, '/')) return $start . $sted;
    return $start . rtrim(dirname((string) ($p['path'] ?? '/')), '/') . '/' . $sted;
}

/**
 * GET mot GitHub. Med $tilFil skrives kroppen dit (høyst $maks byte), ellers returneres den.
 * Gir [HTTP-kode, kropp]. Kaster RuntimeException ved nettverksfeil, for mange omdirigeringer eller for stor fil.
 */
function opp_http(array $k, string $url, string $accept, ?string $tilFil = null, int $maks = 10 * 1024 * 1024): array
{
    if (!function_exists('curl_init')) throw new RuntimeException('PHP mangler curl.');
    $api = opp_opphav($k['url']);
    for ($steg = 0; $steg <= 5; $steg++) {
        $https = str_starts_with(strtolower($url), 'https://');
        if (!$https && !$k['test']) throw new RuntimeException('GitHub sendte videre til en adresse uten https.');
        $hoder = ['User-Agent: kart-oppdatering', 'Accept: ' . $accept, 'X-GitHub-Api-Version: 2022-11-28'];
        // Tokenet bare til API-et selv, ikke til lagringen GitHub sender videre til
        if ($k['token'] !== '' && opp_opphav($url) === $api) $hoder[] = 'Authorization: Bearer ' . $k['token'];
        $f = $tilFil !== null ? fopen($tilFil, 'wb') : null;
        if ($tilFil !== null && !$f) throw new RuntimeException('Fikk ikke laget en midlertidig fil.');
        $kropp = '';
        $antall = 0;
        $forLang = false;
        $c = curl_init($url);
        curl_setopt_array($c, [
            CURLOPT_HTTPHEADER => $hoder, CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $tilFil !== null ? 300 : 30, CURLOPT_HEADER => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | ($k['test'] ? CURLPROTO_HTTP : 0),
            CURLOPT_WRITEFUNCTION => function ($c, string $data) use (&$kropp, &$antall, &$forLang, $f, $maks): int {
                $antall += strlen($data);
                if ($antall > $maks) { $forLang = true; return 0; }
                if ($f) return (int) fwrite($f, $data);
                $kropp .= $data;
                return strlen($data);
            },
        ]);
        $ok = curl_exec($c);
        $kode = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        $videre = (string) curl_getinfo($c, CURLINFO_REDIRECT_URL);
        $feil = curl_error($c);
        curl_close($c);
        if ($f) fclose($f);
        if ($forLang) throw new RuntimeException('Filen fra GitHub er for stor.');
        if ($ok === false) throw new RuntimeException('Fikk ikke kontakt med GitHub (' . $feil . ').');
        if (in_array($kode, [301, 302, 303, 307, 308], true)) {
            if ($videre === '') throw new RuntimeException("GitHub svarte med HTTP $kode uten adresse.");
            $url = opp_absolutt($url, $videre);
            continue;
        }
        return [$kode, $kropp];
    }
    throw new RuntimeException('For mange omdirigeringer fra GitHub.');
}

/**
 * Utgivelsen for taggen: ['tag', 'vedlegg' => [navn => ['id', 'storrelse', 'digest']]]. «digest» er sha256 (hex) som GitHub
 * selv har regnet ut for vedlegget (feltet «digest»: «sha256:…»), eller null når API-et ikke gir det.
 */
function opp_utgivelse(array $k, string $tag): array
{
    [$kode, $kropp] = opp_http($k, $k['url'] . '/repos/' . $k['repo'] . '/releases/tags/' . rawurlencode($tag), 'application/vnd.github+json');
    if ($kode !== 200) throw new RuntimeException("GitHub svarte med HTTP $kode på utgivelsen" . ($kode === 404 ? ' (finnes den, og har tokenet tilgang til repoet?)' : '') . '.');
    $d = json_decode($kropp, true);
    if (!is_array($d) || ($d['tag_name'] ?? '') !== $tag) throw new RuntimeException('GitHub svarte med en annen utgivelse enn ventet.');
    if (!empty($d['draft'])) throw new RuntimeException('Utgivelsen er et utkast.');
    $vedlegg = [];
    foreach (is_array($d['assets'] ?? null) ? $d['assets'] : [] as $a) {
        if (is_array($a) && is_string($a['name'] ?? null) && is_int($a['id'] ?? null)) {
            $digest = is_string($a['digest'] ?? null) && preg_match('/^sha256:([0-9a-f]{64})$/D', $a['digest'], $m) ? $m[1] : null;
            $vedlegg[$a['name']] = ['id' => $a['id'], 'storrelse' => (int) ($a['size'] ?? 0), 'digest' => $digest];
        }
    }
    return ['tag' => $tag, 'vedlegg' => $vedlegg];
}

/** Laster ned et vedlegg til $fil. */
function opp_last_ned(array $k, array $vedlegg, string $fil, int $maks): void
{
    if ($vedlegg['storrelse'] > $maks) throw new RuntimeException('Vedlegget er for stort.');
    [$kode] = opp_http($k, $k['url'] . '/repos/' . $k['repo'] . '/releases/assets/' . $vedlegg['id'], 'application/octet-stream', $fil, $maks);
    if ($kode !== 200) throw new RuntimeException("GitHub svarte med HTTP $kode på et vedlegg.");
    clearstatcache(true, $fil);
    if ($vedlegg['storrelse'] > 0 && filesize($fil) !== $vedlegg['storrelse']) throw new RuntimeException('Vedlegget har feil størrelse.');
    // Sjekksummen GitHub selv oppgir (i tillegg til sjekksummer-X.Y.txt, som ligger i samme utgivelse)
    if (($vedlegg['digest'] ?? null) !== null && !hash_equals($vedlegg['digest'], (string) hash_file('sha256', $fil))) {
        throw new RuntimeException('Vedlegget har en annen sjekksum enn GitHub oppgir.');
    }
}
