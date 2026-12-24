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
 * The languages screen and URL prefixes: enabling gives a prefix, disabling keeps it, the edit
 * form renames it (refusing duplicates and clashes), and a new default swaps prefixes.
 *
 * DB-backed.  Usage: php tests/unit/admin/admin-language-prefixes.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = scratchdb_session(scratchdb_name('osc_admin_language_prefixes'));
seed_locale($admin);
seed_locale($admin, 'es_ES', 'Spanish');
seed_locale($admin, 'en_GB', 'English UK');
foreach (array('version' => OSCLASS_VERSION, 'language' => 'en_US', 'rewrite_search_url' => 'search', 'language_prefixes' => '') as $name => $value) {
    osc_set_preference($name, $value);
}
test_sign_in_admin(seed_admin($admin, 'ada'));
$_SESSION = $_SESSION ?? array();

/** One request to the languages screen. */
$send = static fn (string $action, array $post = array(), bool $token = true): array => test_admin_request(
    static fn () => (new CAdminLanguages())->doModel(),
    'languages',
    $action,
    $post,
    token: $token
);
$prefix = static fn (string $code): ?string => mindstellar\language\LanguagePrefixes::load()->prefixFor($code);
$edit   = static fn (string $code, string $prefix): array => $send('edit_post', array(
    'pk_c_code' => $code, 's_name' => 'N', 's_short_name' => 'N', 's_description' => 'D', 's_direction' => 'ltr',
    's_currency_format' => '{NUMBER}', 'i_num_dec' => '2', 's_dec_point' => '.', 's_thousands_sep' => ',',
    's_date_format' => 'd/m/Y', 'b_enabled' => '1', 'b_enabled_bo' => '1', 's_prefix' => $prefix,
));

harness_section('enable gives a prefix');
$send('disable_selected', array('id' => array('es_ES', 'en_GB')));
pin('off, none yet', array(null, null), array($prefix('es_ES'), $prefix('en_GB')));
$send('enable_selected', array('id' => array('es_ES')));
pin('es_ES takes its language part', 'es', $prefix('es_ES'));
$send('enable_selected', array('id' => array('en_GB')));
pin('en_GB shares a base with the default, so region form', 'en-gb', $prefix('en_GB'));
pin('the default has none', '', $prefix('en_US'));

harness_section('disable keeps it');
$send('disable_selected', array('id' => array('es_ES')));
pin('kept', 'es', $prefix('es_ES'));
$send('enable_selected', array('id' => array('es_ES')));
pin('same prefix after enabling again', 'es', $prefix('es_ES'));

harness_section('edit renames');
$r = $edit('es_ES', 'sp');
pin('saved', 'sp', $prefix('es_ES'));
pin('the old one is kept for redirects', 'es_ES', mindstellar\language\LanguagePrefixes::load()->formerCodeFor('es'));
$r = $edit('en_GB', 'sp');
pin('a prefix another language uses is refused', 'en-gb', $prefix('en_GB'));
pin('and the screen says so', true, str_contains(implode(' ', $r['messages']), 'already used by another language'));
pin('it goes back to the form', true, str_contains($r['redirect'], 'action=edit&id=en_GB'));
$r = $edit('en_GB', 'es');
pin('an old prefix is refused', 'en-gb', $prefix('en_GB'));
$r = $edit('en_GB', 'search');
pin('a route name is refused', 'en-gb', $prefix('en_GB'));
$r = $edit('en_GB', 'Not Valid');
pin('a bad shape is refused', 'en-gb', $prefix('en_GB'));
$r = $edit('en_US', 'xx');
pin('the default gets none', '', $prefix('en_US'));
pin('and the form is saved without an error', array(false, true), array(str_contains($r['redirect'], 'action=edit'), str_contains(implode(' ', $r['messages']), 'has been updated')));
$r = $edit('zz_ZZ', 'zz');
pin('a language that is not installed gets no prefix', false, isset(mindstellar\language\LanguagePrefixes::load()->all()['zz_ZZ']));

harness_section('the token is still needed');
$r = $edit('es_ES', 'zz');
pin('baseline', 'zz', $prefix('es_ES'));
$r = $send('edit_post', array('pk_c_code' => 'es_ES', 's_prefix' => 'qq'), false);
pin('no token, no change', 'zz', $prefix('es_ES'));

harness_section('a new default swaps prefixes');
$_GET = array('page' => 'languages', 'action' => 'make_default', 'id' => 'es_ES') + test_csrf_fields();
$_POST = array();
$_REQUEST = $_GET;
$_SERVER['REQUEST_METHOD'] = 'GET';
Params::init();
test_request(static fn () => (new CAdminLanguages())->doModel());
pin('es_ES is the default', 'es_ES', osc_language());
pin('and has none', '', $prefix('es_ES'));
pin('its old prefix redirects', 'es_ES', mindstellar\language\LanguagePrefixes::load()->formerCodeFor('zz'));
pin('en_US now has one', 'en-us', $prefix('en_US'));
pin('en_GB is untouched', 'en-gb', $prefix('en_GB'));

harness_section('the list');
pin('a prefix is shown', '<code>en-gb</code>', CAdminLanguages::prefixCell('en-gb'));
pin('the default says so', true, str_contains(CAdminLanguages::prefixCell(''), 'No prefix'));
pin('a language without one shows a dash', true, str_contains(CAdminLanguages::prefixCell(null), '&mdash;'));

harness_section('a language editor with sections');
osc_set_preference('admin_theme', 'modern');
osc_reset_preferences();
require_once __DIR__ . '/../../lib/admin-shell.php';
AdminThemes::getInstance()->declare(['features' => ['language-sections']]);
$editor = test_admin_request(static fn () => (new CAdminLanguages())->doModel(), 'languages', 'edit', query: ['id' => 'en_GB']);
$form = test_html_xpath($editor['html']);
$sections = "//form[@name='language_form']//section";
pin('the existing prefix remains editable', 1.0, $form->evaluate("count({$sections}[1]//input[@name='s_prefix' and @value='en-gb' and not(@disabled or @readonly)])"));
pin('date formatting has its own group', 1.0, $form->evaluate("count({$sections}[2]//input[@name='s_date_format'])"));
foreach (['b_enabled', 'b_enabled_bo'] as $name) {
    pin("$name stays in availability", 1.0, $form->evaluate("count({$sections}[3]//input[@type='checkbox' and @name='$name' and not(@disabled)])"));
}

exit(harness_result());
