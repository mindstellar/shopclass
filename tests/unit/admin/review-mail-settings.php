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
 * The admin e-mail block on Settings > General: what it draws, what it saves, and that the
 * Listings, Comments and Users screens no longer save the switches that moved.
 *
 * Usage:  php tests/unit/admin/review-mail-settings.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';
require_once __DIR__ . '/../../lib/page-in-chrome.php';
require_once __DIR__ . '/../../lib/role-kit.php';
require_once __DIR__ . '/../../lib/review-kit.php';

use mindstellar\admin\ExposedSettings;

$admin = scratchdb_session('osc_unit_review_mail_settings');

// Several settings views declare a customHead() at file scope, so a process that draws more
// than one of them -- which a request never does and this file does constantly -- would die on
// the redeclaration. Such a view is drawn from a copy whose head function has a name of its own.
$GLOBALS['views']      = array();
$GLOBALS['viewCopies'] = 0;
osc_add_hook('before_admin_html', static function (): void {
    foreach (debug_backtrace(0) as $frame) {
        if ($frame['function'] === 'doView') {
            break;
        }
    }
    $view               = $frame['args'][0];
    $GLOBALS['views'][] = $view;
    $theme              = AdminThemes::getInstance()->getCurrentThemePath();
    $real               = ABS_PATH . 'oc-admin/themes/modern/';
    // Runs: the view, from a copy whose head function has a name of its own.
    $source             = (string) file_get_contents($real . $view);
    if (!str_contains($source, 'function customHead(')) {
        return;
    }
    // The theme folder is made of links; the view's own folder has to be a real one.
    $dir = dirname($view) . '/';
    if (is_link($theme . rtrim($dir, '/'))) {
        unlink($theme . rtrim($dir, '/'));
        mkdir($theme . $dir);
        foreach (array_diff(scandir($real . $dir), array('.', '..')) as $entry) {
            symlink($real . $dir . $entry, $theme . $dir . $entry);
        }
    }
    unlink($theme . $view);
    $name = 'customHead_v' . ++$GLOBALS['viewCopies'];
    file_put_contents($theme . $view, str_replace(array('function customHead(', "'customHead'"), array('function ' . $name . '(', "'" . $name . "'"), $source));
});

