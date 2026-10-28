<?php
/**
 * Evo3CacheManager - endpoint AJAX
 * Evolution CMS 3.x / PHP 8.1+
 */

use EvolutionCMS\Models\SiteContent;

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

/**
 * Restituisce gli ID dei documenti presenti nella cache delle pagine.
 * In Evo 3 i file sono in core/storage/bootstrap/docid_{id}[_{hash}].pageCache.php
 */
function ecm_cached_ids($modx): array
{
    if (method_exists($modx, 'getHashFile')) {
        $pattern = $modx->getHashFile('*');
    } elseif (defined('EVO_STORAGE_PATH')) {
        $pattern = EVO_STORAGE_PATH . 'bootstrap/docid_*.pageCache.php';
    } else {
        $pattern = MODX_BASE_PATH . 'assets/cache/docid_*.pageCache.php';
    }

    $ids = [];
    foreach (glob($pattern) ?: [] as $file) {
        if (preg_match('/^docid_(\d+)/', basename($file), $m)) {
            $ids[] = (int)$m[1];
        }
    }
    return $ids;
}

if ($fun === 'get' || $fun === 'init') {
    $all_docs = SiteContent::query()
        ->where('cacheable', 1)
        ->where('type', 'document')
        ->where('published', 1)
        ->where('template', '<>', 0)
        ->where('deleted', 0)
        ->where('privateweb', 0)
        ->where('privatemgr', 0)
        ->pluck('id')
        ->map(fn ($id) => (int)$id)
        ->all();

    $count_all_docs = count($all_docs);

    $cached = ecm_cached_ids($modx);
    foreach (['error_page', 'unauthorized_page', 'site_unavailable_page'] as $key) {
        $value = (int)$modx->getConfig($key);
        if ($value > 0) {
            $cached[] = $value;
        }
    }

    $no_cached_docs    = array_values(array_diff($all_docs, $cached));
    $count_cached_docs = $count_all_docs - count($no_cached_docs);
    $has_curl          = function_exists('curl_init');

    if ($fun === 'get' && $has_curl) {
        while ($part > 0 && $no_cached_docs !== []) {
            $id = array_pop($no_cached_docs);
            $part--;
            $count_cached_docs++;

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $modx->makeUrl($id, '', '', 'full'),
                CURLOPT_HEADER         => true,
                CURLOPT_NOBODY         => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 10,
            ]);
            curl_exec($ch);
            unset($ch);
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
