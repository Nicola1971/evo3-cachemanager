<?php
/**
 * Evo3CacheManager - background worker
 *
 * Caches the missing pages one at a time. It works for about 20 seconds, then
 * hands over to a new request, so it does not hit the server time limits.
 * It only accepts the random token saved in core/storage/bootstrap on manager logout.
 */
if (!isset($_POST['token']) || !is_string($_POST['token'])) {
    die('What are you doing? Get out of here!');
}

ob_start();
define('MODX_API_MODE', true);
include_once __DIR__ . '/../../../index.php';

$modx = evo();
require_once __DIR__ . '/evo3cachemanager.functions.php';

while (ob_get_level() > 0) {
    ob_end_clean();
}

$token = $_POST['token'];
$after = isset($_POST['after']) ? (int)$_POST['after'] : 0;
$saved = ecm_read_token();
if ($saved === '' || !hash_equals($saved, $token)) {
    http_response_code(403);
    exit;
}

http_response_code(202);
header('Content-Type: text/plain');
header('Content-Encoding: none');
header('Content-Length: 2');
header('Connection: close');
echo 'ok';
ecm_release_client();

$todo   = array_diff(ecm_cacheable_docs(), ecm_cached_docs($modx));
$start  = microtime(true);
$failed = 0;
$ch     = ecm_curl();
curl_setopt($ch, CURLOPT_TIMEOUT, 30);

foreach ($todo as $id) {
    if ($id <= $after) {
        continue;
    }
    // A newer logout has started its own job
    if (ecm_read_token() !== $token) {
        exit;
    }
    if (microtime(true) - $start > 20) {
        if (ecm_start_worker($modx, $token, $after) !== '') {
            break;
        }
        exit;
    }

    @set_time_limit(60);
    curl_setopt($ch, CURLOPT_URL, $modx->makeUrl($id, '', '', 'full'));
    $after  = $id;
    $failed = curl_exec($ch) === false ? $failed + 1 : 0;
    if ($failed >= 3) {
        break; // the site is not answering: don't insist
    }
}

if (ecm_read_token() === $token) {
    @unlink(ecm_token_file());
}
