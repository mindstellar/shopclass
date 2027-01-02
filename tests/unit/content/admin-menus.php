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
 * Appearance > Menus: the save and delete posts check the CSRF token first, refuse a
 * moderator, store the posted JSON through MenuService and flash its errors, create a new
 * empty menu once, and send main back to the automatic menu. The screen starts main from
 * the automatic items or the theme's default, offers the built-in pages, and refuses a
 * moderator with 403.
 * DB-backed. Usage: php tests/unit/content/admin-menus.php
 */

// Buffered from the start, so the screen can still set its status code.
ob_start();

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

$admin = scratchdb_session('osc_admin_menus');

/** The real controller; the page it would draw is only named, and what it hands to it stays in the view. */
final class MenusScreen extends CAdminAppearance
{
    use StopsAtRedirect;

    public function doView($file)
    {
    }
}

use mindstellar\menu\MenuService;

seed_locale($admin, 'en_US', 'English');
osc_set_preference('version', OSCLASS_VERSION);
osc_set_preference('language', 'en_US');
$adminId   = seed_admin($admin, 'ada');
$moderator = seed_admin($admin, 'mo', array('b_moderator' => 1));
test_sign_in_admin($adminId);
// A moderator reaches the appearance screen only when a plugin opens it to them.
osc_add_filter('moderator_access', static fn (array $pages): array => array_merge($pages, array('appearance')));
$motors = seed_category($admin, 'Motors');
$about  = seed_page($admin, 'about', 'About us');

/** One admin request to the Menus screen; $token false leaves the CSRF token out. */
function drive(string $action, array $post = array(), bool $token = true): array
{
    View::getInstance()->_erase('menuEditor');
    $r = test_admin_request(static fn () => (new MenusScreen())->doModel(), 'appearance', $action, $post, array(), $token);
    $editor = View::getInstance()->_get('menuEditor');

    return array(
        'status'    => $r['status'],
        'redirects' => $r['redirect'] === '' ? array() : array($r['redirect']),
        'flashes'   => $r['messages'],
        'view'      => $editor === '' ? array() : array('menuEditor' => $editor),
    );
}

$service = MenuService::getInstance();
$items   = json_encode(array(
    array('type' => 'link', 'url' => '/sale', 'label' => array('en_US' => 'Sale')),
    array('type' => 'category', 'ref' => $motors, 'children' => array(array('type' => 'page', 'ref' => $about))),
));

harness_section('screen');
$r = drive('menus');
pin('main is opened by default', 'main', $r['view']['menuEditor']['id']);
pin('unsaved main starts from the automatic items', array(array('type' => 'category', 'ref' => $motors)), $r['view']['menuEditor']['items']);
pin('the page list offers the page', array(array('id' => $about, 'name' => 'About us')), $r['view']['menuEditor']['pages']);
pin('no theme place: none passed to the view', null, $r['view']['menuEditor']['place']);
\mindstellar\theme\ThemeSupports::getInstance()->add('menus', array('main' => array('label' => 'Top bar', 'depth' => 1), 'strip' => array('label' => 'Strip')));
pin('main shows its place', array('label' => 'Top bar', 'depth' => 1, 'hint' => ''), drive('menus', array())['view']['menuEditor']['place']);
pin('a declared unsaved menu opens', 'strip', drive('menus', array('menu' => 'strip'))['view']['menuEditor']['id']);
\mindstellar\theme\ThemeSupports::getInstance()->reset();
pin('an unknown menu opens main', 'main', drive('menus', array('menu' => 'nope'))['view']['menuEditor']['id']);

harness_section('a theme without menu places');
$screen = static function (string $action = 'menus', array $post = array()): string {
    drive($action, $post);
    ob_start();
    require ABS_PATH . 'oc-admin/themes/modern/appearance/menus.php';

    return (string) ob_get_clean();
};
check('the editor says how to show a menu', str_contains($screen(), 'id="menu-no-places"'));
\mindstellar\theme\ThemeSupports::getInstance()->add('menus', array('main' => array('label' => 'Top bar')));
check('a theme with places does not get the line', !str_contains($screen(), 'id="menu-no-places"'));
\mindstellar\theme\ThemeSupports::getInstance()->reset();

