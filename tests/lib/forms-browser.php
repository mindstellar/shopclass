<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * Runs the Forms > Manage forms screen in headless Chrome: the real page and editor templates with
 * stubbed data, the built main.css, the real forms.js and a fake fetch (forms-fake-env.js). A driver
 * defines window.fbDriver(t) and returns a reading; forms_browser_run() hands it back.
 * Needs tests/lib/harness.php and tests/lib/stubs.php loaded first.
 */

require_once __DIR__ . '/admin-ui-stubs.php';

$GLOBALS['prefs'] = array();
$GLOBALS['view']  = array();
foreach (array(
    '__get'                          => array('$k', 'return $GLOBALS["view"][$k] ?? null;'),
    'osc_get_preference'             => array('$k, $s = ""', 'return $GLOBALS["prefs"][$k] ?? "";'),
    'osc_language'                   => array('', 'return "en_US";'),
    'osc_current_admin_locale'       => array('', 'return "en_US";'),
    'osc_csrf_token_url'             => array('', 'return "CSRFName=n&CSRFToken=t";'),
    'osc_enqueue_script'             => array('...$a', ''),
    'osc_register_script'            => array('...$a', ''),
    'osc_asset_url_versioned'        => array('$u', 'return $u;'),
    'osc_current_admin_theme_js_url' => array('$f', 'return "js/" . $f;'),
    'osc_admin_page'                 => array('...$a', ''),
    'osc_current_admin_theme_path'   => array('...$a', ''),
    'osc_get_locales'                => array('', 'return array(array("pk_c_code" => "en_US", "s_name" => "English"), array("pk_c_code" => "fr_FR", "s_name" => "French"));'),
) as $fn => $def) {
    if (!function_exists($fn)) {
        eval('function ' . $fn . '(' . $def[0] . ') { ' . $def[1] . ' }');
    }
}
if (!class_exists('View', false)) {
    class View
    {
        public static function getInstance(): self
        {
            return new self();
        }

        public function _exportVariableToView($k, $v): void
        {
            $GLOBALS['view'][$k] = $v;
        }
    }
}
foreach (array('hAdminUi', 'hFields') as $helper) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/' . $helper . '.php';
}
if (!function_exists('_e')) {
    function _e($key, $domain = 'core')
    {
        echo $key;
    }
}
require_once ABS_PATH . 'oc-includes/classes/admin/ui/Field.php';
require_once ABS_PATH . 'oc-admin/themes/modern/parts/ui.php';

/** Two built-in forms, so nothing on the screen can depend on there being only one. */
function forms_browser_register_builtins(): void
{
    $spec = static fn (string $title): array => array(
        'title'   => $title,
        'applies' => 'every category',
        'note'    => 'Built in.',
        'groups'  => array('main' => 'Main', 'extra' => 'Extra'),
        'fields'  => array(
            array('name' => 'name', 'label' => 'Name', 'group' => 'main', 'modes' => array('required'), 'default' => 'required', 'words' => array('label')),
            array('name' => 'place', 'label' => 'Place', 'group' => 'main', 'modes' => array('required', 'optional'), 'default' => 'optional', 'words' => array('label'), 'levels' => array('country' => 'Country', 'city' => 'City'), 'place' => true),
            array('name' => 'note', 'label' => 'Note', 'group' => 'extra', 'modes' => array('required', 'optional', 'off'), 'default' => 'optional', 'words' => array('label', 'help')),
        ),
    );
    $registry = \mindstellar\form\FormRegistry::getInstance();
    $registry->register('alpha', $spec('Alpha form'));
    $registry->register('beta', $spec('Beta form'));
}

/** What the page and its editors draw from. */
function forms_browser_data(): array
{
    $field = static fn (int $id, string $name, string $type, int $req): array => array(
        'pk_i_id' => $id, 's_name' => $name, 'e_type' => $type, 'b_required' => $req, 'b_searchable' => $id === 1 ? 1 : 0,
        's_slug' => strtolower($name), 's_options' => $type === 'DROPDOWN' ? 'Red,Blue' : '', 's_meta' => '',
        'locale' => array('en_US' => array('s_name' => $name)), 'width' => '', 'class' => '', 'rules' => array(),
    );
    $fields = array($field(1, 'Make', 'TEXT', 1), $field(2, 'Colour', 'DROPDOWN', 0), $field(3, 'Spare', 'TEXT', 0));
    $forms  = array(
        array('pk_i_id' => 10, 's_name' => 'Vehicles', 's_slug' => 'vehicles', 'field_ids' => array(1, 2), 'category_ids' => array(5, 6)),
        array('pk_i_id' => 11, 's_name' => 'Boats', 's_slug' => 'boats', 'field_ids' => array(1), 'category_ids' => array(5)),
        array('pk_i_id' => 12, 's_name' => 'Empty', 's_slug' => 'empty', 'field_ids' => array(), 'category_ids' => array()),
    );

    return array($fields, $forms, array(5 => 'Cars', 6 => 'Vans'));
}

