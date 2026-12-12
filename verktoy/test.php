<?php
/**
 * Test av oppdatereren (oppdatering/) mot et etterlignet GitHub-API og en falsk webrot.
 *
 * Bruk: php verktoy/test.php [--stokkoykartet <sti>] [--zipper <mappe>] [--port <første port>]
 *
 *   --stokkoykartet  repoet med kartene (standard ../stokkoykartet ved siden av dette repoet). Testen lager ekte zipfiler
 *                    med verktoy/lag-zip.py der og flytter dem straks ut i den midlertidige mappen.
 *   --zipper         en mappe med ferdige stoksund-<v>.zip og halten-<v>.zip i stedet (lag-zip kjøres da ikke).
 *   --port           fire porter fra denne (standard 9150): webroten, API-et, lagringen og en webrot med avslåtte funksjoner.
 *
 * Alt ligger i en midlertidig mappe (under TMPDIR) som slettes etterpå. Testen kontakter ingen andre tjenester.
 */
declare(strict_types=1);

$valg = getopt('', ['stokkoykartet:', 'zipper:', 'port:', 'behold']);
$REPO = dirname(__DIR__);
$KART = rtrim((string) ($valg['stokkoykartet'] ?? dirname($REPO) . '/stokkoykartet'), '/');
$PORT = (int) ($valg['port'] ?? 9150);
$WEB_PORT = $PORT; $API_PORT = $PORT + 1; $LAGRING_PORT = $PORT + 2;
$HEMMELIGHET = 'test-hemmelighet-' . bin2hex(random_bytes(12));
$TOKEN = 'github_pat_TEST' . bin2hex(random_bytes(16));
$REPONAVN = 'magnehg/stokkoykartet';

$TMP = rtrim(sys_get_temp_dir(), '/') . '/kart-oppdatering-test-' . bin2hex(random_bytes(4));
$WEB = "$TMP/webrot";
$UTG = "$TMP/utgivelser";
$KILDE = "$TMP/kilde";
$LOGG = "$TMP/foresporsler.txt";
$LEKKET = "$TMP/lekket.txt";
foreach ([$WEB, $UTG, $KILDE] as $d) mkdir($d, 0755, true);

$feil = 0; $ok = 0; $svar = []; $tjenere = [];

function sjekk(bool $betingelse, string $tekst): void
{
    global $feil, $ok;
    if ($betingelse) { $ok++; echo "  ok    $tekst\n"; } else { $feil++; echo "  FEIL  $tekst\n"; }
}

function slett_mappe(string $d): void
{
    if (!is_dir($d) || is_link($d)) { @unlink($d); return; }
    foreach (scandir($d) as $f) if ($f !== '.' && $f !== '..') slett_mappe("$d/$f");
    @rmdir($d);
}

function kopier_mappe(string $fra, string $til): void
{
    @mkdir($til, 0755, true);
    foreach (scandir($fra) as $f) {
        if ($f === '.' || $f === '..') continue;
        is_dir("$fra/$f") ? kopier_mappe("$fra/$f", "$til/$f") : copy("$fra/$f", "$til/$f");
    }
}

/** [sti => sha256] for alle filer under $d, uten stiene som begynner med noe i $utenom. */
function bilde(string $d, array $utenom = []): array
{
    $ut = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $f) {
        $rel = substr($f->getPathname(), strlen($d) + 1);
        foreach ($utenom as $u) if ($rel === rtrim($u, '/') || str_starts_with($rel, $u)) continue 2;
        $ut[$rel] = $f->isDir() ? 'mappe' : hash_file('sha256', $f->getPathname());
    }
    ksort($ut);
    return $ut;
}

/** Webroten uten tilstanden og sikkerhetskopiene til oppdatereren. */
function nett(): array
{
    global $WEB;
    return bilde($WEB, ['oppdatering/tilstand/', 'oppdatering/sikkerhetskopier/', 'kart-nokler.php']);
}

function forskjell(array $a, array $b): string
{
    $d = [];
    foreach ($a + $b as $k => $_) if (($a[$k] ?? null) !== ($b[$k] ?? null)) $d[] = $k;
    return $d ? ' (' . implode(', ', array_slice($d, 0, 5)) . (count($d) > 5 ? ' …' : '') . ')' : '';
}

function start_tjener(int $port, string $args, array $env = []): void
{
    global $tjenere, $TMP;
    $miljo = array_merge(getenv(), $env);
    $p = proc_open('exec php -S 127.0.0.1:' . $port . ' ' . $args, [0 => ['pipe', 'r'], 1 => ['file', "$TMP/tjener-$port.txt", 'a'], 2 => ['file', "$TMP/tjener-$port.txt", 'a']], $pipes, null, $miljo);
    $tjenere[] = $p;
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $en, $et, 0.2);
        if ($s) { fclose($s); return; }
        usleep(100000);
    }
    throw new RuntimeException("Tjeneren på port $port startet ikke (er porten ledig?).");
}

function stopp_tjenere(): void
{
    global $tjenere;
    foreach ($tjenere as $p) { proc_terminate($p); proc_close($p); }
    $tjenere = [];
}

/** HTTP mot webroten. Gir [kode, kropp, sekunder]. */
function http(string $metode, string $sti, string $kropp = '', array $hoder = []): array
{
    global $WEB_PORT, $svar;
    $c = curl_init("http://127.0.0.1:$WEB_PORT$sti");
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $metode, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300, CURLOPT_HTTPHEADER => $hoder]);
    if ($kropp !== '') curl_setopt($c, CURLOPT_POSTFIELDS, $kropp);
    $t = microtime(true);
    $b = (string) curl_exec($c);
    $r = [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $b, microtime(true) - $t];
    curl_close($c);
    $svar[] = $b;
    return $r;
}