function rm_pref(mysqli $admin, string $name): ?string
{
    $stmt = $admin->prepare('SELECT s_value FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_section = 'osclass' AND s_name = ?");
    $stmt->bind_param('s', $name);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();

    return $row === null ? null : (string) $row[0];
}

function rm_seed(mysqli $admin, string $name, string $value, string $type = 'STRING'): void
{
    $stmt = $admin->prepare('REPLACE INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', ?, ?, ?)");
    $stmt->bind_param('sss', $name, $value, $type);
    $stmt->execute();
    $stmt->close();
}

/** @return array{flashes:list<string>,drawn:string} */
function rm_drive(string $controller, string $action, array $fields = array()): array
{
    $GLOBALS['views'] = array();
    $run = test_admin_request(static fn () => (new $controller())->doModel(), 'settings', $action, $fields);

    return array('flashes' => $run['messages'], 'drawn' => $run['html']);
}

seed_locale($admin, 'en_US', 'English');
seed_currency($admin, 'USD', 'US Dollar');
foreach (array(
    array('pageTitle', 'Shop', 'STRING'), array('contactEmail', 'owner@example.test', 'STRING'),
    array('language', 'en_US', 'STRING'), array('admin_language', 'en_US', 'STRING'),
    array('currency', 'USD', 'STRING'), array('timezone', 'UTC', 'STRING'), array('weekStart', '0', 'STRING'),
    array('dateFormat', 'F j, Y', 'STRING'), array('timeFormat', 'g:i a', 'STRING'),
    array('notify_new_item', '1', 'BOOLEAN'), array('notify_new_comment', '1', 'BOOLEAN'),
    array('notify_new_user', '1', 'BOOLEAN'), array('version', OSCLASS_VERSION, 'STRING'),
    array('admin_theme', 'modern', 'STRING'),
) as $seed) {
    rm_seed($admin, $seed[0], $seed[1], $seed[2]);
}
osc_reset_preferences();
$adminId = seed_admin($admin);
$modId   = seed_admin($admin, 'mod', array('b_moderator' => 1));
test_sign_in_admin($adminId);

$main = array(
    'pageTitleen_US' => 'Shop', 'contactEmail' => 'owner@example.test', 'language' => 'en_US',
    'admin_language' => 'en_US', 'currency' => 'USD', 'timezone' => 'UTC', 'weekStart' => '0',
    'dateFormat' => 'F j, Y', 'timeFormat' => 'g:i a',
    'admin_review_mail' => 'each', 'admin_review_mail_max' => '10',
);

harness_section('General draws the block');
$run = rm_drive('CAdminSettingsMain', '');
$html = $run['drawn'];
check('the group is titled', str_contains($html, 'Admin e-mail'));
foreach (array('Each time', 'One summary per hour', 'Most e-mails per hour, per kind', 'A new comment is posted',
    'When a new user is registered', 'Held messages and reported conversations') as $label) {
    check('it shows "' . $label . '"', str_contains($html, $label));
}
check('the mode starts on each time', (bool) preg_match('/name="admin_review_mail"[^>]*value="each"[^>]*checked/', $html));
check('the number starts at 10', (bool) preg_match('/name="admin_review_mail_max"[^>]*value="10"/', $html));
check('the new switches start ticked', (bool) preg_match('/name="notify_review_listings"[^>]*value="1"[^>]*checked/', $html));
rm_seed($admin, 'notify_review_listings', '0', 'BOOLEAN');
osc_reset_preferences();
$html = rm_drive('CAdminSettingsMain', '')['drawn'];
check('a stored zero shows unticked', !preg_match('/name="notify_review_listings"[^>]*value="1"[^>]*checked/', $html));

harness_section('General saves it');
$run = rm_drive('CAdminSettingsMain', 'update', array(
    'admin_review_mail' => 'hourly', 'admin_review_mail_max' => '25',
    'notify_new_item' => '1', 'notify_review_messages' => '1',
) + $main);
pin('the save is reported', array('ok:General settings have been updated'), $run['flashes']);
pin('the mode is stored', 'hourly', rm_pref($admin, 'admin_review_mail'));
pin('and the number', '25', rm_pref($admin, 'admin_review_mail_max'));
pin('a ticked switch stores 1', '1', rm_pref($admin, 'notify_review_messages'));
pin('an unticked one stores 0', array('0', '0', '0'), array(
    rm_pref($admin, 'notify_new_comment'), rm_pref($admin, 'notify_new_user'), rm_pref($admin, 'notify_review_listings')));

$run = rm_drive('CAdminSettingsMain', 'update', array('admin_review_mail' => 'daily') + $main);
check('a bad mode is refused', $run['flashes'] !== array() && str_starts_with($run['flashes'][0], 'warning:'));
pin('and the stored mode stays', 'hourly', rm_pref($admin, 'admin_review_mail'));
rm_drive('CAdminSettingsMain', 'update', array('admin_review_mail_max' => '-5') + $main);
pin('-5 clamps to 0', '0', rm_pref($admin, 'admin_review_mail_max'));
rm_drive('CAdminSettingsMain', 'update', array('admin_review_mail_max' => '5000') + $main);
pin('5000 clamps to 1000', '1000', rm_pref($admin, 'admin_review_mail_max'));
osc_reset_preferences();
rm_drive('CAdminSettingsMain', 'update', array('notify_new_item' => '1', 'notify_new_comment' => '1', 'notify_new_user' => '1') + $main);
osc_reset_preferences();
pin('the helpers read the saved values', array(true, true, true), array(osc_notify_new_item(), osc_notify_new_comment(), osc_notify_new_user()));

harness_section('the old screens no longer save them');
foreach (array('notify_new_item', 'notify_new_comment', 'notify_new_user') as $name) {
    rm_seed($admin, $name, '1', 'BOOLEAN');
}
osc_reset_preferences();
rm_drive('CAdminItems', 'settings_post', array('items_wait_time' => '30', 'max_chars_per_title' => '80', 'max_chars_per_description' => '4000', 'notify_new_item' => '1'));
rm_drive('CAdminSettingsComments', 'comments_post', array('comments_per_page' => '10'));
rm_drive('CAdminUsers', 'settings_post', array('username_blacklist' => 'root'));
pin('saving Listings, Comments and Users leaves all three on', array('1', '1', '1'), array(
    rm_pref($admin, 'notify_new_item'), rm_pref($admin, 'notify_new_comment'), rm_pref($admin, 'notify_new_user')));
foreach (array('CAdminItems' => 'settings', 'CAdminSettingsComments' => 'comments', 'CAdminUsers' => 'settings') as $controller => $action) {
    $drawn = $controller === 'CAdminItems' ? rm_drive($controller, 'settings')['drawn']
        : ($controller === 'CAdminUsers' ? rm_drive($controller, 'settings')['drawn'] : rm_drive($controller, 'comments')['drawn']);
    check($controller . ' points to General', str_contains($drawn, 'Admin e-mails are set in') && str_contains($drawn, 'page=settings"'));
    check($controller . ' has no admin e-mail checkbox left', !preg_match('/name="notify_new_(item|comment|user)"/', $drawn));
}

harness_section('the API');
$api = new ExposedSettings();
check('comments_notify_admin reads notify_new_comment', $api->read()['comments_notify_admin'] === true);
$api->save(array('comments_notify_admin' => false));
pin('and writes it', '0', rm_pref($admin, 'notify_new_comment'));
$api->save(array('comments_notify_admin' => true));
pin('and writes it back', '1', rm_pref($admin, 'notify_new_comment'));

harness_section('role requests and plugin kinds');
// The screen is declared once per process, so each draw below starts from an empty registry.
$redeclare = static function (): void {
    $fresh = (new ReflectionClass(mindstellar\settings\SettingsPageRegistry::class))->newInstanceWithoutConstructor();
    mindstellar\container\Container::root()->set(mindstellar\settings\SettingsPageRegistry::class, static fn () => $fresh);
};
$redeclare();
role_kit_unload();
review_kit_unload();
$html = rm_drive('CAdminSettingsMain', '')['drawn'];
check('with no role there is no role switch and no help line', !str_contains($html, 'notify_review_roles') && !str_contains($html, 'Role requests are answered'));
role_kit_load();
review_kit_load();
$redeclare();
$html = rm_drive('CAdminSettingsMain', '')['drawn'];
check('with a role registered the switch shows, ticked', (bool) preg_match('/name="notify_review_roles"[^>]*value="1"[^>]*checked/', $html));
check('with its help line', str_contains($html, 'A user asks for a role') && str_contains($html, 'Role requests are answered in Users'));
check('the plugin kind has a switch, named with its source', str_contains($html, 'Kit thing') && str_contains($html, '(Kit plugin)'));
$plugin = static function () use ($admin): ?string {
    $row = $admin->query("SELECT s_value FROM " . DB_TABLE_PREFIX . "t_preference WHERE s_section = 'kit' AND s_name = 'notify_thing'")->fetch_row();

    return $row === null ? null : (string) $row[0];
};
rm_drive('CAdminSettingsMain', 'update', array('notify_review_roles' => '1', 'review_mail_kit_thing' => '1') + $main);
pin('the plugin kind\'s switch saves to the plugin\'s own preference', '1', $plugin());
pin('and the role switch to the core one', '1', rm_pref($admin, 'notify_review_roles'));
rm_drive('CAdminSettingsMain', 'update', array('notify_review_roles' => '1') + $main);
pin('unticking the plugin switch stores 0', '0', $plugin());
rm_drive('CAdminSettingsMain', 'update', array('review_mail_kit_other' => '1', 'notify_other' => '1') + $main);
$nobody = $admin->query("SELECT COUNT(*) FROM " . DB_TABLE_PREFIX . "t_preference WHERE s_name IN ('review_mail_kit_other', 'notify_other')")->fetch_row();
pin('a posted switch for a kind nobody registered stores nothing', 0, (int) $nobody[0]);
role_kit_unload();
review_kit_unload();
$redeclare();

harness_section('a moderator');
test_sign_in_admin($modId, true);
rm_seed($admin, 'admin_review_mail', 'each');
osc_reset_preferences();
test_admin_request(static fn () => (new CAdminSettingsMain())->doModel(), 'settings', 'update', array('admin_review_mail' => 'off') + $main);
pin('cannot save General', 'each', rm_pref($admin, 'admin_review_mail'));

exit(harness_result());
