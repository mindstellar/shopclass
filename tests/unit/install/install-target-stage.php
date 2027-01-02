<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Pins the target step stage and the installer script: the form is the stage, the runner
 * (tests/js/install-runner-js) sends one request per unit, and in Chrome the real pages and
 * install.js flag fields, go busy, make passwords, switch the theme and reload for a language.
 *
 * DB-free.  Usage: php tests/unit/install/install-target-stage.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';
require_once __DIR__ . '/../../lib/install-page.php';

// The places step lists the countries fetched a moment ago, so no page here downloads anything.
file_put_contents(osc_uploads_path() . 'location-catalog.json', (string) json_encode(array('version' => '1', 'license' => '', 'countries' => array())));
osc_set_preference('location_catalog_source', md5(osc_get_locations_json_url()));
osc_update_check_save('location', array('checked' => time()));

$target = test_install_page(4);
$x      = test_install_xpath($target);

harness_section('markup');
$form = $x->query('//form[@id="ins-target-form"]')->item(0);
check('the form is the stage', $form !== null && in_array('ins-stage', explode(' ', $form->getAttribute('class')), true));
pin('h1 sits in the stage body', 1, $x->query('//form[@id="ins-target-form"]/div[@class="ins-stage-body"]/h1')->length);
pin('noscript sits in the stage body', 1, $x->query('//form[@id="ins-target-form"]/div[@class="ins-stage-body"]/noscript')->length);
$last = $x->query('//form[@id="ins-target-form"]/*[last()]')->item(0);
pin('the actions bar is the last child of the form', 'ins-actions', $last?->getAttribute('class'));

harness_section('install runner');
$js = (string) file_get_contents(LIB_PATH . 'osclass/installer/install.js');
check('no overlay left in the script', !str_contains($js, 'ins-setup-overlay') && !str_contains($js, 'showOverlay') && !str_contains($js, 'form.inert'));
check('no interval moves the bar', !str_contains($js, 'setInterval'));
check('the old shop queue is gone', !str_contains($js, 'data-shop-queue') && !str_contains($js, 'buildSteps'));
check('the runner never reads prefers-reduced-motion', !str_contains($js, 'prefers-reduced-motion'));
check('install.js never touches localStorage', !str_contains($js, 'localStorage'));
check('passwords are never made with Math.random', !str_contains($js, 'Math.random'));
check('one field error helper', !str_contains($js, 'function setInvalid'));
test_script('install-runner-js', 'the runner passes its stub-DOM tests: skips, lost units, account stop, fatal stop, timers, rail and field errors');

harness_section('the pages in Chrome');
$pages = array(
    'start'    => test_install_page(1, array('jsonLocales' => array('en_US' => 'English', 'de_DE' => 'Deutsch'))),
    'database' => test_install_page(2),
    'target'   => $target,
);
// The database form is drawn once per request, so the refused connection is the form alone.
$pages['retry'] = '<!doctype html><html><head><script src="installer/install.js"></script></head><body>' . html_of(static function (): void {
    $error     = install_db_error_message(1045);
    $form_data = array('dbhost' => 'db.example', 'dbname' => 'shop', 'username' => 'bob');
    include LIB_PATH . 'osclass/installer/gui/install-database.php';
}) . '</body></html>';