/** Hodene til en webhook. $signatur: null = riktig, false = ingen, ellers en hemmelighet å signere med. */
function hoder(string $hendelse, string $kropp, string $levering, $signatur = null, string $type = 'application/json'): array
{
    global $HEMMELIGHET;
    $h = ["Content-Type: $type", "X-GitHub-Event: $hendelse", "X-GitHub-Delivery: $levering", 'User-Agent: GitHub-Hookshot/test'];
    if ($signatur !== false) $h[] = 'X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $kropp, $signatur ?? $HEMMELIGHET);
    return $h;
}

function utgivelse_kropp(string $tag, string $repo = 'magnehg/stokkoykartet', string $action = 'published', bool $forhand = false): string
{
    return json_encode(['action' => $action, 'release' => ['tag_name' => $tag, 'draft' => false, 'prerelease' => $forhand],
        'repository' => ['full_name' => $repo]]);
}

$nr = 0;
/** Sender en signert utgivelse og venter til jobben er ferdig. Gir [kode, siste.json]. */
function utgivelse(string $tag): array
{
    global $nr;
    $levering = 'lev-' . (++$nr) . '-' . bin2hex(random_bytes(3));
    $kropp = utgivelse_kropp($tag);
    [$kode, , $sek] = http('POST', '/oppdatering/', $kropp, hoder('release', $kropp, $levering));
    $start = microtime(true);
    $s = $kode === 202 ? vent($levering) : [];
    return [$kode, $s, $sek, microtime(true) - $start];
}

function vent(string $levering): array
{
    global $WEB;
    $slutt = microtime(true) + 300;
    while (microtime(true) < $slutt) {
        $s = json_decode((string) @file_get_contents("$WEB/oppdatering/tilstand/siste.json"), true);
        if (is_array($s) && ($s['levering'] ?? '') === $levering) return $s;
        usleep(100000);
    }
    return ['resultat' => 'tidsavbrudd'];
}

function skriv_konfig(array $endre = []): void
{
    global $WEB, $HEMMELIGHET, $TOKEN, $API_PORT, $REPONAVN, $KONFIG_HASH;
    $k = ['hemmelighet' => $HEMMELIGHET, 'github_token' => $TOKEN, 'repo' => $REPONAVN, 'omrader' => ['stoksund', 'halten'], 'forside' => true,
        'github_url' => "http://127.0.0.1:$API_PORT", 'las_vent' => 5];
    foreach ($endre as $n => $v) { if ($v === null) unset($k[$n]); else $k[$n] = $v; }
    $alle = ['barentswatch_ais' => ['klient_id' => 'test-klient', 'hemmelighet' => 'test-bw'], 'kart_oppdatering' => $k];
    file_put_contents("$WEB/kart-nokler.php", "<?php http_response_code(404); exit; ?>\n" . json_encode($alle, JSON_PRETTY_PRINT) . "\n");
    $KONFIG_HASH = hash_file('sha256', "$WEB/kart-nokler.php");
}

function api_kall(): int
{
    global $LOGG, $API_PORT;
    return count(array_filter(@file($LOGG) ?: [], fn ($l) => str_starts_with($l, "$API_PORT ")));
}

/**
 * Lager en utgivelse vX.Y av grunnzipene, med endringer: $endre[omrade] = function (ZipArchive $z) {…}.
 * $etter($mappe) kan endre filene før sjekksummene regnes ut.
 */
function lag_utgivelse(string $v, array $endre = [], ?callable $summer = null, ?callable $etter = null): void
{
    global $UTG, $KILDE, $KART;
    $d = "$UTG/v$v";
    mkdir($d, 0755, true);
    foreach (['stoksund', 'halten'] as $o) {
        copy("$KILDE/$o.zip", "$d/$o-$v.zip");
        if (isset($endre[$o])) {
            $z = new ZipArchive();
            $z->open("$d/$o-$v.zip");
            $endre[$o]($z);
            $z->close();
        }
    }
    $forside = (string) file_get_contents("$KART/forside/index.html");
    file_put_contents("$d/forside-$v.html", str_replace('<head>', "<head>\n<!-- testutgivelse $v -->", $forside));
    if ($etter) $etter($d);
    $linjer = '';
    foreach (["stoksund-$v.zip", "halten-$v.zip", "forside-$v.html"] as $f) $linjer .= hash_file('sha256', "$d/$f") . "  $f\n";
    if ($summer) $linjer = $summer($linjer);
    file_put_contents("$d/sjekksummer-$v.txt", $linjer);
}

/** Ligger filene i zipen (uten nøkler og bufre) i området på webroten? Gir antall avvik. */
function avvik_mot_zip(string $zipfil, string $o): int
{
    global $WEB;
    $z = new ZipArchive();
    $z->open($zipfil);
    $avvik = 0;
    for ($i = 0; $i < $z->numFiles; $i++) {
        $n = $z->getNameIndex($i);
        $rel = substr($n, strlen($o) + 1);
        if (str_ends_with($n, '/') || preg_match('/(^|\/)konfig\.php$|-cache/', $rel)) continue;
        if (!is_file("$WEB/$o/$rel") || hash_file('sha256', "$WEB/$o/$rel") !== hash('sha256', (string) $z->getFromIndex($i))) $avvik++;
    }
    $z->close();
    return $avvik;
}

function kopier_i(string $o): array
{
    global $WEB;
    return glob("$WEB/oppdatering/sikkerhetskopier/$o-*.zip") ?: [];
}

