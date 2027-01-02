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
 * Every change to the languages drops the remembered language list: the Languages screen's
 * actions, posted to the real controller, and the two OSCLocale methods a plugin can call.
 *
 * Usage:  php tests/models/language/locale-cache-actions.php
 *         php tests/run-models.php locale-cache-actions
 */

// The runner has OC_ADMIN already, and starts this file in a process of its own.
defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
ob_start();
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = api_admin_boot('osc_models_locale_cache_actions');
$p     = DB_TABLE_PREFIX;
foreach (array('en_US' => 'English', 'de_DE' => 'Deutsch', 'fr_FR' => 'Français') as $code => $name) {
    seed_locale($admin, $code, $name);
    @mkdir(osc_translations_path() . $code, 0777, true);
}
Preference::getInstance()->replace('version', OSCLASS_VERSION);
Preference::getInstance()->replace('admin_theme', 'modern');
require_once __DIR__ . '/../../lib/admin-shell.php';
test_sign_in_admin(api_admin_seed_admin($admin, 'boss'));

$flushes = 0;
osc_add_hook('invalidate_locale_cache', static function () use (&$flushes): void {
    $flushes++;
});

/** Post one action to the Languages screen; how often the list was dropped. */
$post = static function (string $action, array $post = array()) use (&$flushes): int {
    osc_settings_locales();
    $flushes = 0;
    test_admin_request(static fn () => (new class () extends CAdminLanguages {
        use StopsAtRedirect;
    })->doModel(), 'languages', $action, $post);

    return $flushes;
};

harness_section('the Languages screen');
foreach (array('disable_selected', 'enable_selected', 'disable_bo_selected', 'enable_bo_selected') as $action) {
    check("'$action' drops the remembered language list", $post($action, array('id' => array('de_DE'))) > 0);
}
check("'edit_post' drops it", $post('edit_post', array(
    'pk_c_code' => 'de_DE', 's_name' => 'Deutsch (DE)', 's_short_name' => 'Deutsch', 's_description' => 'Deutsch', 's_direction' => 'ltr',
    's_currency_format' => '{NUMBER} {CURRENCY}', 's_dec_point' => ',', 'i_num_dec' => '2', 's_thousands_sep' => '.', 's_date_format' => 'd.m.Y',
    'b_enabled' => '1', 'b_enabled_bo' => '1',
)) > 0);
pin('...after it saved the change', 'Deutsch (DE)', $admin->query("SELECT s_name FROM {$p}t_locale WHERE pk_c_code = 'de_DE'")->fetch_row()[0]);
check("'delete' drops it", $post('delete', array('id' => array('fr_FR'))) > 0);
pin('...after it removed the language', '0', $admin->query("SELECT COUNT(*) FROM {$p}t_locale WHERE pk_c_code = 'fr_FR'")->fetch_row()[0]);
$zip = tempnam(sys_get_temp_dir(), 'lang');
file_put_contents($zip, 'not a zip');
$_FILES = array('package' => array('name' => 'lang.zip', 'type' => 'application/zip', 'tmp_name' => $zip, 'error' => 0, 'size' => 9));
check("'add_post' drops it", $post('add_post') > 0);
$_FILES = array();
@unlink($zip);

harness_section('the model');
$flushes = 0;
OSCLocale::getInstance()->insertLocaleInfo(array(
    'locale_code' => 'it_IT', 'name' => 'Italiano', 'short_name' => 'Italiano', 'description' => 'Italiano', 'version' => '1.0',
    'author_name' => 'Mindstellar', 'author_url' => 'https://example.test', 'currency_format' => '{NUMBER} {CURRENCY}',
    'date_format' => 'd/m/Y', 'stop_words' => '', 'direction' => 'ltr',
));
check('OSCLocale::insertLocaleInfo() drops it', $flushes > 0);
$flushes = 0;
OSCLocale::getInstance()->deleteLocale('it_IT');
check('OSCLocale::deleteLocale() drops it', $flushes > 0);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
