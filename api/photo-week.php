<?php
/**
 * Photo of the Week proxy
 *
 * GET api/photo-week.php          -> JSON: caption, credit, date, image URL
 * GET api/photo-week.php?img=HASH -> the mirrored JPEG itself
 *
 * The photo comes from a Google Drive folder through a small Apps Script web
 * app (tools/apps-script/photo-of-the-week.gs) that runs as its owner, so the
 * folder never has to be shared publicly. This proxy calls that script at most
 * once per cache_ttl, copies the image into the cache directory, and serves it
 * from there, so a billboard never waits on Google and never sees the token.
 *
 * The script URL and token are secrets of a sort and live in config.local.php
 * on the server, which is not committed:
 *
 *   <?php
 *   return [
 *       'photo_week' => [
 *           'script_url' => 'https://script.google.com/macros/s/.../exec',
 *           'token'      => 'the TOKEN script property',
 *       ],
 *   ];
 */

declare(strict_types=1);

$config = require __DIR__ . '/../config.php';
require_once __DIR__ . '/lib.php';

$localFile = __DIR__ . '/../config.local.php';
$local     = is_readable($localFile) ? (array) (require $localFile) : [];
$pw        = array_merge((array) ($config['photo_week'] ?? []), (array) ($local['photo_week'] ?? []));

$cacheDir = rtrim((string) $config['cache_dir'], '/');
$imgDir   = $cacheDir . '/photo-week';
$metaFile = $cacheDir . '/photo-week.json';

/* ------------------------------------------------------------ image path */

if (isset($_GET['img'])) {
    $hash = (string) $_GET['img'];
    // Only a 40-character hex name can be served, so this can never read
    // anything outside the photo-week directory.
    if (!preg_match('/^[a-f0-9]{40}$/', $hash)) {
        http_response_code(400);
        exit;
    }
    $file = $imgDir . '/' . $hash . '.jpg';
    if (!is_readable($file)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($file));
    // The name changes whenever the photo does, so it can be cached for good.
    header('Cache-Control: public, max-age=604800, immutable');
    readfile($file);
    exit;
}

/* ------------------------------------------------------------- JSON path */

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=300');

$refresh = isset($_GET['refresh']) && filter_var($_GET['refresh'], FILTER_VALIDATE_BOOLEAN);
$ttl     = (int) ($pw['cache_ttl'] ?? 1800);
$age     = (is_readable($metaFile) && filemtime($metaFile) !== false) ? time() - (int) filemtime($metaFile) : PHP_INT_MAX;
$cached  = is_readable($metaFile) ? @file_get_contents($metaFile) : false;

if (!$refresh && $cached && $age < $ttl) {
    echo $cached;
    exit;
}

$scriptUrl = (string) ($pw['script_url'] ?? '');
$token     = (string) ($pw['token'] ?? '');

if ($scriptUrl === '' || $token === '') {
    if ($cached) {
        echo $cached;
        exit;
    }
    fail(500, 'Photo of the Week is not set up yet: add script_url and token to config.local.php.');
}
if (!preg_match('#^https://script\.google(usercontent)?\.com/#', $scriptUrl)) {
    fail(500, 'photo_week.script_url must be an Apps Script web app URL.');
}

$timeout = $refresh ? (int) ($config['warm_http_timeout'] ?? 45) : (int) ($config['http_timeout'] ?? 15);
// Apps Script answers through a redirect to script.googleusercontent.com,
// which http_get follows.
$raw  = http_get($scriptUrl . (strpos($scriptUrl, '?') === false ? '?' : '&') . http_build_query(['token' => $token]), max(20, $timeout));
$data = $raw !== null ? json_decode($raw, true) : null;

if (!is_array($data) || !empty($data['error']) || empty($data['imageBase64'])) {
    $why = is_array($data) && !empty($data['error']) ? (string) $data['error'] : 'no usable response';
    serve_stale_or_fail($metaFile, $age, (int) $config['stale_ttl'], 'Could not read the Photo of the Week script (' . $why . ').');
}

$bytes = base64_decode((string) $data['imageBase64'], true);
if ($bytes === false || strlen($bytes) < 1000) {
    serve_stale_or_fail($metaFile, $age, (int) $config['stale_ttl'], 'The Photo of the Week script returned an unreadable image.');
}

if (!is_dir($imgDir)) {
    @mkdir($imgDir, 0775, true);
}
$hash = sha1((string) ($data['id'] ?? '') . '|' . (string) ($data['updatedISO'] ?? '') . '|' . strlen($bytes));
$file = $imgDir . '/' . $hash . '.jpg';
if (!is_file($file)) {
    $tmp = $file . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $bytes) === false || !@rename($tmp, $file)) {
        serve_stale_or_fail($metaFile, $age, (int) $config['stale_ttl'], 'Could not save the photo on the server.');
    }
    // Keep the newest few photos and drop the rest.
    $old = glob($imgDir . '/*.jpg') ?: [];
    usort($old, static fn ($a, $b) => filemtime($b) <=> filemtime($a));
    foreach (array_slice($old, 4) as $stale) {
        @unlink($stale);
    }
}

$tighten = (bool) ($config['tighten_dashes'] ?? true);
$payload = [
    'caption'   => plain_text((string) ($data['caption'] ?? ''), $tighten),
    'credit'    => plain_text((string) ($data['credit'] ?? ''), false),
    'addedISO'  => (string) ($data['addedISO'] ?? ''),
    'image'     => 'api/photo-week.php?img=' . $hash,
    'generated' => date('c'),
];

$json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$tmp  = $metaFile . '.' . getmypid() . '.tmp';
if (@file_put_contents($tmp, $json) !== false) {
    @rename($tmp, $metaFile);
}
echo $json;