/** Starter opp_jobb($versjon) i en egen PHP-prosess (CLI) mot den falske webroten. Gir prosessen. */
function start_jobb(string $versjon, string $levering)
{
    global $WEB, $TMP;
    $kode = "<?php\nconst OPPDATERING = true;\nforeach (['konfig', 'tilstand', 'github', 'pakke', 'legg-ut'] as \$f) require " . var_export("$WEB/oppdatering/lib/", true)
        . " . \$f . '.php';\nopp_jobb(" . var_export($versjon, true) . ', ' . var_export($levering, true) . ");\n";
    file_put_contents("$TMP/barn.php", $kode);
    return proc_open(['php', "$TMP/barn.php"], [0 => ['pipe', 'r'], 1 => ['file', "$TMP/barn.txt", 'a'], 2 => ['file', "$TMP/barn.txt", 'a']], $pipes);
}

register_shutdown_function(function () use (&$TMP, $valg) {
    stopp_tjenere();
    if (!isset($valg['behold'])) slett_mappe($TMP);
});

// ---------------------------------------------------------------------------------------------------------------------
echo "Forbereder (midlertidig mappe $TMP)\n";
if (isset($valg['zipper'])) {
    foreach (['stoksund', 'halten'] as $o) {
        $f = glob(rtrim((string) $valg['zipper'], '/') . "/$o-*.zip")[0] ?? null;
        if (!$f) { fwrite(STDERR, "Fant ikke $o-*.zip i --zipper\n"); exit(2); }
        copy($f, "$KILDE/$o.zip");
    }
} else {
    if (!is_file("$KART/verktoy/lag-zip.py")) { fwrite(STDERR, "Fant ikke $KART/verktoy/lag-zip.py (bruk --stokkoykartet eller --zipper)\n"); exit(2); }
    preg_match("/KART4_VERSJON\\s*=\\s*'([^']+)'/", (string) file_get_contents("$KART/api.php"), $m);
    $kv = $m[1] ?? '0.0';
    foreach (['stoksund', 'halten'] as $o) {
        $zip = "$KART/$o-$kv.zip";
        $fantes = is_file($zip);
        if ($fantes) rename($zip, "$TMP/gammel-$o-$kv.zip"); // en zip som lå der fra før, legges tilbake etterpå
        exec('python3 ' . escapeshellarg("$KART/verktoy/lag-zip.py") . ' ' . escapeshellarg($o) . ' ' . escapeshellarg($kv) . ' 2>&1', $ut, $rk);
        if ($rk !== 0 || !is_file($zip)) { fwrite(STDERR, "lag-zip.py feilet:\n" . implode("\n", $ut) . "\n"); exit(2); }
        rename($zip, "$KILDE/$o.zip");
        if ($fantes) rename("$TMP/gammel-$o-$kv.zip", $zip);
        echo "  lag-zip.py $o $kv: " . end($ut) . "\n";
    }
}

// Den falske webroten: oppdatereren, nøklene, en gammel forside og en eldre stoksund med nøkkel og bufre. Halten finnes ikke ennå.
kopier_mappe("$REPO/oppdatering", "$WEB/oppdatering");
slett_mappe("$WEB/oppdatering/tilstand");
slett_mappe("$WEB/oppdatering/sikkerhetskopier");
skriv_konfig();
file_put_contents("$WEB/index.html", "<!doctype html><html><body>Gammel forside</body></html>\n");
$z = new ZipArchive();
$z->open("$KILDE/stoksund.zip");
$z->extractTo($WEB);
$z->close();
file_put_contents("$WEB/stoksund/api.php", preg_replace("/KART4_VERSJON = '[^']+'/", "KART4_VERSJON = '0.20'", (string) file_get_contents("$WEB/stoksund/api.php")));
file_put_contents("$WEB/stoksund/kart.css", "/* gammel */\n");
unlink("$WEB/stoksund/nokler.php");
file_put_contents("$WEB/stoksund/konfig.php", "<?php return ['barentswatch' => ['klient_id' => 'x', 'hemmelighet' => 'y']];\n");
file_put_contents("$WEB/stoksund/data/bygninger.json.gz-cache", 'buffer');
file_put_contents("$WEB/stoksund/data/bygninger.json.gz-cache.lock", '');
file_put_contents("$WEB/stoksund/data/bw-token-ais-cache.json", '{"token":"buffer"}');
mkdir("$WEB/stoksund/data/historisk-cache");
file_put_contents("$WEB/stoksund/data/historisk-cache/1992-01-01.json", '{"dogn":"buffer"}');
file_put_contents("$WEB/stoksund/egen.html", "Lagt her for hånd\n");
$URORT = ['kart-nokler.php', 'stoksund/konfig.php', 'stoksund/data/bygninger.json.gz-cache', 'stoksund/data/bygninger.json.gz-cache.lock',
    'stoksund/data/bw-token-ais-cache.json', 'stoksund/data/historisk-cache/1992-01-01.json', 'stoksund/egen.html'];
$urortFor = array_map(fn ($f) => hash_file('sha256', "$WEB/$f"), array_combine($URORT, $URORT));
$urortOk = function () use ($URORT, $urortFor, $WEB): bool {
    global $KONFIG_HASH;
    if (!is_file("$WEB/kart-nokler.php") || hash_file('sha256', "$WEB/kart-nokler.php") !== $KONFIG_HASH) return false;
    foreach ($URORT as $f) {
        if (!is_file("$WEB/$f")) return false;
        if ($f !== 'kart-nokler.php' && hash_file('sha256', "$WEB/$f") !== $urortFor[$f]) return false;
    }
    return true;
};