/** What a view file prints with the given view variables. */
function forms_browser_view(string $file, array $vars): string
{
    $GLOBALS['view'] = $vars;
    ob_start();
    include ABS_PATH . 'oc-admin/themes/modern/fields/' . $file;

    return (string) ob_get_clean();
}

/**
 * The page and every editor it may open, as HTML.
 *
 * @return array{page:string,editors:array<string,string>}
 */
function forms_browser_render(bool $allFields = false, bool $empty = false): array
{
    static $done = array();
    $key = (int) $allFields . (int) $empty;
    if (isset($done[$key])) {
        return $done[$key];
    }
    forms_browser_register_builtins();
    [$fields, $forms, $cats] = forms_browser_data();
    $page = forms_browser_view($allFields ? 'all_fields.php' : 'index.php', array('fields' => $empty ? array() : $fields, 'groups' => $empty ? array() : $forms, 'category_names' => $cats, 'category_tree' => array(
        array('pk_i_id' => 5, 'fk_i_parent_id' => null, 's_name' => 'Cars', 'categories' => array()),
        array('pk_i_id' => 6, 'fk_i_parent_id' => null, 's_name' => 'Vans', 'categories' => array()),
    ), 'loose_field_categories' => array()));

    $editors = array();
    $store   = new \mindstellar\form\FormSettings();
    $registry = \mindstellar\form\FormRegistry::getInstance();
    foreach (array('alpha', 'beta') as $form) {
        foreach (array('name', 'place', 'note') as $name) {
            $editors['form_builtin_field|' . $form . '|' . $name . '|'] = forms_browser_view('builtin_field.php', array(
                'builtin_id'    => $form,
                'builtin_field' => $registry->field($form, $name),
                'builtin_saved' => $store->saved($form, $name),
                'builtin_rules' => $store->rules($form, $name),
            ));
        }
    }
    foreach ($fields as $f) {
        $editors['field_categories_iframe|||' . $f['pk_i_id']] = forms_browser_view('iframe.php', array(
            'field' => $f, 'allFields' => $fields, 'form' => $allFields ? null : $forms[0], 'form_count' => $f['pk_i_id'] === 1 ? 2 : 1,
        ));
    }
    foreach ($forms as $form) {
        $editors['group_categories_iframe|||' . $form['pk_i_id']] = forms_browser_view('group_iframe.php', array(
            'group' => $form, 'selected' => $form['category_ids'], 'categories' => array(
                array('pk_i_id' => 5, 'fk_i_parent_id' => null, 's_name' => 'Cars', 'categories' => array()),
                array('pk_i_id' => 6, 'fk_i_parent_id' => null, 's_name' => 'Vans', 'categories' => array()),
            ),
        ));
    }

    return $done[$key] = array('page' => $page, 'editors' => $editors);
}

/**
 * The whole test page: the rendered screen, the built CSS, the real scripts, the fake fetch and the driver.
 *
 * @param array<string,mixed> $opts dark, list (also load forms-list.js), fields (the All fields page and forms-fields.js), empty (no fields and no forms), driver (path to a script that sets window.fbDriver)
 */
function forms_browser_page(array $opts = array()): string
{
    $rendered = forms_browser_render(!empty($opts['fields']), !empty($opts['empty']));
    $theme    = ABS_PATH . 'oc-admin/themes/modern/';
    $assets   = ABS_PATH . 'oc-includes/assets/';
    $json     = static fn ($v): string => (string) json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);
    $driver   = isset($opts['driver']) ? (string) file_get_contents((string) $opts['driver']) : '';

    return '<!doctype html><html lang="en" data-bs-theme="' . (empty($opts['dark']) ? 'light' : 'dark') . '"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<link rel="stylesheet" href="file://' . $theme . 'css/main.css">'
        . '<link rel="stylesheet" href="file://' . $assets . 'bootstrap-icons/bootstrap-icons.min.css"></head><body>'
        . '<div id="content-render"><div id="content-page" class="row"><div class="col"><div class="row-wrapper">' . $rendered['page'] . '</div></div></div></div>'
        . '<pre id="osc-out" hidden></pre>'
        . '<script>window.__editors = ' . $json($rendered['editors']) . ';</script>'
        . '<script>' . file_get_contents(__DIR__ . '/forms-fake-env.js') . '</script>'
        . '<script>window.osc = window.osc || {}; osc.locales = {_default: "en_US", current: "en_US", codes: ["en_US"]}; osc.langs = {};</script>'
        . '<script src="file://' . $theme . 'js/osc.js"></script>'
        . '<script src="file://' . $theme . 'js/ui-osc.js"></script>'
        . '<script>window.setJsMessage = function (tone, text) { window.__msgs.push([tone, text]); };</script>'
        . '<script src="file://' . $theme . 'js/forms.js"></script>'
        . (empty($opts['list']) && empty($opts['fields']) ? '' : '<script src="file://' . $theme . 'js/forms-add.js"></script>')
        . (empty($opts['list']) ? '' : '<script src="file://' . $theme . 'js/forms-list.js"></script>')
        . (empty($opts['fields']) ? '' : '<script src="file://' . $theme . 'js/forms-fields.js"></script>')
        . '<script>' . $driver . '</script>'
        . '<script>' . forms_browser_runner_js() . '</script></body></html>';
}

