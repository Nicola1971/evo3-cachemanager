<?php
/**
 * Evo3CacheManager - background worker
 *
 * Caches the missing pages one at a time. It works for about 20 seconds, then
 * hands over to a new request, so it does not hit the server time limits.
 * Included by the plugin on OnPageNotFound, it only accepts the random token saved in core/storage/bootstrap on manager logout.
 */
if (!defined('MODX_BASE_PATH')) {
    die('What are you doing? Get out of here!');
}

require_once __DIR__ . '/evo3cachemanager.functions.php';

while (ob_get_level() > 0 && @ob_end_clean()) {
}

$token = $_POST['ecm3_token'];
$after = (int)($_POST['ecm3_after'] ?? 0);
$saved = ecm_read_token();
if ($saved === '' || !hash_equals($saved, $token)) {
    http_response_code(403);
    exit;
}

ecm_write_token($token, true);
http_response_code(202);
header('Content-Type: text/plain');
header('Content-Encoding: none');
header('Content-Length: 2');
header('Connection: close');
echo 'ok';
ecm_release_client();

ecm_run_job($modx, $token, $after, true);
exit;
