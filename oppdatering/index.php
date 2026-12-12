<?php
/**
 * Oppdatereren for kart.magnehg.no: https://kart.magnehg.no/oppdatering/
 *
 *   POST  webhooken fra GitHub (hendelsen release, action published; ping svarer OK). Signaturen sjekkes før noe annet.
 *         Svaret (202) sendes straks, og jobben (lib/legg-ut.php) gjøres etterpå i samme forespørsel.
 *   GET   en enkel side med siste versjon, tidspunkt og resultat.
 *
 * Se README.md i repoet magnehg/3d-kart.
 */
declare(strict_types=1);

const OPPDATERING = true;
require __DIR__ . '/lib/konfig.php';
require __DIR__ . '/lib/tilstand.php';
require __DIR__ . '/lib/webhook.php';
require __DIR__ . '/lib/side.php';

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

/** Sender et kort tekstsvar. */
function opp_svar(int $kode, string $tekst): void
{
    http_response_code($kode);
    header('Content-Type: text/plain; charset=utf-8');
    echo $tekst, "\n";
}

/** Sender svaret og lukker forbindelsen, så GitHub ikke venter på jobben (høyst 10 s). */
function opp_svar_og_fortsett(int $kode, string $tekst): void
{
    // Webhotell kan ha slått av disse (disable_functions); i PHP 8 er et kall til en avslått funksjon en fatal feil
    if (function_exists('ignore_user_abort')) ignore_user_abort(true);
    if (function_exists('set_time_limit')) @set_time_limit(900);
    $kropp = $tekst . "\n";
    http_response_code($kode);
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: ' . strlen($kropp));
    header('Connection: close');
    while (ob_get_level() > 0) ob_end_clean();
    echo $kropp;
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    } else {
        flush();
    }
}

$metode = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($metode === 'GET' || $metode === 'HEAD') {
    header('Content-Type: text/html; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'");
    echo opp_statusside(opp_les_json('status'), opp_installerte(opp_konfig()), opp_oppsett_feil());
    exit;
}
if ($metode !== 'POST') {
    header('Allow: GET, POST');
    opp_svar(405, 'Bare GET og POST.');
    exit;
}

// Signaturen før noe annet
$kropp = (string) file_get_contents('php://input', false, null, 0, 26 * 1024 * 1024);
$k = opp_konfig();
if ($k['hemmelighet'] === '') {
    opp_svar(503, 'Oppdatereren er ikke satt opp.');
    exit;
}
if (!opp_signatur_ok($kropp, (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''), $k['hemmelighet'])) {
    opp_svar(401, 'Feil signatur.');
    exit;
}

$levering = opp_levering((string) ($_SERVER['HTTP_X_GITHUB_DELIVERY'] ?? ''));
[$kode, $tekst, $versjon] = opp_vurder((string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? ''), $kropp, (string) ($_SERVER['CONTENT_TYPE'] ?? ''), $k);
if ($versjon === null) {
    if ($kode !== 200 || $tekst !== 'OK') opp_logg('Webhook: ' . $tekst, $levering);
    opp_svar($kode, $tekst);
    exit;
}

opp_svar_og_fortsett(202, $tekst);
require __DIR__ . '/lib/github.php';
require __DIR__ . '/lib/pakke.php';
require __DIR__ . '/lib/legg-ut.php';
opp_jobb($versjon, $levering);