harness_section('status line and place hint');
$status = static function (string $html): string {
    return preg_match('#id="menu-saved-state">([^<]*)<#', $html, $m) === 1 ? $m[1] : '';
};
pin('unsaved main: the automatic line', 'Automatic: your top categories. Save to use this list instead.', $status($screen()));
$service->save('main', json_decode($items, true));
\mindstellar\theme\ThemeSupports::getInstance()->add('menus', array('main' => array('label' => 'Top bar', 'hint' => 'One <b>row</b> only.')));
$html = $screen();
pin('saved and in a theme place: visitors see it', 'Saved. Visitors see this menu.', $status($html));
check('the place hint is printed, escaped', str_contains($html, 'id="menu-place-hint">One &lt;b&gt;row&lt;/b&gt; only.</p>'));
\mindstellar\theme\ThemeSupports::getInstance()->add('menus', array('main' => array('label' => 'Top bar')));
check('no hint, no hint line', !str_contains($screen(), 'id="menu-place-hint"'));
\mindstellar\theme\ThemeSupports::getInstance()->reset();
pin('saved with no theme place: says how to show it', 'Saved. Add a Menu widget to show it on the site.', $status($screen()));

harness_section('theme default and built-in pages');
$service->delete('main');
\mindstellar\theme\ThemeSupports::getInstance()->add('menus', array('main' => array('label' => 'Top bar', 'default' => array(
    array('type' => 'builtin', 'ref' => 'home'),
    array('type' => 'builtin', 'ref' => 'contact', 'label' => 'Help'),
))));
$r = drive('menus');
pin('unsaved main starts from the theme default', array(
    array('type' => 'builtin', 'ref' => 'home'),
    array('type' => 'builtin', 'ref' => 'contact', 'label' => array('en_US' => 'Help')),
), $r['view']['menuEditor']['items']);
pin('the palette offers every built-in page, switched-off ones marked', array('home' => true, 'search' => true, 'contact' => true, 'post' => !osc_is_shop_mode(), 'login' => false, 'register' => false), array_column($r['view']['menuEditor']['builtins'], 'on', 'id'));
pin('the status line names the theme default', 'Automatic: your theme&#039;s default menu. Change it and save to make it your own.', $status($screen()));
$service->save('main', array(array('type' => 'builtin', 'ref' => 'search')));
check('saved over a theme default: it can go back to automatic', str_contains($screen(), 'Use the automatic menu'));
pin('a built-in page is saved as a ref', array(array('type' => 'builtin', 'ref' => 'search')), $service->load('main')['items']);
$service->delete('main');
\mindstellar\theme\ThemeSupports::getInstance()->reset();
$html = $screen('menu_save_post', array('menu' => 'main', 'items' => json_encode(array(array('type' => 'link', 'url' => 'nope', 'label' => array('en_US' => 'x'))))));
pin('a refused save: no "Saved" line', 'Not saved. Fix the problem named above and save again.', $status($html));
$service->delete('main');

harness_section('sidebar after a refused save');
$_GET                    = array();
$_POST                   = array('page' => 'appearance', 'action' => 'menu_save_post', 'menu' => 'main');
$_SERVER['QUERY_STRING'] = '';
Params::init();
$sidebar = AdminMenu::getInstance();
$sidebar->init();
pin('Appearance > Menus stays lit', array('appearance', 'appearance_menus'), $sidebar->currentIds());

harness_section('csrf');
$r = drive('menu_save_post', array('menu' => 'main', 'items' => $items), false);
check('save checks the token before anything', $r['flashes'] === array('error:Probable invalid request.'));
check('...and nothing is stored', $service->load('main') === null);
$r = drive('menu_delete_post', array('menu' => 'main'), false);
check('delete checks the token', $r['flashes'] === array('error:Probable invalid request.'));

harness_section('moderator');
test_sign_in_admin($moderator, moderator: true);
pin('a moderator gets 403 on the screen', 403, drive('menus')['status']);
$r = drive('menu_save_post', array('menu' => 'main', 'items' => $items));
check('a moderator cannot save', $service->load('main') === null && in_array('error:Only an administrator can edit the menus.', $r['flashes'], true));
test_sign_in_admin($adminId);

