<?php
/**
 * Evo3CacheManager - risposte ai pulsanti del widget
 * Incluso dal plugin su OnManagerPageInit, non è raggiungibile direttamente.
 */
if (!defined('MODX_BASE_PATH')) {
    die('What are you doing? Get out of here!');
}

require_once __DIR__ . '/evo3cachemanager.functions.php';

// Solo utenti loggati al manager
if (!$modx->getLoginUserID('mgr')) {
    ecm_output(['error' => 'not authorized'], 403);
}

$fun  = (string)$_POST['ecm3_fun'];
$part = max(1, (int)($_POST['part'] ?? 2));

@set_time_limit(600);

if ($fun === 'get' || $fun === 'init') {
    $list    = ecm_documents($modx);
    $enabled = (bool)$modx->getConfig('enable_cache');
    $online  = (bool)$modx->getConfig('site_status');
    $skipped = [];
    $next    = 0;
    $error   = '';

    if ($fun === 'get' && $enabled && $online) {
        if (!function_exists('curl_init')) {
            $error = 'PHP cURL';
        } else {
            // Le pagine possono essere lente: non blocca le altre schede del manager
            session_write_close();

            // Si procede per ID crescente: una pagina che non va in cache viene saltata, non riprovata
            $after  = (int)($_POST['after'] ?? 0);
            $todo   = array_filter(array_diff($list['docs'], ecm_cached_docs($modx)), fn ($id) => $id > $after);
            $start  = microtime(true);
            $failed = 0;
            $done   = 0;
            $ch     = ecm_curl();
            foreach ($todo as $id) {
                if ($done >= $part || ($done > 0 && microtime(true) - $start > 15)) {
                    $next = $after;
                    break;
                }
                [$reason, $detail] = ecm_cache_page($modx, $ch, $id);
                $after = $id;
                $done++;
                if ($reason !== '') {
                    $skipped[$id] = ['id' => $id, 'title' => '', 'reason' => $reason, 'detail' => $detail];
                }
                $failed = $reason === 'connection' ? $failed + 1 : 0;
                if ($failed >= 3) {
                    $error = $detail; // il sito non risponde a se stesso: inutile insistere
                    $next  = 0;
                    break;
                }
            }
            if ($skipped !== []) {
                $titles = \EvolutionCMS\Models\SiteContent::query()->whereIn('id', array_keys($skipped))->pluck('pagetitle', 'id');
                foreach ($skipped as $id => $row) {
                    $skipped[$id]['title'] = (string)($titles[$id] ?? '');
                }
            }
            clearstatcache();
        }
    }

    $all    = count($list['docs']);
    $cached = count(array_intersect($list['docs'], ecm_cached_docs($modx)));

    ecm_output([
        'count_cached_docs' => $cached,
        'count_all_docs'    => $all,
        'perc'              => $all > 0 ? (int)floor($cached / $all * 100) : 0,
        'from_files'        => $list['from_files'],
        'enabled'           => $enabled,
        'online'            => $online,
        'next'              => $next,
        'skipped'           => array_values($skipped),
        'error'             => $error,
    ]);
}

if ($fun === 'clear') {
    $modx->clearCache('full');
    ecm_output(['result' => true]);
}

ecm_output(['error' => 'unknown action'], 400);
