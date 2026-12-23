<?php
/**
 * Evo3CacheManager - widget della dashboard
 * Evolution CMS 3.x / PHP 8.1+
 */
if (!defined('MODX_BASE_PATH')) {
    die('What are you doing? Get out of here!');
}

$e = &$modx->event;

// Logout dal manager: la cache si crea in background, dopo aver inviato la risposta.
// OnUserLogout scatta anche al logout degli utenti web dal sito, che va ignorato.
if ($e->name === 'OnUserLogout') {
    if (($cacheOnLogout ?? 'No') === 'Yes' && defined('IN_MANAGER_MODE') && IN_MANAGER_MODE) {
        require_once __DIR__ . '/evo3cachemanager.functions.php';
        ecm_schedule_background_cache($modx);
    }
    return;
}

// La dashboard mostra solo i widget restituiti dai plugin, e a parità di chiave vince l'ultimo.
// Mettendoci per primi possiamo restituire anche quelli di sistema senza annullare
// le modifiche dei plugin che li nascondono o li riordinano.
if ($e->name === 'OnManagerPageInit') {
    $names = $modx->pluginEvent['OnManagerWelcomeHome'] ?? [];
    if (in_array($e->activePlugin, $names, true)) {
        $modx->pluginEvent['OnManagerWelcomeHome'] = array_merge(
            [$e->activePlugin],
            array_values(array_diff($names, [$e->activePlugin]))
        );
    }
    return;
}

if ($e->name !== 'OnManagerWelcomeHome' || !$modx->getLoginUserID('mgr')) {
    return;
}

// --- Visibilità del widget ---
$role          = (string)($_SESSION['mgrRole'] ?? '');
$user          = (string)($_SESSION['mgrShortname'] ?? '');
$wdgVisibility = (string)($wdgVisibility ?? 'All');
$ThisRole      = trim((string)($ThisRole ?? ''));
$ThisUser      = trim((string)($ThisUser ?? ''));

if (($wdgVisibility === 'AdminOnly' && $role !== '1')
    || ($wdgVisibility === 'AdminExcluded' && $role === '1')
    || ($wdgVisibility === 'ThisRoleOnly' && $role !== $ThisRole)
    || ($wdgVisibility === 'ThisUserOnly' && $user !== $ThisUser)
) {
    return;
}

// --- Percorsi ---
$pluginDir  = 'assets/plugins/evo3cachemanager/';
$pluginPath = MODX_BASE_PATH . $pluginDir;
$ajaxUrl    = MODX_BASE_URL . $pluginDir . 'ajaxevocachemanager.php';

// --- Lingua (Evo 3 usa codici brevi: it, en, ru…) ---
$ecm_lang = [];
include $pluginPath . 'lang/en.inc.php';

$langFile = $pluginPath . 'lang/' . basename((string)$modx->getConfig('manager_language')) . '.inc.php';
if (is_file($langFile)) {
    include $langFile;
}

// --- Parametri ---
$position = (int)($position ?? 20);
$width    = (int)($width ?? 12);
$width    = in_array($width, [6, 12], true) ? $width : 12;
$part     = max(1, (int)($part ?? 2));