harness_section('save');
$r = drive('menu_save_post', array('menu' => 'main', 'items' => $items));
pin('saved', array('ok:Menu saved.'), $r['flashes']);
pin('back to the same menu', array('http://localhost/oc-admin/index.php?page=appearance&action=menus&menu=main'), $r['redirects']);
pin('the nested menu is stored', array('Sale', 'Motors'), array_column(osc_menu('main'), 'label'));
pin('...with its child', array(array('label' => 'About us', 'url' => 'http://localhost/index.php?page=page&id=' . $about)), osc_menu('main')[1]['children']);

$r = drive('menu_save_post', array('menu' => 'main', 'items' => json_encode(array(array('type' => 'link', 'url' => 'javascript:alert(1)', 'label' => array('en_US' => 'x')), array('type' => 'tag')))));
pin('validation errors are flashed, one each, and name the link', array('error:The link &quot;x&quot; needs an address that starts with http://, https:// or /.', 'error:A menu item has an unknown type.'), $r['flashes']);
pin('a refused save does not redirect', array(), $r['redirects']);
pin(
    'it draws the editor again with the posted link, marked unsaved',
    array(true, array(array('type' => 'link', 'ref' => 0, 'url' => 'javascript:alert(1)', 'label' => array('en_US' => 'x')))),
    array($r['view']['menuEditor']['draft'], $r['view']['menuEditor']['items'])
);
pin('...and the saved menu is kept', array('Sale', 'Motors'), array_column(osc_menu('main'), 'label'));
$r = drive('menu_save_post', array('menu' => 'main', 'items' => json_encode(array(array('type' => 'link', 'url' => 'nope', 'label' => array('en_US' => 'a & "b"'))))));
pin('a posted label is escaped in the flash', array('error:The link &quot;a &amp; &quot;b&quot;&quot; needs an address that starts with http://, https:// or /.'), $r['flashes']);
$r = drive('menu_save_post', array('menu' => 'ghost', 'items' => json_encode(array(array('type' => 'link', 'url' => 'nope', 'label' => array('en_US' => 'x'))))));
pin('a refused save for a menu that cannot be edited draws no draft in another menu', array(null, 1), array($r['view']['menuEditor'] ?? null, count($r['redirects'])));
$r = drive('menu_save_post', array('menu' => 'main', 'items' => 'not json'));
pin('bad JSON is refused', array('error:The menu could not be read.'), $r['flashes']);

harness_section('create and delete');
$r = drive('menu_save_post', array('menu' => 'side', 'label' => 'Side <b>links</b>', 'create' => '1'));
pin('a new menu is created empty', array('label' => 'Side links', 'items' => array()), $service->load('side'));
pin('...and opened', array('http://localhost/oc-admin/index.php?page=appearance&action=menus&menu=side'), $r['redirects']);
$r = drive('menu_save_post', array('menu' => 'side', 'label' => 'Again', 'create' => '1'));
pin('creating it twice is refused', array('error:A menu with that id already exists.'), $r['flashes']);
pin('...and its name kept', 'Side links', $service->load('side')['label']);
drive('menu_save_post', array('menu' => 'side', 'items' => $items));
pin('saving items keeps the menu name', 'Side links', $service->load('side')['label']);
$r = drive('menu_save_post', array('menu' => 'Bad Id', 'label' => 'x', 'create' => '1'));
check('a bad id is refused', str_contains(implode(' ', $r['flashes']), 'menu id'));

$r = drive('menu_delete_post', array('menu' => 'main'));
pin('main goes back to automatic', array('ok:The automatic menu is back.'), $r['flashes']);
pin('...listing the top categories', array('Motors'), array_column(osc_menu('main'), 'label'));
$r = drive('menu_delete_post', array('menu' => 'side'));
pin('a custom menu is deleted', array('ok:Menu deleted.'), $r['flashes']);
check('...and gone', $service->load('side') === null && osc_menu('side') === array());

exit(harness_result());