// Utgivelsene
lag_utgivelse('0.22');
lag_utgivelse('0.23', ['stoksund' => function (ZipArchive $z) {
    $z->addFromString('stoksund/konfig.php', "<?php // fra zipen, skal ikke skrives\n");
    $z->addFromString('stoksund/data/ny-cache.json', '{}');
    $z->addFromString('stoksund/fjernes-0.24.txt', "ligger i 0.23\n");
}]);
lag_utgivelse('0.24', [
    'stoksund' => fn (ZipArchive $z) => $z->deleteName('stoksund/konfig.eksempel.php'),
    'halten' => fn (ZipArchive $z) => $z->deleteName('halten/nokler.php'),
]);
lag_utgivelse('0.25', [], fn (string $l) => preg_replace('/^[0-9a-f]{64}(  halten-0\.25\.zip)$/m', str_repeat('0', 64) . '$1', $l));
lag_utgivelse('0.26', ['stoksund' => fn (ZipArchive $z) => $z->addFromString('stoksund/../utenfor.txt', 'ut')]);
lag_utgivelse('0.27', ['halten' => fn (ZipArchive $z) => $z->addFromString('/halten/absolutt.txt', 'abs')]);
lag_utgivelse('0.28', ['stoksund' => function (ZipArchive $z) {
    $z->addFromString('stoksund/lenke', '/etc/passwd');
    $z->setExternalAttributesName('stoksund/lenke', ZipArchive::OPSYS_UNIX, (0120777 << 16));
}]);
lag_utgivelse('0.29', ['stoksund' => function (ZipArchive $z) {
    $z->addFromString('stoksund/ny-0.29.txt', "ny i 0.29\n");
    $z->addFromString('stoksund/kart.css', "/* endret i 0.29 */\n");
    $z->deleteName('stoksund/ais.php');
}]);
lag_utgivelse('0.30', ['halten' => fn (ZipArchive $z) => $z->addFromString('halten/zz-utenom/annet.txt', 'annet')]);
// 0.31: en fil som oppgir feil størrelse i zipen (2 MB nuller, men 1000 byte i både den lokale headeren og sentralkatalogen)
lag_utgivelse('0.31', ['stoksund' => fn (ZipArchive $z) => $z->addFromString('stoksund/zz-stor.bin', str_repeat("\0", 2 * 1024 * 1024))], null,
    function (string $d): void {
        $fil = "$d/stoksund-0.31.zip";
        $b = (string) file_get_contents($fil);
        $navn = 'stoksund/zz-stor.bin';
        for ($p = strpos($b, $navn); $p !== false; $p = strpos($b, $navn, $p + 1)) {
            if (substr($b, $p - 30, 4) === "PK\x03\x04") $b = substr_replace($b, pack('V', 1000), $p - 30 + 22, 4);
            if (substr($b, $p - 46, 4) === "PK\x01\x02") $b = substr_replace($b, pack('V', 1000), $p - 46 + 24, 4);
        }
        file_put_contents($fil, $b);
    });
// 0.32: zipen og sjekksumfilen stemmer med hverandre, men ikke med sjekksummen GitHub oppgir (et vedlegg som er byttet ut)
lag_utgivelse('0.32', ['stoksund' => fn (ZipArchive $z) => $z->addFromString('stoksund/byttet.txt', 'byttet')], null,
    fn (string $d) => touch("$d/.feil-digest"));
// 0.29 har ingen digest i API-et (eldre utgivelser): da gjelder bare sjekksumfilen
touch("$UTG/v0.29/.uten-digest");
$sjekkNavn = function (string $fil, string $navn): bool {
    $z = new ZipArchive();
    $z->open($fil);
    $ok = $z->locateName($navn) !== false;
    $z->close();
    return $ok;
};
sjekk($sjekkNavn("$UTG/v0.26/stoksund-0.26.zip", 'stoksund/../utenfor.txt') && $sjekkNavn("$UTG/v0.27/halten-0.27.zip", '/halten/absolutt.txt'),
    'testzipene med «..» og absolutt sti har stiene urørt');

$miljo = ['TEST_UTGIVELSER' => $UTG, 'TEST_REPO' => $REPONAVN, 'TEST_TOKEN' => $TOKEN, 'TEST_LAGRING' => "http://127.0.0.1:$LAGRING_PORT",
    'TEST_API_PORT' => (string) $API_PORT, 'TEST_LOGG' => $LOGG, 'TEST_LEKKET' => $LEKKET];
start_tjener($API_PORT, escapeshellarg(__DIR__ . '/test-github.php'), $miljo);
start_tjener($LAGRING_PORT, escapeshellarg(__DIR__ . '/test-github.php'), $miljo);
start_tjener($WEB_PORT, '-t ' . escapeshellarg($WEB), ['PHP_CLI_SERVER_WORKERS' => '4']);

