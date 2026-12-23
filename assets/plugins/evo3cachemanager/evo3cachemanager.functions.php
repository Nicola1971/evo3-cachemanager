<?php
/**
 * Evo3CacheManager - shared functions
 */

use EvolutionCMS\Models\SiteContent;
use EvolutionCMS\Models\SiteTemplate;

if (!defined('MODX_BASE_PATH')) {
    die('What are you doing? Get out of here!');
}

/**
 * Discard any other output (warnings, deprecations) and send the JSON answer
 */
function ecm_output(array $data, int $status = 200): never
{
    while (ob_get_level() > 0 && @ob_end_clean()) {
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode($data);
    exit;
}

/**
 * Documents to cache and documents that Evolution never saves in the page cache.
 *
 * - Pages rendered from a template file (Blade, controllers) are never saved: Evolution
 *   turns off their "cacheable" flag while it builds them.
 * - Service pages (error, unauthorized, site unavailable) are left out, unless one of them is the home page.
 *
 * @return array{docs: int[], from_files: int} docs in ascending order
 */
function ecm_documents($modx): array
{
    $service = array_map(
        fn ($key) => (int)$modx->getConfig($key),
        ['error_page', 'unauthorized_page', 'site_unavailable_page']
    );
    $service = array_diff($service, [0, (int)$modx->getConfig('site_start')]);

    $templates = SiteContent::query()
        ->where('cacheable', 1)
        ->where('type', 'document')
        ->where('published', 1)
        ->where('template', '<>', 0)
        ->where('deleted', 0)
        ->where('privateweb', 0)
        ->where('privatemgr', 0)
        ->whereNotIn('id', $service)
        ->orderBy('id')
        ->pluck('template', 'id')
        ->all();

    // Views made for one document: doc-12.blade.php, tpl-3_doc-12.blade.php
    $views = [];
    foreach ($modx['view']->getFinder()->getPaths() as $path) {
        foreach (['doc-*', 'tpl-*_doc-*'] as $pattern) {
            foreach (glob(rtrim($path, '/\\') . '/' . $pattern) ?: [] as $file) {
                $views[strtok(basename($file), '.')] = true;
            }
        }
    }

    $docs      = [];
    $fromFiles = 0;
    $types     = [];
    foreach ($templates as $id => $template) {
        $type = $types[$template] ??= ecm_template_type($modx, (int)$template);
        if ($type === 'file'
            || ($type === 'auto' && (isset($views["doc-$id"]) || isset($views["tpl-{$template}_doc-$id"])))
        ) {
            $fromFiles++;
        } else {
            $docs[] = (int)$id;
        }
    }

    return ['docs' => $docs, 'from_files' => $fromFiles];
}

/**
 * 'db' = code always taken from the database, 'file' = rendered from a file,
 * 'auto' = from the database, unless there is a view for the single document
 */
function ecm_template_type($modx, int $template): string
{
    $row = SiteTemplate::query()->whereKey($template)->toBase()->first();
    if (!$row) {
        return 'auto';
    }

    $is35 = property_exists($row, 'templatesource');
    if ($is35 && $row->templatesource === 'db') {
        return 'db';
    }
    // On 3.1 a controller is enough
    if (!$is35 && !empty($row->templatecontroller)) {
        return 'file';
    }

    $alias = trim((string)($row->templatealias ?? ''));
    if ($alias === '' && $is35) {
        $alias = '_blank';
    }
    foreach (["tpl-$template", $alias] as $view) {
        try {
            if ($view !== '' && $modx['view']->exists($view)) {
                return 'file';
            }
        } catch (\Throwable $e) {
            // not a valid view name
        }
    }

    return 'auto';
}

/**
 * IDs of the documents already in cache.
 * Evo 3 saves them in core/storage/bootstrap/docid_{id}[_{hash}].pageCache.php
 */
function ecm_cached_docs($modx): array
{
    $cached = [];
    foreach (glob($modx->getHashFile('*')) ?: [] as $file) {
        if (preg_match('/^docid_(\d+)/', basename($file), $m)) {
            $cached[(int)$m[1]] = (int)$m[1];
        }
    }

    return $cached;
}

function ecm_is_cached($modx, int $id): bool
{
    return is_file($modx->getHashFile($id)) || (glob($modx->getHashFile($id . '_*')) ?: []) !== [];
}

/**
 * Request a page, so that Evolution saves it in cache.
 *
 * @return array{0: string, 1: string} why it was not saved: '' (saved), 'connection', 'http', 'redirect' or 'not_saved', and a detail
 */
function ecm_cache_page($modx, $ch, int $id): array
{
    $url = $modx->makeUrl($id, '', '', 'full');
    curl_setopt($ch, CURLOPT_URL, $url);
    $done = curl_exec($ch) !== false;

    // Evolution writes the file after the answer has been sent: allow it a moment
    $code  = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $tries = $done && $code < 400 ? 10 : 1;
    while (true) {
        clearstatcache();
        if (ecm_is_cached($modx, $id)) {
            return ['', ''];
        }
        if (--$tries < 1) {
            break;
        }
        usleep(50000);
    }

    if (!$done) {
        return ['connection', curl_error($ch)];
    }
    if ($code >= 400) {
        return ['http', 'HTTP ' . $code];
    }
    if (curl_getinfo($ch, CURLINFO_REDIRECT_COUNT) > 0) {
        return ['redirect', (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL)];
    }

    return ['not_saved', ''];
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
        CURLOPT_TIMEOUT        => 30,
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
 * Token of the current background job, or '' when there is none.
 * The file holds the token and, once the worker has taken the job, the word "running".
 */
function ecm_read_token(bool $running = false): string
{
    $file = ecm_token_file();
    clearstatcache(true, $file);
    if (!is_file($file) || filemtime($file) < time() - 21600) {
        return '';
    }
    $parts = explode(' ', trim(str_replace('<?php die(); ?>', '', (string)@file_get_contents($file))));

    return $running && ($parts[1] ?? '') !== 'running' ? '' : $parts[0];
}

function ecm_write_token(string $token, bool $running = false): bool
{
    return @file_put_contents(ecm_token_file(), '<?php die(); ?>' . $token . ($running ? ' running' : ''), LOCK_EX) !== false;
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
    // A redirect needs no body: with an explicit length the browser does not wait for the end of the script
    if (!headers_sent() && preg_grep('/^Location:/i', headers_list())) {
        while (ob_get_level() > 0 && @ob_end_clean()) {
        }
        header('Content-Encoding: none');
        header('Content-Length: 0');
        header('Connection: close');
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
 * Whatever happens, the System Events log says how it went.
 */
function ecm_schedule_background_cache($modx)
{
    $why = '';
    if (!function_exists('curl_init')) {
        $why = 'the PHP cURL extension is missing';
    } elseif (!$modx->getConfig('enable_cache')) {
        $why = 'the page cache is disabled in the system configuration';
    } elseif (!$modx->getConfig('site_status')) {
        $why = 'the site is offline';
    }
    if ($why !== '') {
        ecm_log($modx, 2, ['Cache on logout not created: ' . $why]);
        return;
    }

    register_shutdown_function(function () use ($modx) {
        ecm_release_client();

        $token = bin2hex(random_bytes(20));
        if (!ecm_write_token($token)) {
            ecm_log($modx, 2, ['Cache on logout not created: cannot write in core/storage/bootstrap']);
            return;
        }

        $error = ecm_start_worker($modx, $token, 0);
        if ($error === '') {
            return;
        }
        // No confirmation: the worker may have started anyway
        for ($i = 0; $i < 10; $i++) {
            if (ecm_read_token(true) === $token || ecm_read_token() !== $token) {
                return;
            }
            usleep(200000);
        }

        // It did not: do the job here, with a new token so that a late worker is refused
        $token = bin2hex(random_bytes(20));
        ecm_write_token($token, true);
        ecm_run_job($modx, $token, 0, false, 'The background request did not start (' . $error . '), pages requested by the logout itself.');
    });
}

/**
 * Cache the missing pages one at a time and write the result in the log.
 *
 * @param bool $chain hand over to a new request every 20 seconds, so as not to hit the server time limits
 */
function ecm_run_job($modx, string $token, int $after, bool $chain, string $note = ''): void
{
    $todo    = array_diff(ecm_documents($modx)['docs'], ecm_cached_docs($modx));
    $start   = microtime(true);
    $failed  = 0;
    $skipped = [];
    $error   = '';
    $ch      = ecm_curl();

    foreach ($todo as $id) {
        if ($id <= $after) {
            continue;
        }
        // A newer logout has started its own job
        if (ecm_read_token() !== $token) {
            return;
        }
        if ($chain && microtime(true) - $start > 20) {
            ecm_write_token($token);
            if (ecm_start_worker($modx, $token, $after) === '') {
                if ($skipped !== []) {
                    ecm_log($modx, 1, ecm_skipped_lines($skipped));
                }
                return;
            }
            // The next request did not start: go on here
            $token = bin2hex(random_bytes(20));
            ecm_write_token($token, true);
            $chain = false;
        }

        @set_time_limit(60);
        [$reason, $detail] = ecm_cache_page($modx, $ch, $id);
        $after = $id;
        if ($reason !== '') {
            $skipped[$id] = match ($reason) {
                'redirect'  => 'redirects to ' . $detail,
                'not_saved' => 'Evolution did not save it',
                default     => $detail,
            };
        }
        $failed = $reason === 'connection' ? $failed + 1 : 0;
        if ($failed >= 3) {
            $error = $detail; // the site is not answering: don't insist
            break;
        }
    }

    if (ecm_read_token() === $token) {
        @unlink(ecm_token_file());
    }

    $list   = ecm_documents($modx);
    $cached = count(array_intersect($list['docs'], ecm_cached_docs($modx)));
    $lines  = [($error === '' ? 'Cache on logout completed: ' : "Cache on logout stopped, the site cannot open its own pages ($error): ")
        . $cached . ' of ' . count($list['docs']) . ' pages in cache'];
    if ($note !== '') {
        $lines[] = $note;
    }
    if ($list['from_files'] > 0) {
        $lines[] = 'Pages not counted, their template is a file and Evolution does not cache them: ' . $list['from_files'];
    }
    ecm_log($modx, $error === '' ? 1 : 2, array_merge($lines, ecm_skipped_lines($skipped)));
}

/**
 * Start the worker without waiting for it to finish: it answers at once and goes on by itself.
 *
 * @return string error message, '' if the worker started
 */
function ecm_start_worker($modx, $token, $after)
{
    $ch = curl_init(MODX_SITE_URL . 'index.php?q=evo3cachemanager-worker&id=2147483647');
    curl_setopt_array($ch, array(
        CURLOPT_POST              => true,
        CURLOPT_POSTFIELDS        => http_build_query(array('ecm3_token' => $token, 'ecm3_after' => (int)$after), '', '&'),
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
    if ($code === 202) {
        return '';
    }

    return $code > 0 ? 'HTTP ' . $code : curl_error($ch);
}

/**
 * Why each page was not cached, at most 50 lines
 */
function ecm_skipped_lines(array $skipped): array
{
    $lines = [];
    foreach (array_slice($skipped, 0, 50, true) as $id => $why) {
        $lines[] = "Page $id not cached: $why";
    }
    if (count($skipped) > 50) {
        $lines[] = '+ ' . (count($skipped) - 50);
    }

    return $lines;
}

/**
 * Write in the System Events log
 *
 * @param int $type 1 = information, 2 = warning
 */
function ecm_log($modx, int $type, array $lines): void
{
    $modx->logEvent(0, $type, implode('<br>', array_map('htmlspecialchars', $lines)), 'Evo3CacheManager');
}
