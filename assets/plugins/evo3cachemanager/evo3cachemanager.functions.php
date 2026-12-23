<?php
/**
 * Evo3CacheManager - shared functions
 */

use EvolutionCMS\Models\SiteContent;

if (!defined('MODX_BASE_PATH')) {
    die('What are you doing? Get out of here!');
}

/**
 * IDs of the documents that Evolution can cache, in ascending order
 */
function ecm_cacheable_docs(): array
{
    return SiteContent::query()
        ->where('cacheable', 1)
        ->where('type', 'document')
        ->where('published', 1)
        ->where('template', '<>', 0)
        ->where('deleted', 0)
        ->where('privateweb', 0)
        ->where('privatemgr', 0)
        ->orderBy('id')
        ->pluck('id')
        ->map(fn ($id) => (int)$id)
        ->all();
}

/**
 * IDs of the documents already in cache, plus the service pages, which must not be requested.
 * Evo 3 saves them in core/storage/bootstrap/docid_{id}[_{hash}].pageCache.php
 */
function ecm_cached_docs($modx): array
{
    $cached = [];
    foreach (glob($modx->getHashFile('*')) ?: [] as $file) {
        if (preg_match('/^docid_(\d+)/', basename($file), $m)) {
            $cached[] = (int)$m[1];
        }
    }

    foreach (['error_page', 'unauthorized_page', 'site_unavailable_page'] as $key) {
        $value = (int)$modx->getConfig($key);
        if ($value > 0) {
            $cached[] = $value;
        }
    }

    return $cached;
}

/**
 * cURL handle for the requests the site makes to itself.
 * Reusing it keeps one connection and one visitor session for all the pages.
 */
function ecm_curl()
{
    $ch = curl_init();
    curl_setopt_array($ch, array(
        CURLOPT_NOBODY         => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_COOKIEFILE     => '',
        CURLOPT_USERAGENT      => 'Evo3CacheManager',
        // The site calls itself: local sites often have a self-signed certificate
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ));

    return $ch;
}

function ecm_token_file()
{
    return EVO_STORAGE_PATH . 'bootstrap/evo3cachemanager.token.php';
}

/**
 * Token of the current background job, or '' when there is none
 */
function ecm_read_token()
{
    $file = ecm_token_file();
    clearstatcache(true, $file);
    if (!is_file($file) || filemtime($file) < time() - 21600) {
        return '';
    }

    return trim(str_replace('<?php die(); ?>', '', (string)@file_get_contents($file)));
}

/**
 * Close the browser connection, then let the script go on.
 * Without PHP-FPM or LiteSpeed the response is only flushed.
 */
function ecm_release_client()
{
    ignore_user_abort(true);
    if (session_id() !== '') {
        @session_write_close();
    }
    while (ob_get_level() > 0 && @ob_end_flush()) {
    }
    flush();
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
}

/**
 * Called on manager logout. The job starts at the end of the request, once the
 * redirect to the login page has been sent. A new logout replaces a running job.
 */
function ecm_schedule_background_cache($modx)
{
    if (!function_exists('curl_init') || !$modx->getConfig('enable_cache') || !$modx->getConfig('site_status')) {
        return;
    }

    register_shutdown_function(function () use ($modx) {
        ecm_release_client();

        $token = bin2hex(random_bytes(20));
        if (@file_put_contents(ecm_token_file(), '<?php die(); ?>' . $token, LOCK_EX) === false) {
            $error = 'cannot write in core/storage/bootstrap';
        } else {
            $error = ecm_start_worker($modx, $token, 0);
        }

        if ($error !== '') {
            @unlink(ecm_token_file());
            $modx->logEvent(0, 2, 'Cache on logout not started: ' . htmlspecialchars($error), 'Evo3CacheManager');
        }
    });
}

/**
 * Start the worker without waiting for it to finish: it answers at once and goes on by itself.
 *
 * @return string error message, '' if the worker started
 */
function ecm_start_worker($modx, $token, $after)
{
    $ch = curl_init(MODX_SITE_URL . 'assets/plugins/evo3cachemanager/evo3cachemanager.worker.php');
    curl_setopt_array($ch, array(
        CURLOPT_POST              => true,
        CURLOPT_POSTFIELDS        => http_build_query(array('token' => $token, 'after' => (int)$after), '', '&'),
        CURLOPT_RETURNTRANSFER    => true,
        CURLOPT_NOSIGNAL          => true,
        CURLOPT_CONNECTTIMEOUT_MS => 1000,
        CURLOPT_TIMEOUT_MS        => 2000,
        CURLOPT_USERAGENT         => 'Evo3CacheManager',
        CURLOPT_SSL_VERIFYPEER    => false,
        CURLOPT_SSL_VERIFYHOST    => 0,
    ));
    curl_exec($ch);
    $code      = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $connected = curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME) > 0;

    // Request sent but no answer in time: some servers hold the answer back, the worker runs anyway
    if ($code === 202 || ($code === 0 && $connected && curl_errno($ch) === 28)) {
        return '';
    }

    return $code > 0 ? 'the worker answered HTTP ' . $code : curl_error($ch);
}