// ---------------------------------------------------------------------------------------------------------------------
echo "\nStatussiden og signaturen\n";
[$kode, $side] = http('GET', '/oppdatering/');
sjekk($kode === 200 && str_contains($side, 'Ingen oppdatering ennå'), "GET viser statussiden før første oppdatering ($kode)");
$for = bilde($WEB);
$kropp = utgivelse_kropp('v0.23');
[$kode] = http('POST', '/oppdatering/', $kropp, hoder('release', $kropp, 'sig-1', false));
sjekk($kode === 401, "uten signatur: 401 ($kode)");
[$kode] = http('POST', '/oppdatering/', $kropp, hoder('release', $kropp, 'sig-2', 'feil-hemmelighet'));
sjekk($kode === 401, "feil signatur: 401 ($kode)");
[$kode] = http('POST', '/oppdatering/', $kropp, array_merge(hoder('release', $kropp, 'sig-3', false), ['X-Hub-Signature-256: sha256=' . str_repeat('a', 64)]));
sjekk($kode === 401, "signatur med feil verdi: 401 ($kode)");
[$kode] = http('POST', '/oppdatering/', $kropp . ' ', hoder('release', $kropp, 'sig-4'));
sjekk($kode === 401, "signaturen for en annen kropp: 401 ($kode)");
[$kode] = http('POST', '/oppdatering/', '{ugyldig', hoder('release', '{annet', 'sig-5'));
sjekk($kode === 401, "ugyldig JSON med feil signatur: 401, ikke 400 ($kode)");
sjekk(bilde($WEB) === $for && api_kall() === 0, 'feil signatur endrer ingenting (heller ikke loggen) og kontakter ikke GitHub' . forskjell($for, bilde($WEB)));
skriv_konfig(['hemmelighet' => null]);
[$kode] = http('POST', '/oppdatering/', $kropp, hoder('release', $kropp, 'sig-6', ''));
sjekk($kode === 503, "uten hemmelighet i konfigurasjonen: 503, ingen signatur godtas ($kode)");
[, $side] = http('GET', '/oppdatering/', '');
sjekk(str_contains($side, '«hemmelighet» mangler'), 'statussiden sier at hemmeligheten mangler');
skriv_konfig(['hemmelighet' => 'kort-hemmelighet']);
[$kode] = http('POST', '/oppdatering/', $kropp, hoder('release', $kropp, 'sig-7', 'kort-hemmelighet'));
sjekk($kode === 503, "for kort hemmelighet i konfigurasjonen: 503 ($kode)");
[, $side] = http('GET', '/oppdatering/', '');
sjekk(str_contains($side, 'for kort') && !str_contains($side, 'kort-hemmelighet'), 'statussiden sier at hemmeligheten er for kort, uten å vise den');
skriv_konfig(['github_token' => null]);
[, $side] = http('GET', '/oppdatering/', '');
sjekk(str_contains($side, '«github_token» mangler'), 'statussiden sier at tokenet mangler');
// Feilen fra brukeren 12.12.2026: manglende komma og kart_oppdatering som ikke er lukket
skriv_konfig();
$ok = file_get_contents("$WEB/kart-nokler.php");
file_put_contents("$WEB/kart-nokler.php", "<?php http_response_code(404); exit; // Nøkler\n\n{\n \"kart_oppdatering\": {\n  \"hemmelighet\": \"" . $HEMMELIGHET . "\"\n  \"github_token\": \"x\"\n \"barentswatch_ais\": {}}\n}\n");
[$kode] = http('POST', '/oppdatering/', $kropp, hoder('release', $kropp, 'sig-7b'));
[, $side] = http('GET', '/oppdatering/', '');
sjekk($kode === 503 && str_contains($side, 'er ugyldig') && !str_contains($side, $HEMMELIGHET), "ugyldig JSON: 503 og statussiden sier at JSON-en er ugyldig ($kode)");
file_put_contents("$WEB/kart-nokler.php", "<?php http_response_code(404); exit; ?>\n{\"barentswatch_ais\": {\"kart_oppdatering\": {}}}\n");
[, $side] = http('GET', '/oppdatering/', '');
sjekk(str_contains($side, 'mangler nøkkelen «kart_oppdatering» på øverste nivå'), 'statussiden sier at kart_oppdatering ikke står på øverste nivå');
file_put_contents("$WEB/kart-nokler.php", $ok);
file_put_contents("$WEB/kart-nokler.php", "<?php http_response_code(404); exit; ?>\n\xEF\xBB\xBF" . substr($ok, strpos($ok, "\n") + 1));
[, $side] = http('GET', '/oppdatering/', '');
sjekk(str_contains($side, 'I orden'), 'BOM foran JSON-en godtas');
skriv_konfig();
[, $side] = http('GET', '/oppdatering/', '');
sjekk(str_contains($side, 'I orden') && !str_contains($side, $HEMMELIGHET) && !str_contains($side, $TOKEN), 'statussiden sier «I orden» og viser ingen nøkler');
[$kode] = http('PUT', '/oppdatering/', '');
sjekk($kode === 405, "PUT: 405 ($kode)");

echo "\nHendelser som ikke skal legges ut\n";
$for = nett();
[$kode, $b] = http('POST', '/oppdatering/', '{"zen":"test"}', hoder('ping', '{"zen":"test"}', 'ping-1'));
sjekk($kode === 200 && trim($b) === 'OK', "ping: 200 OK ($kode)");
[$kode] = http('POST', '/oppdatering/', '{}', hoder('push', '{}', 'push-1'));
sjekk($kode === 200, "push: 200, ignorert ($kode)");
[$kode] = http('POST', '/oppdatering/', '{ugyldig', hoder('release', '{ugyldig', 'json-1'));
sjekk($kode === 400, "ugyldig JSON med riktig signatur: 400 ($kode)");
$k = utgivelse_kropp('v0.23', 'magnehg/annet');
[$kode] = http('POST', '/oppdatering/', $k, hoder('release', $k, 'repo-1'));
sjekk($kode === 200, "annet repo: 200, ignorert ($kode)");
$k = utgivelse_kropp('v0.23', 'magnehg/stokkoykartet', 'created');
[$kode] = http('POST', '/oppdatering/', $k, hoder('release', $k, 'akt-1'));
sjekk($kode === 200, "action created: 200, ignorert ($kode)");
$k = utgivelse_kropp('v0.23', 'magnehg/stokkoykartet', 'published', true);
[$kode, $b] = http('POST', '/oppdatering/', $k, hoder('release', $k, 'forhand-1'));
sjekk($kode === 200 && str_contains($b, 'forhåndsutgivelse'), "forhåndsutgivelse (prerelease): 200, ignorert ($kode)");
foreach (['0.23', 'v0.23.1', 'v1', 'test', 'v0.23-beta', 'v0.23 ', "v0.23\n"] as $t) {
    $k = utgivelse_kropp($t);
    [$kode, $b] = http('POST', '/oppdatering/', $k, hoder('release', $k, 'tag-' . md5($t)));
    sjekk($kode === 200 && str_contains($b, 'vX.Y'), 'taggen ' . json_encode($t) . " er ikke vX.Y: 200, ignorert ($kode)");
}
sjekk(nett() === $for && api_kall() === 0, 'ingen av dem endret noe eller kontaktet GitHub' . forskjell($for, nett()));