$h  = fn ($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$js = fn ($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

$jsConfig = $js([
    'url'  => $ajaxUrl,
    'part' => $part,
    'lang' => [
        'create' => $ecm_lang['create'] ?? 'Create',
        'stop'   => $ecm_lang['stop'] ?? 'Stop',
    ],
]);

$body = <<<HTML
<div class="card-body ecm3">
    <style>
        .ecm3 .ecm-progress { display:flex; height:1.45rem; overflow:hidden; font-size:.75rem; background-color:#e9ecef; border-radius:.25rem; }
        .ecm3 .ecm-bar { display:flex; flex-direction:column; justify-content:center; color:#fff; text-align:center; white-space:nowrap; background-color:#007bff; transition:width .6s ease; }
        .ecm3 .ecm-bar.striped { background-image:linear-gradient(45deg,rgba(255,255,255,.15) 25%,transparent 25%,transparent 50%,rgba(255,255,255,.15) 50%,rgba(255,255,255,.15) 75%,transparent 75%,transparent); background-size:1rem 1rem; }
        .ecm3 .ecm-bar.active { animation:ecm3-stripes 1s linear infinite; }
        @keyframes ecm3-stripes { from { background-position:1rem 0; } to { background-position:0 0; } }
        .ecm3 .ecm-actions { display:flex; flex-wrap:wrap; gap:.25rem; }
    </style>
    <div class="sectionBody">
        <div style="margin-bottom:.5rem;">
            {$h($ecm_lang['caching'] ?? 'Caching')}: <span id="ecm_perc">-</span>%
            (<span id="ecm_count_cached_docs">-</span>/<span id="ecm_count_all_docs">-</span>).
            {$h($ecm_lang['refresh_cache'] ?? '')}
        </div>
        <div style="margin-bottom:1rem;">
            <div class="ecm-progress">
                <div id="ecm_progress_bar" class="ecm-bar" role="progressbar" style="width:0%;" aria-valuenow="0" aria-valuemin="0" aria-valuemax="100"></div>
            </div>
        </div>
        <div class="ecm-actions">
            <button id="ecm_play_stop" type="button" class="btn btn-sm btn-success">
                <i class="fa fa-play" aria-hidden="true"></i> <span>{$h($ecm_lang['create'] ?? 'Create')}</span>
            </button>
            <button id="ecm_refresh" type="button" class="btn btn-sm btn-success">
                <i class="fa fa-refresh" aria-hidden="true"></i> <span>{$h($ecm_lang['refresh'] ?? 'Refresh')}</span>
            </button>
            <button id="ecm_clear" type="button" class="btn btn-sm btn-danger">
                <i class="fa fa-trash" aria-hidden="true"></i> {$h($ecm_lang['clear'] ?? 'Clear')}
            </button>
        </div>
    </div>
    <script>
    (function () {
        var cfg = {$jsConfig};
        var running = false, lastCached = null;
        var el = function (id) { return document.getElementById(id); };
        var bar = el('ecm_progress_bar'), btn = el('ecm_play_stop');

        function request(fun, extra) {
            var params = new URLSearchParams(Object.assign({ fun: fun }, extra || {}));
            return fetch(cfg.url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: params
            }).then(function (r) {
                if (!r.ok) { throw new Error('HTTP ' + r.status); }
                return r.json();
            });
        }

        function logError(err) { console.error('Evo3CacheManager:', err); }

        function render(res) {
            if (!res || typeof res.perc === 'undefined') { return; }
            var color = res.perc <= 20 ? '#d9534f' : res.perc < 50 ? '#f0ad4e' : res.perc < 90 ? '#5bc0de' : '#5cb85c';
            el('ecm_perc').textContent = res.perc;
            el('ecm_count_cached_docs').textContent = res.count_cached_docs;
            el('ecm_count_all_docs').textContent = res.count_all_docs;
            bar.style.width = res.perc + '%';
            bar.style.backgroundColor = color;
            bar.setAttribute('aria-valuenow', res.perc);
        }

        function setRunning(on) {
            running = on;
            btn.querySelector('span').textContent = on ? cfg.lang.stop : cfg.lang.create;
            btn.querySelector('i').className = 'fa ' + (on ? 'fa-stop' : 'fa-play');
            bar.classList.toggle('striped', on);
            bar.classList.toggle('active', on);
        }

        function step() {
            if (!running) { return; }
            request('get', { part: cfg.part }).then(function (res) {
                render(res);
                if (res.count_cached_docs < res.count_all_docs && res.count_cached_docs !== lastCached) {
                    lastCached = res.count_cached_docs;
                    step();
                } else {
                    setRunning(false);
                }
            }).catch(function (err) { logError(err); setRunning(false); });
        }

        function init() { return request('init').then(render).catch(logError); }

        btn.addEventListener('click', function () {
            setRunning(!running);
            if (running) { lastCached = null; step(); }
        });
        el('ecm_refresh').addEventListener('click', function () { bar.style.width = '0%'; init(); });
        el('ecm_clear').addEventListener('click', function () {
            bar.style.width = '0%';
            request('clear').then(init).catch(logError);
        });

        init();
    })();
    </script>
</div>
HTML;

// $widgets contiene i widget di sistema: vanno restituiti insieme al nostro, altrimenti spariscono
$widgets = isset($widgets) && is_array($widgets) ? $widgets : [];
$widgets['evo3cachemanager_widget'] = [
    'menuindex' => $position,
    'id'        => 'evo3cachemanager_widget',
    'cols'      => 'col-sm-' . $width,
    'icon'      => 'fa-recycle',
    'title'     => $ecm_lang['title'] ?? 'Cache Manager',
    'body'      => $body,
];
$e->output(serialize($widgets));
