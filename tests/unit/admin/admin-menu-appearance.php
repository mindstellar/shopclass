<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Appearance menu: core entries first, Customise right after Manage themes with the active
 * theme's name beside it, and the settings page the customiser edits has no entry of its own
 * but still opens. A child theme hides a parent's entry on init_admin.
 *
 * DB-backed.  Usage:  php tests/unit/admin/admin-menu-appearance.php
 */

declare(strict_types=1);

ob_start();

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

define('SCRATCH', scratchdb_name('osc_admin_menu_appearance'));

$admin = scratchdb_session(SCRATCH);
osc_set_preference('version', OSCLASS_VERSION);
test_sign_in_admin(seed_admin($admin, 'ada'));

// The parent theme's index.php names it with markup, so the hint must escape it.
$themes = osc_themes_path();
mkdir($themes . 'shelf');
file_put_contents($themes . 'shelf/index.php', "<?php\n/*\nTheme Name: Shelf <b>&</b>\n*/\n");
file_put_contents($themes . 'shelf/functions.php', "<?php\n"
    . "osc_admin_menu_appearance('Shelf: Brand', osc_admin_base_url(true) . '?page=appearance&action=render&file=shelf', 'shelf_brand');\n"
    . "osc_admin_menu_appearance('Shelf: Settings', osc_admin_base_url(true) . '?page=appearance&action=render&file=shelf2', 'shelf_settings');\n");
mkdir($themes . 'shelf-kid');
file_put_contents($themes . 'shelf-kid/index.php', "<?php\n/*\nTheme Name: Shelf Kid\nParent Theme: shelf\n*/\n");
file_put_contents($themes . 'shelf-kid/functions.php', "<?php\n"
    . "osc_add_hook('init_admin', static fn () => osc_remove_admin_submenu_page('appearance', 'shelf_brand'));\n"
    . "osc_remove_admin_submenu_page('appearance', 'shelf_settings');\n");
test_instance(WebThemes::class, null);
osc_set_preference('theme', 'shelf');

$tone = array(array('name' => 'tone', 'label' => 'Tone', 'type' => 'select', 'default' => 'warm', 'options' => array('warm' => 'Warm', 'cool' => 'Cool')));
osc_register_settings_page('shelf', array('title' => 'Shelf look', 'menu' => 'appearance', 'fields' => $tone));
osc_register_settings_page('shelf-extra', array('title' => 'Shelf extra', 'menu' => 'appearance', 'fields' => $tone));

/** The admin menu as an admin request builds it, with $theme run where the theme's functions.php loads. */
function build(callable $theme): AdminMenu
{
    $menu = new AdminMenu();
    test_instance(AdminMenu::class, $menu);
    $menu->init();
    $theme();
    osc_run_hook('init_admin');

    return $menu;
}

/** @return string[] */
function appearance_ids(AdminMenu $menu): array
{
    return array_keys($menu->get_array_menu()['appearance']['sub'] ?? array());
}

function sidebar(AdminMenu $menu): string
{
    ob_start();
    $menu->renderAdminMenu();

    return (string) ob_get_clean();
}

$withCustomiser = static function (): void {
    osc_admin_menu_appearance('Shelf: Brand', osc_admin_base_url(true) . '?page=appearance&action=render&file=shelf', 'shelf_brand');
    osc_add_theme_support('customiser', array('settings' => array('page' => 'shelf', 'fields' => array('tone'))));
};

harness_section('A theme with a customiser');

$menu = build($withCustomiser);
pin('core entries first, Customise right after Manage themes, then the theme\'s',
    array('appearance_manage', 'appearance_customise', 'appearance_widgets', 'appearance_menus', 'settings-page-shelf-extra', 'shelf_brand'),
    appearance_ids($menu));
$html = sidebar($menu);
check('Customise names the active theme, escaped', str_contains($html, 'Customise <span class="submenu-hint">Shelf &lt;b&gt;&amp;&lt;/b&gt;</span>'));
check('...and no other entry carries a hint', substr_count($html, 'submenu-hint') === 1);
check('the settings page the customiser edits has no entry', !str_contains($html, 'id="settings-page-shelf"'));
check('...the theme\'s other settings page keeps its entry', str_contains($html, 'id="settings-page-shelf-extra"'));

$_GET                    = array('page' => 'settings', 'action' => 'custom', 'id' => 'shelf');
$_POST                   = array();
$_SERVER['QUERY_STRING'] = 'page=settings&action=custom&id=shelf';
Params::init();
http_response_code(200);
$open = test_request(static function (): void {
    (new class () extends CAdminSettings {
        use StopsAtRedirect;
    })->doModel();
});
pin('the hidden settings page still opens by its URL', array(200, ''), array(http_response_code(), $open['redirect']));
check('...and draws its form', str_contains($open['html'], 'id="settings-page-shelf"') && str_contains($open['html'], 'name="tone"'), substr($open['html'], 0, 400));

harness_section('A theme without a customiser');

\mindstellar\theme\ThemeSupports::getInstance()->remove('customiser');
$menu = build(static function (): void {
    osc_admin_menu_appearance('Shelf: Brand', osc_admin_base_url(true) . '?page=appearance&action=render&file=shelf', 'shelf_brand');
});
pin('no Customise, and every settings page keeps its entry',
    array('appearance_manage', 'appearance_widgets', 'appearance_menus', 'settings-page-shelf', 'settings-page-shelf-extra', 'shelf_brand'),
    appearance_ids($menu));
check('no hint anywhere', !str_contains(sidebar($menu), 'submenu-hint'));

harness_section('Partial customisers keep access to the whole page');

osc_register_settings_page('shelf-full', [
    'title' => 'Full settings', 'menu' => 'appearance',
    'fields' => [...$tone, ['name' => 'tagline', 'type' => 'text', 'label' => 'Tagline']],
]);
osc_register_settings_page('shelf-secret', [
    'title' => 'Private settings', 'menu' => 'appearance',
    'fields' => [...$tone, ['name' => 'key', 'type' => 'secret', 'label' => 'Key', 'write_only' => true]],
]);
foreach (['shelf-full' => ['tone'], 'shelf-secret' => ['tone', 'key']] as $page => $fields) {
    $menu = build(static fn () => osc_add_theme_support('customiser', ['settings' => ['page' => $page, 'fields' => $fields]]));
    $ids = appearance_ids($menu);
    check("Customise and $page are both reachable", in_array('appearance_customise', $ids, true) && in_array("settings-page-$page", $ids, true));
}
\mindstellar\theme\ThemeSupports::getInstance()->remove('customiser');

harness_section('A child theme hides a parent entry');

osc_set_preference('theme', 'shelf-kid');
test_instance(WebThemes::class, null);
$menu = build(static fn () => WebThemes::init());
$ids  = appearance_ids($menu);
check('removed on init_admin, after the parent\'s functions.php: gone', !in_array('shelf_brand', $ids, true), implode(',', $ids));
check('removed while the child\'s functions.php loads: the parent adds it back after', in_array('shelf_settings', $ids, true), implode(',', $ids));

$code = harness_result();
ob_end_flush();
exit($code);