echo "\nUtgivelsen 0.23 (første gang)\n";
[$kode, $s, $sek, $jobb] = utgivelse('v0.23');
sjekk($kode === 202 && $sek < 10, sprintf('svar 202 etter %.2f s, før jobben var ferdig (jobben tok %.1f s til)', $sek, $jobb));
sjekk(($s['resultat'] ?? '') === 'lagt_ut', 'resultat: lagt_ut (' . ($s['resultat'] ?? '?') . ': ' . ($s['melding'] ?? '') . ')');
sjekk(avvik_mot_zip("$UTG/v0.23/stoksund-0.23.zip", 'stoksund') === 0, 'stoksund har alle filene fra zipen');
sjekk(avvik_mot_zip("$UTG/v0.23/halten-0.23.zip", 'halten') === 0, 'halten er laget med alle filene fra zipen');
sjekk(str_contains((string) file_get_contents("$WEB/stoksund/api.php"), "KART4_VERSJON = '"), 'stoksund/api.php er byttet ut');
sjekk(is_file("$WEB/stoksund/.htaccess") && is_file("$WEB/halten/.htaccess"), '.htaccess fra zipen er lagt ut');
sjekk($urortOk(), 'kart-nokler.php, konfig.php, bufrene, data/historisk-cache/ og egen.html er urørt');
sjekk(!str_contains((string) file_get_contents("$WEB/stoksund/konfig.php"), 'fra zipen') && !is_file("$WEB/stoksund/data/ny-cache.json"), 'konfig.php og bufre i zipen er hoppet over');
sjekk(file_get_contents("$WEB/index.html") === file_get_contents("$UTG/v0.23/forside-0.23.html"), 'forsiden er skrevet til webroten');
sjekk(count(kopier_i('stoksund')) === 1 && count(kopier_i('halten')) === 0, 'sikkerhetskopi av stoksund (halten fantes ikke)');
$kz = new ZipArchive();
$kz->open(kopier_i('stoksund')[0]);
sjekk($kz->locateName('egen.html') !== false && $kz->locateName('konfig.php') === false && $kz->locateName('data/bygninger.json.gz-cache') === false
    && str_contains((string) $kz->getFromName('api.php'), "'0.20'"), 'sikkerhetskopien har den gamle koden, men ikke nøkkelen og bufrene');
$kz->close();
sjekk(count(glob("$WEB/oppdatering/sikkerhetskopier/forside-*.html") ?: []) === 1, 'sikkerhetskopi av den gamle forsiden');
sjekk(!is_file($LEKKET), 'tokenet ble ikke sendt videre til lagringen');
sjekk(count(array_filter(file($LOGG) ?: [], fn ($l) => str_starts_with($l, "$LAGRING_PORT "))) === 4, 'vedleggene ble hentet fra lagringen etter omdirigeringen');
$st = json_decode((string) file_get_contents("$WEB/oppdatering/tilstand/stoksund.json"), true);
sjekk(($st['versjon'] ?? '') === '0.23' && in_array('fjernes-0.24.txt', $st['filer'] ?? [], true) && !in_array('konfig.php', $st['filer'] ?? [], true), 'tilstanden husker versjonen og filene');
sjekk(!array_filter(array_keys(bilde($WEB)), fn ($f) => str_ends_with($f, '.oppdatering-ny') || str_ends_with($f, '.ny')) && !glob("$WEB/oppdatering/tilstand/nedlasting/*"), 'ingen midlertidige filer igjen');

echo "\nSamme versjon igjen, og en eldre\n";
$for = nett(); $kall = api_kall();
$k = utgivelse_kropp('v0.23');
[$kode] = http('POST', '/oppdatering/', 'payload=' . urlencode($k), hoder('release', 'payload=' . urlencode($k), 'igjen-1', null, 'application/x-www-form-urlencoded'));
$s = vent('igjen-1');
sjekk($kode === 202 && ($s['resultat'] ?? '') === 'ingen_endring', 'v0.23 igjen (skjemaformat): ingen_endring (' . ($s['resultat'] ?? '?') . ')');
[$kode, $s] = utgivelse('v0.22');
sjekk(($s['resultat'] ?? '') === 'avvist', 'v0.22 (eldre): avvist (' . ($s['resultat'] ?? '?') . ')');
sjekk(nett() === $for && api_kall() === $kall, 'ingenting endret, GitHub ikke kontaktet' . forskjell($for, nett()));

echo "\nUtgivelsen 0.24: filer fjernet\n";
file_put_contents("$WEB/stoksund/handlagt.txt", "for hånd etter 0.23\n");
[$kode, $s] = utgivelse('v0.24');
sjekk(($s['resultat'] ?? '') === 'lagt_ut', 'resultat: lagt_ut (' . ($s['resultat'] ?? '?') . ': ' . ($s['melding'] ?? '') . ')');
sjekk(!is_file("$WEB/stoksund/konfig.eksempel.php") && !is_file("$WEB/stoksund/fjernes-0.24.txt") && !is_file("$WEB/halten/nokler.php"), 'filene oppdatereren la ut i 0.23, men som mangler i 0.24, er slettet');
sjekk(is_file("$WEB/stoksund/handlagt.txt") && $urortOk(), 'filer den ikke la ut selv (egen.html, handlagt.txt), nøklene og bufrene står');
sjekk(avvik_mot_zip("$UTG/v0.24/stoksund-0.24.zip", 'stoksund') === 0 && avvik_mot_zip("$UTG/v0.24/halten-0.24.zip", 'halten') === 0, 'begge områdene er som i 0.24');
sjekk(count(kopier_i('halten')) === 1, 'sikkerhetskopi av halten nå');

