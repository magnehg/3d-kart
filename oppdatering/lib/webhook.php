<?php
/**
 * Webhooken fra GitHub: signaturen og hva hendelsen ber om.
 */
declare(strict_types=1);

defined('OPPDATERING') || exit;

/** Riktig signatur? $signatur er headeren X-Hub-Signature-256 («sha256=<hex>»). Tom hemmelighet godtar ingenting. */
function opp_signatur_ok(string $kropp, string $signatur, string $hemmelighet): bool
{
    if ($hemmelighet === '' || !preg_match('/^sha256=([0-9a-f]{64})$/D', $signatur, $m)) return false;
    return hash_equals(hash_hmac('sha256', $kropp, $hemmelighet), $m[1]);
}

/** «v0.23» → «0.23», ellers null. */
function opp_tag_versjon(string $tag): ?string
{
    return preg_match('/^v([0-9]{1,4}\.[0-9]{1,4})$/D', $tag, $m) ? $m[1] : null;
}

/**
 * Hva skal gjøres med en (signert) hendelse? Gir [HTTP-kode, svartekst, versjon eller null].
 * Versjonen er satt bare når en utgivelse skal legges ut.
 */
function opp_vurder(string $hendelse, string $kropp, string $innholdstype, array $k): array
{
    if ($hendelse === 'ping') return [200, 'OK', null];
    if ($hendelse !== 'release') return [200, 'Ignorert: ikke en utgivelse.', null];
    // GitHub sender JSON (application/json), eller payload=<JSON> (application/x-www-form-urlencoded)
    if (stripos($innholdstype, 'application/x-www-form-urlencoded') === 0) {
        parse_str($kropp, $skjema);
        $kropp = is_string($skjema['payload'] ?? null) ? $skjema['payload'] : '';
    }
    $d = json_decode($kropp, true);
    if (!is_array($d)) return [400, 'Ugyldig JSON.', null];
    if (($d['action'] ?? '') !== 'published') return [200, 'Ignorert: ikke publisert.', null];
    if (strcasecmp((string) ($d['repository']['full_name'] ?? ''), $k['repo']) !== 0) return [200, 'Ignorert: annet repo.', null];
    if (!empty($d['release']['draft'])) return [200, 'Ignorert: utkast.', null];
    if (!empty($d['release']['prerelease'])) return [200, 'Ignorert: forhåndsutgivelse.', null];
    $versjon = opp_tag_versjon((string) ($d['release']['tag_name'] ?? ''));
    if ($versjon === null) return [200, 'Ignorert: taggen er ikke vX.Y.', null];
    return [202, 'Mottatt.', $versjon];
}

/** X-GitHub-Delivery renset, så den kan stå i loggen. */
function opp_levering(string $id): string
{
    return preg_match('/^[A-Za-z0-9-]{1,64}$/D', $id) ? $id : '-';
}
