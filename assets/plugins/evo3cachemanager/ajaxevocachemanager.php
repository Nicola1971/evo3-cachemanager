<?php
/**
 * Evo3CacheManager - endpoint AJAX
 * Evolution CMS 3.x / PHP 8.1+
 */

if (!isset($_POST['fun'])) {
    die('What are you doing? Get out of here!');
}

$fun  = (string)$_POST['fun'];
$part = max(1, (int)($_POST['part'] ?? 2));

// Qualsiasi output indesiderato (warning, deprecation) viene scartato prima del JSON
ob_start();

define('MODX_API_MODE', true);
include_once dirname(__DIR__, 3) . '/index.php';

$modx = function_exists('evo') ? evo() : ($modx ?? null);
if (!$modx) {
    ecm_output(['error' => 'Evolution CMS bootstrap failed'], 500);
}

if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'xmlhttprequest') {
    ecm_output(['error' => 'bad request'], 400);
}

// Solo utenti loggati al manager
if (!$modx->getLoginUserID('mgr')) {
    ecm_output(['error' => 'not authorized'], 403);
}

require_once __DIR__ . '/evo3cachemanager.functions.php';

@set_time_limit(600);

/**
 * Pulisce il buffer e invia la risposta JSON
 */
function ecm_output(array $data, int $status = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($data);
    exit;
}

if ($fun === 'get' || $fun === 'init') {
    $all_docs          = ecm_cacheable_docs();
    $count_all_docs    = count($all_docs);
    $no_cached_docs    = array_values(array_diff($all_docs, ecm_cached_docs($modx)));
    $count_cached_docs = $count_all_docs - count($no_cached_docs);
    $has_curl          = function_exists('curl_init');

    if ($fun === 'get' && $has_curl) {
        $ch = ecm_curl();
        while ($part > 0 && $no_cached_docs !== []) {
            $id = array_pop($no_cached_docs);
            $part--;
            $count_cached_docs++;

            curl_setopt($ch, CURLOPT_URL, $modx->makeUrl($id, '', '', 'full'));
            curl_exec($ch);
        }
    }

    $perc = $count_all_docs > 0 ? (int)floor($count_cached_docs / $count_all_docs * 100) : 100;

    ecm_output([
        'count_cached_docs' => $count_cached_docs,
        'count_all_docs'    => $count_all_docs,
        'perc'              => $perc,
        'do'                => ($count_cached_docs < $count_all_docs) && $has_curl,
    ]);
}

if ($fun === 'clear') {
    $modx->clearCache('full');
    ecm_output(['result' => true]);
}

ecm_output(['error' => 'unknown action'], 400);