/** What each page's driver reads, keyed like $pages, or null without Chrome. */
$read = static function (array $pages): ?array {
    $chrome = test_browser();
    $pc     = test_puppeteer();
    if ($chrome === '' || $pc === '') {
        if ((string) getenv('CI') !== '') {
            check('a browser and puppeteer-core are available', false, 'run npm ci');
        }
        echo "  (skipped: no Chrome, node or puppeteer-core)\n";

        return null;
    }
    $dir   = test_temp_dir('install-browser');
    $code  = dirname(__DIR__, 3) . '/oc-includes/osclass/installer/';
    $stub  = '<script>window.__fetched = []; window.__answer = {};'
        . ' window.fetch = function (url, opts) { window.__fetched.push(String(opts && opts.body)); return Promise.resolve({ status: 200, json: function () { return Promise.resolve(window.__answer); } }); };</script>';
    $files = array();
    foreach ($pages as $name => $html) {
        $html = (string) preg_replace('~href="[^"]*installer/install\.css"~', 'href="file://' . $code . 'install.css"', $html);
        $html = (string) preg_replace('~src="[^"]*installer/install\.js"~', 'src="file://' . $code . 'install.js"', $html);
        file_put_contents($dir . $name . '.html', str_replace('<head>', '<head>' . $stub, $html));
        $files[$name] = $dir . $name . '.html';
    }
    file_put_contents($dir . 'run.mjs', <<<'MJS'
const [pc, chrome, list] = process.argv.slice(2);
const {default: puppeteer} = await import(pc + '/lib/puppeteer/puppeteer-core.js');
const browser = await puppeteer.launch({executablePath: chrome, headless: true, args: ['--no-sandbox', '--disable-gpu', '--allow-file-access-from-files']});
const drivers = {
  start: async () => {
    const root = document.documentElement;
    const btn = document.getElementById('ins-theme-toggle');
    const before = root.getAttribute('data-bs-theme');
    btn.click();
    const body = document.querySelector('.ins-stage-body');
    const fade = [body.classList.contains('is-scrollable')];
    const filler = document.createElement('div');
    filler.style.height = '4000px';
    body.appendChild(filler);
    window.dispatchEvent(new Event('resize'));
    fade.push(body.classList.contains('is-scrollable'));
    filler.remove();
    window.dispatchEvent(new Event('resize'));
    fade.push(body.classList.contains('is-scrollable'));
    return {flipped: before !== root.getAttribute('data-bs-theme'), pressed: btn.getAttribute('aria-pressed') === String(root.getAttribute('data-bs-theme') === 'dark'),
      stored: localStorage.getItem('ins-theme') === root.getAttribute('data-bs-theme'), fade};
  },
  database: async () => {
    window.__answer = {level: 'error', message: 'Unknown host', field: 'dbhost'};
    document.getElementById('ins-test-btn').click();
    for (let i = 0; i < 5; i++) await new Promise((r) => setTimeout(r, 0));
    const host = document.getElementById('dbhost');
    const line = document.getElementById('dbhost-error');
    const panel = document.getElementById('ins-db-error');
    const flagged = {invalid: host.getAttribute('aria-invalid'), describedby: (host.getAttribute('aria-describedby') || '').split(' ').includes('dbhost-error'),
      line: !line.hidden && line.textContent.trim(), panel: !panel.hidden && panel.querySelector('.ins-panel-text').textContent, focus: document.activeElement.id,
      asked: window.__fetched.length === 1 && window.__fetched[0].includes('action=test_db')};
    host.dispatchEvent(new Event('input'));
    flagged.cleared = host.getAttribute('aria-invalid') === null;
    const form = document.getElementById('ins-database-form');
    const connect = document.getElementById('ins-connect-btn');
    const first = form.dispatchEvent(new Event('submit', {cancelable: true}));
    const busy = {first, busy: connect.getAttribute('aria-busy'), loading: connect.classList.contains('is-loading'), width: connect.style.minWidth !== '',
      label: connect.querySelector('.ins-btn-label').textContent, testOff: document.getElementById('ins-test-btn').disabled,
      second: form.dispatchEvent(new Event('submit', {cancelable: true}))};
    return {flagged, busy};
  },
  retry: async () => {
    return {focus: document.activeElement.id};
  },
  target: async () => {
    let drawn = 0;
    const real = crypto.getRandomValues.bind(crypto);
    crypto.getRandomValues = (a) => (drawn++, real(a));
    const gen = document.getElementById('ins-gen-s_passwd');
    gen.click();
    const pass = document.getElementById('s_passwd');
    const made = {shown: !gen.hidden, length: pass.value.length, type: pass.type, drawn: drawn > 0};
    document.getElementById('webtitle').value = '  ';
    document.getElementById('ins-target-form').dispatchEvent(new Event('submit', {cancelable: true}));
    const site = {invalid: document.getElementById('webtitle').getAttribute('aria-invalid'), focus: document.activeElement.id, sent: window.__fetched.length};
    return {made, site};
  },
};
const out = {};
try {
  for (const [name, file] of Object.entries(JSON.parse(list))) {
    const tab = await browser.newPage();
    await tab.setViewport({width: 1440, height: 1600});
    await tab.goto('file://' + file, {waitUntil: 'load'});
    out[name] = await tab.evaluate(`(${drivers[name]})()`);
    if (name === 'start') {
      await Promise.all([tab.waitForNavigation(), tab.evaluate(() => {
        const select = document.getElementById('install_locale');
        select.value = 'de_DE';
        select.dispatchEvent(new Event('change'));
      })]);
      out.start.went = new URL(tab.url()).search;
    }
    await tab.close();
  }
} catch (e) {
  out.error = String(e && e.message ? e.message : e);
} finally {
  await browser.close();
}
process.stdout.write(JSON.stringify(out));
MJS);
    $out = (string) shell_exec('node ' . escapeshellarg($dir . 'run.mjs') . ' ' . escapeshellarg($pc) . ' ' . escapeshellarg($chrome) . ' ' . escapeshellarg((string) json_encode($files)) . ' 2>&1');
    $r   = json_decode($out, true);
    check('the browser run produced a reading', is_array($r) && !isset($r['error']), is_array($r) ? (string) ($r['error'] ?? '') : substr($out, 0, 400));

    return is_array($r) ? $r : array();
};
$r = $read($pages);
if ($r !== null) {
    pin('the theme toggle switches through window.insTheme and says which is on', array('flipped' => true, 'pressed' => true, 'stored' => true), array_intersect_key($r['start'] ?? array(), array('flipped' => 1, 'pressed' => 1, 'stored' => 1)));
    pin('the stage body fades only while it overflows', array(false, true, false), $r['start']['fade'] ?? null);
    pin('the language select reloads with install_locale', '?install_locale=de_DE', $r['start']['went'] ?? null);
    pin('a failed connection test flags its field, with the error line and the panel', array(
        'invalid' => 'true', 'describedby' => true, 'line' => 'Check the host.', 'panel' => 'Unknown host', 'focus' => 'dbhost', 'asked' => true, 'cleared' => true,
    ), $r['database']['flagged'] ?? null);
    pin('Connect goes busy, keeps its width, and blocks a second submit', array(
        'first' => true, 'busy' => 'true', 'loading' => true, 'width' => true, 'label' => 'Creating tables…', 'testOff' => true, 'second' => false,
    ), $r['database']['busy'] ?? null);
    pin('the first field the server flagged has the focus', 'password', $r['retry']['focus'] ?? null);
    pin('the generator makes a 16 character password from crypto.getRandomValues and shows it', array('shown' => true, 'length' => 16, 'type' => 'text', 'drawn' => true), $r['target']['made'] ?? null);
    pin('an empty site name is flagged before anything is sent', array('invalid' => 'true', 'focus' => 'webtitle', 'sent' => 0), $r['target']['site'] ?? null);
}

exit(harness_result());
