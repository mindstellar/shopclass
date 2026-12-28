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
 * An admin theme besides Modern: its theme.json, the files it takes from Modern, the dashboard card, each
 * admin's own choice, the site setting, and the setting after an update.
 *
 * Usage: php tests/unit/admin/admin-theme-choice.php [demo]
 */
define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/temp-dir.php';

use mindstellar\admin\form\MainSettingsScreen;
use mindstellar\migration\MigrationRunner;
use mindstellar\settings\SettingsPageRegistry;

$demo = ($argv[1] ?? '') === 'demo';
if ($demo) {
    define('DEMO', true);
}
ob_start();
$db = api_admin_boot('osc_unit_admin_theme_choice');
seed_locale($db);
$boss  = api_admin_seed_admin($db, 'boss');
$other = api_admin_seed_admin($db, 'other');
$mod   = api_admin_seed_admin($db, 'mod', true);
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => 'en_US'] as $key => $value) {
    osc_set_preference($key, $value);
}
osc_reset_preferences();
$root = osc_admin_base_path();
$dir  = $root . 'themes/fake/';
mkdir($dir . 'css', 0777, true);
touch($dir . 'css/fake.css');
mkdir($dir . 'js');
touch($dir . 'js/fake.js');
require_once $root . 'themes/modern/functions.php';
$json = static function (string|array $change = []) use ($dir): void {
    file_put_contents($dir . 'theme.json', is_string($change) ? $change : json_encode($change + [
        'name' => 'Fake', 'version' => '1.0', 'parent' => 'modern', 'requires' => ['css/fake.css'],
    ]));
};

/** The next request of an admin: the theme it gets. */
$as = static function (int $id): string {
    scratchdb_forget_cache();
    test_instance(Preference::class, null);
    $entries = new ReflectionProperty(\mindstellar\base\Registry::class, 'entries');
    $entries->setValue(SettingsPageRegistry::getInstance(), array_diff_key($entries->getValue(SettingsPageRegistry::getInstance()), [MainSettingsScreen::PAGE_ID => 1]));
    test_sign_in_admin($id);
    test_visit([]);
    test_instance(AdminThemes::class, null);

    return osc_current_admin_theme();
};
$offer = static function (int $id) use ($as): string {
    $as($id);

    return implode(' ', AdminThemes::offer() ?? []);
};
$post = static fn (string $action, array $fields = [], bool $token = true, string $method = 'POST'): array => test_admin_request(
    static function (): void {
        (new class () extends CAdminMain {
            use StopsAtRedirect;
        })->doModel();
    },
    '',
    $action,
    $fields,
    [],
    $token,
    $method
);
/** Post Settings > General; the messages. */
$save = static function (array $change, ?int $who = null) use ($as, $boss): array {
    $as($who ?? $boss);
    $post = $change + ['pageTitleen_US' => 'Site', 'contactEmail' => 'a@example.test', 'language' => 'en_US', 'admin_language' => 'en_US',
        'weekStart' => '0', 'timezone' => 'UTC', 'dateFormat' => 'Y/m/d', 'timeFormat' => 'H:i', 'num_rss_items' => '25',
        'max_latest_items_at_home' => '9', 'default_results_per_page' => '20', 'update_channel' => 'stable', 'site_mode' => osc_is_shop_mode() ? 'shop' : 'classifieds'];
    $answer = test_admin_request(static function (): void {
        (new class () extends CAdminSettingsMain {
            use StopsAtRedirect;

            public function doView($file)
            {
            }
        })->doModel();
    }, 'settings', 'update', $post);
    osc_reset_preferences();

    return $answer;
};
$fields = static function () use ($as, $boss): array {
    $as($boss);
    MainSettingsScreen::register();

    return MainSettingsScreen::formVars()['values'];
};
$saved = ['ok:General settings have been updated'];
/** What an admin sees of the choice: the card, the account menu link, the setting. */
$places = static function (int $id) use ($as, $fields): array {
    $as($id);
    $html = html_of(static function (): void {
        View::getInstance()->_exportVariableToView('dashboard', ['widgets' => [], 'hidden' => [], 'order' => []]);
        (new CAdminMain())->doModel();
    });

    return [str_contains($html, 'id="dash-admin-theme"'), str_contains($html, 'action=admin_layout"'), array_key_exists('admin_theme', $fields())];
};
$choose = static function (int $id, string $theme, string $action = 'admin_layout') use ($as, $post): array {
    $as($id);

    return $post($action, ['admin_layout' => $theme]);
};
if ($demo) {
    $json();
    $answer = $save(['admin_theme' => 'fake']);
    pin('a demo site saves the rest and keeps its admin theme', [$saved, 'modern'], [$answer['messages'], osc_admin_theme()]);
    exit(harness_result());
}