echo "\nUtgivelser som skal avvises\n";
foreach (['0.25' => 'feil sjekksum', '0.26' => 'zip med «..»', '0.27' => 'zip med absolutt sti', '0.28' => 'zip med symlenke'] as $v => $hva) {
    $for = nett();
    $kopier = count(kopier_i('stoksund')) + count(kopier_i('halten'));
    [$kode, $s] = utgivelse("v$v");
    sjekk(($s['resultat'] ?? '') === 'avvist' && nett() === $for && $kopier === count(kopier_i('stoksund')) + count(kopier_i('halten')),
        "$hva (v$v): avvist, ingenting endret (" . ($s['resultat'] ?? '?') . ': ' . ($s['melding'] ?? '') . ')' . forskjell($for, nett()));
}
sjekk(!file_exists("$WEB/utenfor.txt") && !file_exists("$WEB/stoksund/lenke") && !file_exists('/halten/absolutt.txt'), 'ingenting skrevet utenfor områdene');
$for = nett();
[$kode, $s] = utgivelse('v0.32');
sjekk(($s['resultat'] ?? '') === 'avvist' && str_contains($s['melding'] ?? '', 'GitHub oppgir') && nett() === $for,
    'vedlegg som ikke stemmer med sjekksummen GitHub oppgir (v0.32): avvist, ingenting endret (' . ($s['resultat'] ?? '?') . ': ' . ($s['melding'] ?? '') . ')');
[$kode, $s] = utgivelse('v0.31');
sjekk(in_array($s['resultat'] ?? '', ['avvist', 'feil'], true) && nett() === $for && !is_file("$WEB/stoksund/zz-stor.bin"),
    'fil som oppgir feil størrelse i zipen (v0.31): stoppet, alt rullet tilbake (' . ($s['resultat'] ?? '?') . ': ' . ($s['melding'] ?? '') . ')' . forskjell($for, nett()));

echo "\nFeil midt i (0.30): tilbakerulling\n";
// halten/zz-utenom/annet.txt kommer sist i zipen; en mappe med det navnet gjør at skrivingen feiler etter at stoksund er lagt ut
mkdir("$WEB/halten/zz-utenom/annet.txt", 0755, true);
$for = nett();
$forside = file_get_contents("$WEB/index.html");
[$kode, $s] = utgivelse('v0.30');
sjekk(($s['resultat'] ?? '') === 'feil', 'resultat: feil (' . ($s['resultat'] ?? '?') . ': ' . ($s['melding'] ?? '') . ')');
sjekk(nett() === $for, 'stoksund, halten og forsiden er rullet tilbake' . forskjell($for, nett()));
sjekk(file_get_contents("$WEB/index.html") === $forside && (json_decode((string) file_get_contents("$WEB/oppdatering/tilstand/stoksund.json"), true)['versjon'] ?? '') === '0.24',
    'tilstanden er fortsatt 0.24');
slett_mappe("$WEB/halten/zz-utenom");

echo "\nWebhotell som har slått av set_time_limit og ignore_user_abort\n";
start_tjener($WEB_PORT + 3, '-d disable_functions=set_time_limit,ignore_user_abort -t ' . escapeshellarg($WEB));
$k = utgivelse_kropp('v0.24');
$c = curl_init('http://127.0.0.1:' . ($WEB_PORT + 3) . '/oppdatering/');
curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $k, CURLOPT_HTTPHEADER => hoder('release', $k, 'avslatt-1'), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
$svar[] = (string) curl_exec($c);
$kode = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE);
curl_close($c);
$s = vent('avslatt-1');
$tl = (string) @file_get_contents("$TMP/tjener-" . ($WEB_PORT + 3) . '.txt');
sjekk($kode === 202 && ($s['resultat'] ?? '') === 'ingen_endring' && !str_contains($tl, 'Fatal'), "202 og jobben kjører uten fatal feil ($kode, " . ($s['resultat'] ?? '?') . ')');

echo "\nJobben stoppes midt i (kill -9): neste jobb ruller tilbake\n";
$for = nett();
$forsideFor = file_get_contents("$WEB/index.html");
$p = start_jobb('0.29', 'drept-1');
$journal = "$WEB/oppdatering/tilstand/journal.json";
$sett = false;
$slutt = microtime(true) + 120;
while (microtime(true) < $slutt) {
    $jn = json_decode((string) @file_get_contents($journal), true);
    if (is_array($jn) && !empty($jn['omrader'][0]['kopi'])) { $sett = true; break; } // sikkerhetskopien er laget, skrivingen begynner
    if (!proc_get_status($p)['running']) break;
    usleep(2000);
}
usleep(150000); // la den skrive noen filer
proc_terminate($p, 9);
proc_close($p);
$st = json_decode((string) @file_get_contents("$WEB/oppdatering/tilstand/status.json"), true);
sjekk($sett && is_file($journal) && ($st['resultat'] ?? '') === 'pagar', 'jobben ble drept mens filene ble skrevet; journalen og status «pågår» ligger igjen');
[$kode, $side] = http('GET', '/oppdatering/');
sjekk(str_contains($side, 'Pågår'), 'statussiden viser at en jobb pågår eller ble avbrutt');
[$kode, $s] = utgivelse('v0.24');
$logg = (string) file_get_contents("$WEB/oppdatering/tilstand/logg.txt");
sjekk(($s['resultat'] ?? '') === 'ingen_endring' && str_contains($logg, 'ble avbrutt') && nett() === $for && file_get_contents("$WEB/index.html") === $forsideFor,
    'neste jobb rullet tilbake til 0.24 (' . ($s['resultat'] ?? '?') . ')' . forskjell($for, nett()));
sjekk(!is_file($journal) && !glob("$WEB/oppdatering/sikkerhetskopier/*.zip.*") && !array_filter(array_keys(bilde($WEB)), fn ($f) => str_ends_with($f, '.oppdatering-ny')),
    'journalen og de midlertidige filene er ryddet bort');

