<?php
/**
 * Et etterlignet GitHub-API for verktoy/test.php (ruter for php -S). Leser utgivelsene fra mappen i TEST_UTGIVELSER
 * (<mappe>/<tagg>/<vedlegg>) og fører forespørslene i TEST_LOGG.
 *
 *   API (porten i TEST_API_PORT):
 *     GET /repos/<repo>/releases/tags/<tagg>     utgivelsen med vedleggene (krever tokenet, som et privat repo)
 *     GET /repos/<repo>/releases/assets/<id>     302 videre til lagringen (krever tokenet og Accept: application/octet-stream)
 *   Lagringen (en annen port, som objects.githubusercontent.com):
 *     GET /lagring/<tagg>/<vedlegg>              filen; et Authorization-hode her føres i TEST_LEKKET og gir 403
 */
declare(strict_types=1);

$dir = (string) getenv('TEST_UTGIVELSER');
$repo = (string) getenv('TEST_REPO');
$token = (string) getenv('TEST_TOKEN');
$lagring = (string) getenv('TEST_LAGRING');
$sti = (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH);
$auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
@file_put_contents((string) getenv('TEST_LOGG'), $_SERVER['SERVER_PORT'] . ' ' . $_SERVER['REQUEST_METHOD'] . ' ' . $sti . "\n", FILE_APPEND | LOCK_EX);

function svar(int $kode, $data): never
{
    http_response_code($kode);
    header('Content-Type: application/json');
    echo json_encode($data);
    exit;
}

function vedlegg_id(string $tag, string $navn): int
{
    return crc32("$tag/$navn") & 0x7fffffff;
}

if ((string) $_SERVER['SERVER_PORT'] === (string) getenv('TEST_API_PORT')) {
    if ($auth !== "Bearer $token") svar(404, ['message' => 'Not Found']);
    if (preg_match('~^/repos/' . preg_quote($repo, '~') . '/releases/tags/([^/]+)$~', $sti, $m)) {
        $tag = rawurldecode($m[1]);
        if (!preg_match('/^[A-Za-z0-9._-]+$/D', $tag) || !is_dir("$dir/$tag")) svar(404, ['message' => 'Not Found']);
        $assets = [];
        foreach (scandir("$dir/$tag") ?: [] as $navn) {
            if ($navn[0] === '.') continue;
            $digest = is_file("$dir/$tag/.uten-digest") ? null : 'sha256:' . hash_file('sha256', "$dir/$tag/$navn");
            if (is_file("$dir/$tag/.feil-digest") && str_ends_with($navn, '.zip')) $digest = 'sha256:' . str_repeat('f', 64);
            $assets[] = ['id' => vedlegg_id($tag, $navn), 'name' => $navn, 'size' => filesize("$dir/$tag/$navn"), 'digest' => $digest,
                'url' => 'http://' . $_SERVER['HTTP_HOST'] . "/repos/$repo/releases/assets/" . vedlegg_id($tag, $navn)];
        }
        svar(200, ['tag_name' => $tag, 'draft' => false, 'prerelease' => false, 'assets' => $assets]);
    }
    if (preg_match('~^/repos/' . preg_quote($repo, '~') . '/releases/assets/([0-9]+)$~', $sti, $m)) {
        if (($_SERVER['HTTP_ACCEPT'] ?? '') !== 'application/octet-stream') svar(415, ['message' => 'Accept']);
        foreach (scandir($dir) ?: [] as $tag) {
            if ($tag[0] === '.' || !is_dir("$dir/$tag")) continue;
            foreach (scandir("$dir/$tag") ?: [] as $navn) {
                if ($navn[0] !== '.' && vedlegg_id($tag, $navn) === (int) $m[1]) {
                    http_response_code(302);
                    header("Location: $lagring/lagring/" . rawurlencode($tag) . '/' . rawurlencode($navn) . '?sig=test');
                    exit;
                }
            }
        }
        svar(404, ['message' => 'Not Found']);
    }
    svar(404, ['message' => 'Not Found']);
}

// Lagringen
if ($auth !== '') {
    @file_put_contents((string) getenv('TEST_LEKKET'), $sti . "\n", FILE_APPEND | LOCK_EX);
    http_response_code(403);
    exit;
}
if (preg_match('~^/lagring/([A-Za-z0-9._-]+)/([A-Za-z0-9._-]+)$~', $sti, $m) && is_file("$dir/{$m[1]}/{$m[2]}")) {
    header('Content-Type: application/octet-stream');
    header('Content-Length: ' . filesize("$dir/{$m[1]}/{$m[2]}"));
    readfile("$dir/{$m[1]}/{$m[2]}");
    exit;
}
http_response_code(404);
