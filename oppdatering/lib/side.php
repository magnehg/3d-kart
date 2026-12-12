<?php
/**
 * GET-siden: oppsettet (i orden, eller hva som mangler i kart-nokler.php), siste versjon, tidspunkt og resultat.
 * Ingen stier, ingen nøkler og ingen verdier fra konfigurasjonen.
 */
declare(strict_types=1);

defined('OPPDATERING') || exit;

const OPP_RESULTATER = [
    'pagar'         => 'Pågår (står det lenge, ble jobben avbrutt; send leveringen på nytt)',
    'lagt_ut'       => 'Lagt ut',
    'ingen_endring' => 'Ingen endring (allerede installert)',
    'avvist'        => 'Ikke lagt ut (ingenting er endret)',
    'feil'          => 'Feil under utleggingen (rullet tilbake)',
    'opptatt'       => 'Ikke lagt ut (en annen oppdatering pågikk)',
];

/** $s er status.json, $installerte [område eller «forsiden» => versjon eller null] fra opp_installerte(). */
function opp_statusside(array $s, array $installerte = [], ?string $oppsett = null): string
{
    $h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $tid = isset($s['tid']) && ($t = strtotime((string) $s['tid'])) ? date('j.n.Y \k\l. H.i', $t) : '–';
    // Én versjon når alle delene er like, ellers versjonen per del
    $ulike = array_unique(array_map(fn ($v) => $v ?? '–', $installerte));
    if (!$installerte) {
        $installert = '–';
    } elseif (count($ulike) === 1) {
        $installert = reset($ulike);
    } else {
        $installert = implode(', ', array_map(fn ($n, $v) => "$n " . ($v ?? '–'), array_keys($installerte), $installerte));
    }
    $rader = [
        'Oppsett' => $oppsett ?? 'I orden',
        'Installert versjon' => $installert,
        'Siste utgivelse' => $s['versjon'] ?? '–',
        'Tidspunkt' => $tid,
        'Resultat' => OPP_RESULTATER[$s['resultat'] ?? ''] ?? 'Ingen oppdatering ennå',
    ];
    $tabell = '';
    foreach ($rader as $navn => $verdi) $tabell .= '<tr><th scope="row">' . $h($navn) . '</th><td>' . $h($verdi) . '</td></tr>';
    return <<<HTML
<!doctype html>
<html lang="nb">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Oppdatering av kartene</title>
<style>
:root { color-scheme: light dark; --bg: #f6f7f9; --fg: #1b1f24; --linje: #d0d5dc; }
@media (prefers-color-scheme: dark) { :root { --bg: #15181c; --fg: #e6e9ed; --linje: #39404a; } }
body { margin: 0; padding: 2rem 1rem; background: var(--bg); color: var(--fg); font: 16px/1.5 system-ui, sans-serif; }
main { max-width: 32rem; margin: 0 auto; }
h1 { font-size: 1.4rem; margin: 0 0 1rem; }
table { border-collapse: collapse; width: 100%; }
th, td { text-align: left; padding: .5rem .25rem; border-bottom: 1px solid var(--linje); }
th { font-weight: 600; width: 45%; }
</style>
</head>
<body>
<main>
<h1>Oppdatering av kartene</h1>
<table>$tabell</table>
</main>
</body>
</html>
HTML;
}