echo "\nLåsen og samtidighet (0.29)\n";
$for = nett();
skriv_konfig(['las_vent' => 1]);
$las = fopen("$WEB/oppdatering/tilstand/las", 'c');
flock($las, LOCK_EX);
[$kode, $s] = utgivelse('v0.29');
sjekk(($s['resultat'] ?? '') === 'opptatt' && nett() === $for, 'mens en annen holder låsen: opptatt, ingenting endret (' . ($s['resultat'] ?? '?') . ')');
flock($las, LOCK_UN);
fclose($las);
skriv_konfig(['las_vent' => 120]);
$k = utgivelse_kropp('v0.29');
$mh = curl_multi_init();
$hs = [];
foreach (['sam-1', 'sam-2'] as $lev) {
    $c = curl_init("http://127.0.0.1:$WEB_PORT/oppdatering/");
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $k, CURLOPT_HTTPHEADER => hoder('release', $k, $lev), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 300]);
    curl_multi_add_handle($mh, $c);
    $hs[$lev] = $c;
}
$resultater = [];
$slutt = microtime(true) + 300;
do {
    curl_multi_exec($mh, $aktive);
    curl_multi_select($mh, 0.1);
    $logg = (string) @file_get_contents("$WEB/oppdatering/tilstand/logg.txt");
    foreach (['sam-1', 'sam-2'] as $lev) {
        if (!isset($resultater[$lev]) && preg_match('/\[' . $lev . '\] Utgivelsen 0\.29 (er lagt ut|er allerede installert)/', $logg, $m)) $resultater[$lev] = $m[1];
    }
} while (count($resultater) < 2 && microtime(true) < $slutt);
$koder = [];
foreach ($hs as $lev => $c) { $koder[] = (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE); $svar[] = (string) curl_multi_getcontent($c); curl_multi_remove_handle($mh, $c); curl_close($c); }
curl_multi_close($mh);
sort($resultater);
sjekk($koder === [202, 202], 'begge samtidige webhooker fikk 202 (' . implode(', ', $koder) . ')');
sjekk(array_values($resultater) === ['er allerede installert', 'er lagt ut'], 'den ene la ut 0.29, den andre ventet på låsen og fant den installert');
sjekk(avvik_mot_zip("$UTG/v0.29/stoksund-0.29.zip", 'stoksund') === 0 && !is_file("$WEB/stoksund/ais.php") && is_file("$WEB/stoksund/ny-0.29.txt"), 'stoksund er som i 0.29');
skriv_konfig();

echo "\nTil slutt\n";
[$kode, $s] = utgivelse('v0.30');
sjekk(($s['resultat'] ?? '') === 'lagt_ut' && avvik_mot_zip("$UTG/v0.30/halten-0.30.zip", 'halten') === 0, '0.30 legges ut når hindringen er borte (' . ($s['resultat'] ?? '?') . ')');
sjekk(count(kopier_i('stoksund')) === 3 && count(kopier_i('halten')) === 3 && count(glob("$WEB/oppdatering/sikkerhetskopier/forside-*.html") ?: []) <= 3,
    'de 3 siste sikkerhetskopiene per område er beholdt (stoksund ' . count(kopier_i('stoksund')) . ', halten ' . count(kopier_i('halten')) . ')');
sjekk($urortOk(), 'nøklene og bufrene er fortsatt urørt');
[$kode, $side] = http('GET', '/oppdatering/');
sjekk($kode === 200 && str_contains($side, '0.30') && str_contains($side, 'Lagt ut') && !str_contains($side, $WEB) && !str_contains($side, '/'. 'stoksund'),
    'statussiden viser 0.30 og «Lagt ut», uten stier');
$alt = implode("\n", $svar) . (string) @file_get_contents("$WEB/oppdatering/tilstand/logg.txt");
foreach (glob("$WEB/oppdatering/tilstand/*") ?: [] as $f) if (is_file($f)) $alt .= (string) file_get_contents($f);

echo "\nForsiden uten forside.json og en eldre utgivelse\n";
$forsideFor = file_get_contents("$WEB/index.html");
rename("$WEB/oppdatering/tilstand/forside.json", "$TMP/forside.json");
[$kode, $s] = utgivelse('v0.22');
sjekk(($s['resultat'] ?? '') === 'avvist' && file_get_contents("$WEB/index.html") === $forsideFor, 'v0.22 skriver ikke over forsiden når forside.json mangler (' . ($s['resultat'] ?? '?') . ')');
rename("$TMP/forside.json", "$WEB/oppdatering/tilstand/forside.json");
[$kode, $side] = http('GET', '/oppdatering/');
sjekk(preg_match('~Installert versjon</th><td>0\.30</td>~', $side) === 1, 'statussiden viser fortsatt 0.30 som installert');
$alt .= implode("\n", $svar);
sjekk(!str_contains($alt, $HEMMELIGHET) && !str_contains($alt, $TOKEN) && !str_contains($alt, 'test-bw'), 'hemmeligheten og tokenet står aldri i loggen, tilstanden eller svarene');
sjekk(!str_contains((string) @file_get_contents("$WEB/oppdatering/tilstand/logg.txt"), $WEB), 'loggen har ingen stier på webhotellet');
sjekk(!is_file($LEKKET), 'tokenet ble aldri sendt til lagringen');
foreach (file($LOGG) ?: [] as $l) if (!preg_match('/^(\d+) /', $l, $m) || !in_array((int) $m[1], [$API_PORT, $LAGRING_PORT], true)) { sjekk(false, 'bare det etterlignede API-et ble kontaktet'); break; }

$tlogg = (string) @file_get_contents("$TMP/tjener-$WEB_PORT.txt");
if (preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $tlogg)) { sjekk(false, 'PHP-advarsler i tjenerloggen'); echo $tlogg; }

echo "\n$ok ok, $feil feil\n";
exit($feil ? 1 : 0);