harness_section('only Modern installed');
pin('no card, no menu link, no setting', [false, false, false], $places($boss));
$choose($boss, 'fake');
$choose($boss, 'fake', 'admin_layout_later');
$as($boss);
pin('the page goes to the dashboard', osc_admin_base_url(true), $post('admin_layout', [], true, 'GET')['redirect']);
pin('nothing is saved', 0, (int) $db->query('SELECT COUNT(*) FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_section LIKE 'admin_layout%'")->fetch_row()[0]);

harness_section('a theme without theme.json');
osc_set_preference('admin_theme', 'fake');
pin('the site can use it', ['fake', $dir], [$as($boss), AdminThemes::getInstance()->getCurrentThemePath()]);
pin('it gets no files from Modern', $dir . 'main/index.php', AdminThemes::getInstance()->filePath('main/index.php'));
mkdir($root . 'themes/second');
file_put_contents($root . 'themes/second/theme.json', '{"name":"Second","version":"2"}');
$as($boss);
osc_set_preference((string) $boss, 'modern', 'admin_layout');
pin('an own choice from before does not count', 'fake', $as($boss));
osc_delete_preference((string) $boss, 'admin_layout');
pin('such a site gets no choice', [], AdminThemes::choices());
check('no setting', !array_key_exists('admin_theme', $fields()));
$save(['admin_theme' => 'second']);
pin('a save keeps it', 'fake', osc_admin_theme());
test_remove_dir($root . 'themes/second');
osc_set_preference('admin_theme', 'modern');

harness_section('theme.json');
$json();
pin('name and version', ['name' => 'Fake', 'version' => '1.0'], AdminThemes::themeInfo('fake'));
osc_set_preference((string) $other, 'fake', 'admin_layout');
$bad = [
    'empty' => '', 'broken' => '{"name":', 'a word' => '"x"', 'no name' => '{"version":"1"}', 'no version' => '{"name":"Fake"}',
    'a blank name' => ['name' => ' '], 'a list as name' => ['name' => ['x']], 'a blank version' => ['version' => ' '], 'a list as version' => ['version' => ['x']], 'another parent' => ['parent' => 'other'],
    'a missing file' => ['requires' => ['css/none.css']], 'a folder' => ['requires' => ['css']], 'a file outside' => ['requires' => ['../modern/functions.php']],
    'a full path' => ['requires' => [$dir . 'css/fake.css']], 'a number as file' => ['requires' => [1]], 'a word for requires' => ['requires' => 'css/fake.css'],
];
foreach ($bad as $what => $change) {
    $json($change);
    osc_set_preference('admin_theme', 'fake');
    $as($boss);
    $site = [AdminThemes::getInstance()->getCurrentThemePath(), \mindstellar\admin\LoginParts::dir()];
    osc_set_preference('admin_theme', 'modern');
    pin("$what: Modern everywhere", [AdminThemes::fallbackPath(), AdminThemes::fallbackPath(), 'modern', ''], [...$site, $as($other), $offer($boss)]);
}
$json();
foreach (['../themes/fake', 'fake/', "fake\n", '', '.', str_repeat('a', 65)] as $slug) {
    pin('bad folder name ' . json_encode($slug), [null, 'modern'], [AdminThemes::themeInfo($slug), AdminThemes::themeOrModern($slug)]);
}
rename($dir, $root . 'themes/' . str_repeat('a', 64));
pin('a folder name of 64 letters', 'Fake', AdminThemes::themeInfo(str_repeat('a', 64))['name'] ?? null);
rename($root . 'themes/' . str_repeat('a', 64), $dir);
$json(['requires' => null, 'parent' => null]);
pin('parent and requires are optional', 'Fake', AdminThemes::themeInfo('fake')['name'] ?? null);
$as($other);
pin('without a parent no files from Modern', $dir . 'main/index.php', AdminThemes::getInstance()->filePath('main/index.php'));
$json();
pin('the saved choice is back with a good file', 'fake', $as($other));
pin('the theme in use', 'Fake', AdminThemes::themeInfo()['name'] ?? null);

harness_section('files from Modern');
$url = osc_admin_base_url() . 'themes/';
pin('own script', $url . 'fake/js/fake.js', osc_current_admin_theme_js_url('fake.js'));
pin('own file', [$dir . 'css/fake.css', $url . 'fake/css/fake.css'], [AdminThemes::getInstance()->filePath('css/fake.css'), osc_current_admin_theme_styles_url('fake.css')]);
pin('a file it does not have', [$root . 'themes/modern/main/index.php', $url . 'modern/js/x.js'], [AdminThemes::getInstance()->filePath('main/index.php'), osc_current_admin_theme_js_url('x.js')]);
pin('the dashboard is Modern\'s, without the card', [false, true, true], $places($other));
$as($other);
pin('the folders plugins add a name to', [$url . 'modern/css/', $url . 'modern/js/'], [AdminThemes::getInstance()->getCurrentThemeStyles(), AdminThemes::getInstance()->getCurrentThemeJs()]);
pin('folders', [$url . 'modern/', $url . 'modern/css/', $url . 'modern/js/'], [osc_current_admin_theme_url(), osc_current_admin_theme_styles_url(), osc_current_admin_theme_js_url()]);

harness_section('own choice against the site default');
foreach (['modern', 'fake'] as $site) {
    osc_set_preference('admin_theme', $site);
    foreach (['' => $site, 'modern' => 'modern', 'fake' => 'fake', 'gone' => $site] as $own => $expected) {
        osc_delete_preference((string) $boss, 'admin_layout');
        if ($own !== '') {
            osc_set_preference((string) $boss, $own, 'admin_layout');
        }
        pin("site $site, own " . ($own ?: 'none'), $expected, $as($boss));
    }
}
osc_set_preference((string) $boss, 'modern', 'admin_layout');
$as($boss);
Params::setParam('page', 'login');
test_instance(AdminThemes::class, null);
pin('the sign-in page keeps the site theme', 'fake', osc_current_admin_theme());
osc_set_preference('admin_theme', 'modern');
osc_delete_preference((string) $boss, 'admin_layout');

harness_section('the card');
pin('card, menu link and setting', [true, true, true], $places($boss));
$as($boss);
$card = test_html_xpath($post('', [], true, 'GET')['html']);
$form = "//*[@id='dash-admin-theme']//form[@method='post' and contains(@action,'?action=admin_layout')]";
pin('the card posts the theme', 'fake', $card->evaluate("string($form//input[@name='admin_layout']/@value)"));
pin('Try it, and Not now with its own address', [2.0, 1.0], [$card->evaluate("count($form//button[@type='submit'])"), $card->evaluate("count($form//button[contains(@formaction,'?action=admin_layout_later')])")]);
pin('a moderator gets the offer too', 'fake Fake 1.0', $offer($mod));
pin('not in the theme itself', '', $offer($other));
$as($boss);
$post('admin_layout_later', ['admin_layout' => 'fake'], false);
pin('Not now without a token saves nothing', 'fake Fake 1.0', $offer($boss));
$post('admin_layout_later', ['admin_layout' => 'fake'], true, 'GET');
pin('Not now by GET saves nothing', 'fake Fake 1.0', $offer($boss));
$choose($boss, 'fake', 'admin_layout_later');
pin('Not now hides it for this admin only', ['', 'fake Fake 1.0', 'modern'], [$offer($boss), $offer($mod), $as($boss)]);
pin('the menu link and the setting stay', [false, true, true], $places($boss));
$json(['version' => '1.1']);
pin('a new version comes back', 'fake Fake 1.1', $offer($boss));
$json(['version' => '0.9']);
pin('an older one too', 'fake Fake 0.9', $offer($boss));
$json(['version' => '1.1']);
$as($boss);
$post('admin_layout', ['admin_layout' => 'fake'], false);
pin('Try it without a token changes nothing', 'modern', $as($boss));
$choose($boss, 'fake');
pin('Try it changes this admin only', ['fake', 'modern', 'modern'], [$as($boss), $as($mod), osc_admin_theme()]);
$answer = $choose($boss, '../modern');
pin('an unknown theme is refused', [['error:That admin theme is unavailable.'], 'fake'], [$answer['messages'], $as($boss)]);

harness_section('back from a theme that breaks a page');
mkdir($dir . 'main');
mkdir($dir . 'parts');
foreach (['functions.php', 'main/index.php', 'main/admin-layout.php', 'parts/header.php'] as $file) {
    file_put_contents($dir . $file, '<?php throw new Error("broken theme");');
}
$as($boss);
pin('the theme is in use', $dir . 'parts/header.php', AdminThemes::getInstance()->filePath('parts/header.php'));
Params::setParam('action', 'admin_layout');
test_instance(AdminThemes::class, null);
pin('its page runs in Modern, with its functions.php', [$root . 'themes/modern/functions.php', AdminThemes::fallbackPath()], [AdminThemes::getInstance()->filePath('functions.php'), AdminThemes::getInstance()->getCurrentThemePath()]);
$html = $post('admin_layout', [], true, 'GET')['html'];
$list = test_html_xpath($html)->query("//form[@method='post' and contains(@action,'?action=admin_layout')]//button[@name='admin_layout']/@value");
pin('it posts either theme', ['modern', 'fake'], array_map(static fn (DOMNode $value): string => $value->nodeValue, iterator_to_array($list)));
check('...by name and version', str_contains($html, 'Use Fake 1.1'));
$post('admin_layout', ['admin_layout' => 'modern']);
pin('going back hides the card', ['modern', ''], [$as($boss), $offer($boss)]);
foreach (['main', 'parts'] as $folder) {
    test_remove_dir($dir . $folder);
}
unlink($dir . 'functions.php');

harness_section('the setting');
pin('shows the site default', 'modern', $fields()['admin_theme'] ?? null);
pin('a save is accepted', $saved, $save(['admin_theme' => 'fake'])['messages']);
pin('the site default is saved', 'fake', osc_admin_theme());
pin('an own choice of Modern stays', 'modern', $as($boss));
pin('others follow it', 'fake', $as($mod));
$save(['admin_theme' => 'zz']);
pin('an unknown theme is not saved', 'fake', osc_admin_theme());
$json('');
$save(['admin_theme' => 'modern']);
pin('a save with a broken theme keeps the choice', 'fake', osc_admin_theme());
mkdir($root . 'themes/second');
file_put_contents($root . 'themes/second/theme.json', '{"name":"Second","version":"2"}');
$save(['admin_theme' => 'modern']);
pin('...also when another theme can be chosen', 'fake', osc_admin_theme());
test_remove_dir($root . 'themes/second');
$json();
osc_set_preference('admin_theme', 'modern');
$answer = $save(['admin_theme' => 'fake'], $mod);
pin('a moderator is sent away and saves nothing', [osc_admin_base_url(), 'modern'], [$answer['redirect'], osc_admin_theme()]);

harness_section('an update');
$ledger = MigrationRunner::forCore();
$ledger->ensureLedger();
$ledger->baseline();
foreach (['a theme with theme.json' => [[], 'fake'], 'a broken one' => ['', 'modern'], 'one without' => [null, 'modern']] as $what => [$change, $after]) {
    $change === null ? unlink($dir . 'theme.json') : $json($change);
    osc_set_preference('admin_theme', 'fake');
    $result = json_decode((string) \mindstellar\upgrade\Osclass::upgradeDB(), true);
    pin("$what after an update", [0, $after], [(int) ($result['error'] ?? -1), osc_admin_theme()]);
}

harness_section('demo mode');
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' demo 2>&1', $out, $code);
check('the setting is locked', $code === 0, implode("\n", $out));

exit(harness_result());
