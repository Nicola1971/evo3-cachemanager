<?php
/**
 * Evo3CacheManager - cache al logout e widget della dashboard
 * Evolution CMS 3.1 CE e 3.5 / PHP 8.1+
 *
 * Evolution 3.5 blocca le richieste dirette ai file .php in assets/ (regola in .htaccess):
 * le chiamate del widget e il lavoro in background passano quindi dagli eventi del CMS.
 */
if (!defined('MODX_BASE_PATH')) {
    die('What are you doing? Get out of here!');
}

$e = &$modx->event;

// Logout dal manager (azione 8): la cache si crea in background, dopo aver inviato la risposta.
// Non si usano gli eventi di logout: cambiano nome tra 3.1 (OnUserLogout) e 3.5 (OnManagerLogout),
// e su un sito passato dalla 3.1 CE alla 3.5 quello giusto manca nella tabella degli eventi.
if ($e->name === 'OnManagerPageInit' && (int)($action ?? 0) === 8) {
    if (($cacheOnLogout ?? 'No') === 'Yes' && $modx->getLoginUserID('mgr')) {
        require_once __DIR__ . '/evo3cachemanager.functions.php';
        ecm_schedule_background_cache($modx);
    }
    return;
}

// Lavoro in background avviato al logout: arriva come pagina inesistente del sito
if ($e->name === 'OnPageNotFound') {
    if (isset($_POST['ecm3_token']) && is_string($_POST['ecm3_token'])) {
        require __DIR__ . '/evo3cachemanager.worker.php';
    }
    return;
}

// Pulsanti del widget (il token CSRF è già stato verificato dal manager)
if ($e->name === 'OnManagerPageInit' && isset($_POST['ecm3_fun'])) {
    require __DIR__ . '/evo3cachemanager.ajax.php';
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

if ($wdgVisibility === 'Hidden'
    || ($wdgVisibility === 'AdminOnly' && $role !== '1')
    || ($wdgVisibility === 'AdminExcluded' && $role === '1')
    || ($wdgVisibility === 'ThisRoleOnly' && $role !== $ThisRole)
    || ($wdgVisibility === 'ThisUserOnly' && $user !== $ThisUser)
) {
    return;
}

// --- Percorsi ---
$pluginDir  = 'assets/plugins/evo3cachemanager/';
$pluginPath = MODX_BASE_PATH . $pluginDir;
$ajaxUrl    = MODX_MANAGER_URL . 'index.php?a=2';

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
    'token' => csrf_token(),
    'lang' => [
        'create' => $ecm_lang['create'] ?? 'Create',
        'stop'   => $ecm_lang['stop'] ?? 'Stop',
        'from_files' => $ecm_lang['from_files'],
        'disabled'   => $ecm_lang['disabled'],
        'offline'    => $ecm_lang['offline'],
        'error'      => $ecm_lang['error'],
        'skipped'    => $ecm_lang['skipped'],
        'redirect'   => $ecm_lang['redirect'],
        'not_saved'  => $ecm_lang['not_saved'],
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
        .ecm3 .ecm-notes { max-height:12rem; overflow:auto; }
        .ecm3 .ecm-notes div { margin-top:.5rem; }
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
        <div id="ecm_notes" class="ecm-notes"></div>
    </div>
    <script>
    (function () {
        var cfg = {$jsConfig};
        var running = false, after = 0, skipped = [], error = '';
        var el = function (id) { return document.getElementById(id); };
        var bar = el('ecm_progress_bar'), btn = el('ecm_play_stop');

        function request(fun, extra) {
            var params = new URLSearchParams(Object.assign({ ecm3_fun: fun, _token: cfg.token }, extra || {}));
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
            notes(res);
        }

        function notes(res) {
            var box = el('ecm_notes');
            var add = function (text) { var d = document.createElement('div'); d.textContent = text; box.appendChild(d); };
            box.textContent = '';
            if (!res.enabled) { add(cfg.lang.disabled); }
            if (!res.online) { add(cfg.lang.offline); }
            if (error) { add(cfg.lang.error + ' ' + error); }
            if (res.from_files > 0) { add(cfg.lang.from_files + ' ' + res.from_files); }
            if (skipped.length) {
                add(cfg.lang.skipped + ' ' + skipped.length);
                skipped.forEach(function (p) {
                    var why = p.reason === 'redirect' ? cfg.lang.redirect + ' ' + p.detail
                        : p.reason === 'not_saved' ? cfg.lang.not_saved : p.detail;
                    add(p.title + ' (' + p.id + '): ' + why);
                });
            }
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
            request('get', { part: cfg.part, after: after }).then(function (res) {
                skipped = skipped.concat(res.skipped);
                error = res.error;
                render(res);
                after = res.next;
                if (after > 0) { step(); } else { setRunning(false); }
            }).catch(function (err) { logError(err); setRunning(false); });
        }

        function init() { return request('init').then(render).catch(logError); }

        btn.addEventListener('click', function () {
            setRunning(!running);
            if (running) { after = 0; skipped = []; error = ''; step(); }
        });
        el('ecm_refresh').addEventListener('click', function () { bar.style.width = '0%'; skipped = []; error = ''; init(); });
        el('ecm_clear').addEventListener('click', function () {
            bar.style.width = '0%';
            skipped = []; error = '';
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
