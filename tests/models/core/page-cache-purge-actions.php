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
 * Each change a visitor sees asks for one page cache purge, with its reason: currencies,
 * languages, categories, widgets, pages, the maintenance settings and a failed or finished restore.
 *
 * Usage:  php tests/models/core/page-cache-purge-actions.php
 *         php tests/run-models.php page-cache-purge-actions
 */

// The runner has OC_ADMIN already, and starts this file in a process of its own.
defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\backup\BackupJobs;
use mindstellar\backup\BackupService;
use mindstellar\category\CategoryService;
use mindstellar\currency\CurrencyService;
use mindstellar\language\LanguageService;

$admin = api_admin_boot('osc_models_page_cache_purge_actions');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
seed_locale($admin, 'fr_FR', 'French');
seed_currency($admin);
foreach (array('version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => 'en_US', 'admin_language' => 'en_US') as $key => $value) {
    Preference::getInstance()->replace($key, $value);
}
scratchdb_forget_cache();
osc_reset_preferences();
require_once __DIR__ . '/../../lib/admin-shell.php';
osc_remove_hook('init_admin', '_osc_admin_toolbar_init');
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));
// Some actions write to the session, which must start before any output.
Session::getInstance()->session_start();

/** The reasons $run asked the page cache to be purged for. */
$purges = static function (callable $run): array {
    unset($GLOBALS['osc_page_cache_purge']);
    try {
        $run();
    } catch (TestRedirect $e) {
    }
    $reasons = $GLOBALS['osc_page_cache_purge'] ?? array();
    unset($GLOBALS['osc_page_cache_purge']);

    return $reasons;
};
/** One admin request to $page, as test_admin_request() sends it. */
$request = static function (string $page, string $controller, string $action, array $post = array()) use ($purges): array {
    return $purges(static function () use ($page, $controller, $action, $post): void {
        test_admin_request(static fn () => (new $controller())->doModel(), $page, $action, $post);
    });
};

harness_section('currencies');
$currencies = CurrencyService::make();
pin('adding one asks once', array('currency'), $purges(static fn () => $currencies->create('EUR', 'Euro', '€')));
pin('changing one asks once', array('currency'), $purges(static fn () => $currencies->update('EUR', 'Euro', 'EUR')));
pin('deleting one asks once', array('currency'), $purges(static fn () => $currencies->delete('EUR')));

harness_section('categories');
$category = CategoryService::make()->create(null, array('i_expiration_days' => 0, 'b_price_enabled' => 1), array('en_US' => array('s_name' => 'Bikes')));
pin('switching a category off asks once', array('category'), $purges(static fn () => CategoryService::make()->setEnabled($category, false, array('fk_i_parent_id' => null))));

harness_section('languages');
pin('saving a language asks once', array('language'), $request('languages', CAdminLanguages::class, 'edit_post', array(
    'pk_c_code' => 'fr_FR', 's_name' => 'French', 's_short_name' => 'French', 's_description' => 'French', 's_direction' => 'ltr',
    's_currency_format' => '{NUMBER} {CURRENCY}', 'i_num_dec' => '2', 's_dec_point' => ',', 's_thousands_sep' => ' ', 's_date_format' => 'd/m/Y', 'b_enabled' => '1', 'b_enabled_bo' => '1',
)));
pin('turning one off asks once', array('language'), $request('languages', CAdminLanguages::class, 'disable_selected', array('id' => array('fr_FR'))));
pin('turning one on asks once', array('language'), $request('languages', CAdminLanguages::class, 'enable_selected', array('id' => array('fr_FR'))));
pin('making one the default asks once', array('language'), $request('languages', CAdminLanguages::class, 'make_default', array('id' => 'fr_FR')));
Preference::getInstance()->replace('language', 'en_US');
scratchdb_forget_cache();
osc_reset_preferences();
pin('deleting one asks once', array('language'), $purges(static fn () => LanguageService::make()->delete('fr_FR', 'en_US')));

harness_section('pages');
pin('adding a page asks once', array('page'), $request('pages', CAdminPages::class, 'add_post', array(
    's_internal_name' => 'about', 'en_US#s_title' => 'About', 'en_US#s_text' => 'Hello',
)));

harness_section('maintenance');
pin('saving its settings asks once, as any settings save does too', array('settings', 'maintenance'), $request('tools', CAdminTools::class, 'maintenance', array('mode' => 'save', 'maintenance_message' => 'Back soon')));

harness_section('a failed restore');
file_put_contents(ABS_PATH . '.maintenance', OSC_MAINTENANCE_RESTORE_MARKER);
pin('reopening the site asks once', array('restore'), $purges(static fn () => BackupService::reopen()));

harness_section('a finished restore');
// tests/unit/backup/backup-jobs.php sees a finished restore job run this effect.
pin('its finish effect asks once', array('restore'), $purges(static fn () => (new ReflectionMethod(BackupJobs::class, 'effect'))->invoke(null, 'restored', array('source_created' => ''))));

harness_section('widgets');
// The theme offers two sections; the switch hides only a widget with a type.
osc_add_theme_support('widget_locations', array('header' => 'Header', 'footer' => 'Footer'));
$widget = static fn (): int => (int) $admin->query("SELECT MAX(pk_i_id) FROM {$p}t_widget")->fetch_row()[0];
pin('adding one asks once', array('widget'), $request('appearance', CAdminAppearance::class, 'add_widget_post', array('description' => 'Hello', 'location' => 'header', 'content' => 'Hi')));
pin('editing one asks once', array('widget'), $request('appearance', CAdminAppearance::class, 'edit_widget_post', array('id' => (string) $widget(), 'description' => 'Hello', 'content' => 'Hi there')));
pin('creating one in the builder asks once', array('widget'), $request('appearance', CAdminAppearance::class, 'widget_create_post', array('location' => 'header')));
pin('moving one asks once', array('widget'), $request('appearance', CAdminAppearance::class, 'widget_move_post', array('location' => 'footer', 'id' => (string) $widget(), 'ids' => array((string) $widget()))));
$admin->query("UPDATE {$p}t_widget SET s_type = 'text' WHERE pk_i_id = " . $widget());
pin('switching one off asks once', array('widget'), $request('appearance', CAdminAppearance::class, 'widget_toggle_post', array('id' => (string) $widget())));

// Reordering answers and ends the request with exit, so it goes last and is checked at shutdown.
register_shutdown_function(static function (): void {
    ob_end_clean();
    pin('reordering asks once', array('widget'), $GLOBALS['osc_page_cache_purge'] ?? array());
    exit(harness_result());
});
$request('appearance', CAdminAppearance::class, 'reorder_widgets_post', array('location' => 'header', 'ids' => array((string) $widget())));