/** Runs window.fbDriver after load and writes its reading, with the script errors and messages, into pre#osc-out. */
function forms_browser_runner_js(): string
{
    return <<<'JS'
(function () {
    var t = {};
    t.$ = function (s, r) { return (r || document).querySelector(s); };
    t.$$ = function (s, r) { return Array.from((r || document).querySelectorAll(s)); };
    t.wait = function (ms) { return new Promise(function (r) { setTimeout(r, ms); }); };
    t.settle = function () { return t.wait(120); };
    t.row = function (text) {
        return t.$$('.fb-row').find(function (r) { return r.querySelector('.fb-name b').textContent === text; });
    };
    window.addEventListener('load', async function () {
        var r = {};
        try {
            if (typeof window.fbDriver === 'function') {
                r = (await window.fbDriver(t)) || {};
            }
        } catch (e) {
            r = {error: String(e && e.message ? e.message : e)};
        }
        r.errors = window.__errors;
        r.msgs = window.__msgs;
        document.getElementById('osc-out').textContent = btoa(unescape(encodeURIComponent(JSON.stringify(r))));
        document.documentElement.setAttribute('data-done', '1');
    });
}());
JS;
}

/**
 * Loads the page in headless Chrome at a real viewport and returns the driver's reading, plus errors
 * and msgs. The driver also gets window.oscPress(key) for real key presses. Returns null (skipped)
 * when node or puppeteer-core is not on this machine.
 *
 * @param array<string,mixed> $opts width, dark, touch
 *
 * @return array<string,mixed>|null
 */
function forms_browser_run(string $driverJs, array $opts = array()): ?array
{
    $chrome = test_browser();
    $pc     = test_puppeteer();
    if ($chrome === '' || $pc === '') {
        if ((string) getenv('CI') !== '') {
            check('a browser and puppeteer-core are available', false, 'run npm ci');
        }
        echo "  (skipped: no Chrome, node or puppeteer-core)\n";

        return null;
    }
    // The page loads the built main.css, so a build older than the SCSS would measure the wrong styles.
    static $cssChecked = false;
    if (!$cssChecked) {
        $cssChecked = true;
        $css        = ABS_PATH . 'oc-admin/themes/modern/css/main.css';
        $newest     = max(array_map('filemtime', glob(ABS_PATH . 'oc-admin/themes/modern/scss/*.scss') ?: array()) ?: array(0));
        check('main.css is newer than the admin SCSS (run npm run css)', is_file($css) && filemtime($css) >= $newest);
    }
    $dir = sys_get_temp_dir() . '/osc-forms-' . getmypid() . '-' . substr(md5($driverJs . microtime()), 0, 6);
    @mkdir($dir, 0700, true);
    file_put_contents($dir . '/page.html', forms_browser_page($opts + array('driver' => $driverJs)));
    file_put_contents($dir . '/run.mjs', <<<'MJS'
const [pc, chrome, page, width, touch] = process.argv.slice(2);
const {default: puppeteer} = await import(pc + '/lib/puppeteer/puppeteer-core.js');
const browser = await puppeteer.launch({executablePath: chrome, headless: true,
    args: ['--no-sandbox', '--disable-gpu', '--allow-file-access-from-files', '--window-size=' + width + ',900']});
try {
    const tab = await browser.newPage();
    await tab.setViewport({width: +width, height: 900, hasTouch: touch === '1', isMobile: touch === '1'});
    await tab.exposeFunction('oscPress', (key) => tab.keyboard.press(key));
    await tab.goto('file://' + page);
    await tab.waitForSelector('html[data-done="1"]', {timeout: 60000});
    process.stdout.write(await tab.$eval('#osc-out', (el) => el.textContent));
} finally {
    await browser.close();
}
MJS);
    $out = (string) shell_exec('node ' . escapeshellarg($dir . '/run.mjs') . ' '
        . escapeshellarg($pc) . ' ' . escapeshellarg($chrome) . ' ' . escapeshellarg($dir . '/page.html')
        . ' ' . (int) ($opts['width'] ?? 1440) . ' ' . (empty($opts['touch']) ? '0' : '1') . ' 2>&1');
    shell_exec('rm -rf ' . escapeshellarg($dir));
    $r = json_decode((string) base64_decode(trim($out), true), true);
    check('the browser run produced a reading', is_array($r) && !isset($r['error']), is_array($r) ? (string) ($r['error'] ?? '') : substr($out, 0, 400));

    return is_array($r) ? $r : array();
}
