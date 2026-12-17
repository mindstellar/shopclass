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
 * The site default listing type on Listing Settings: a select of the registered types that
 * saves the `listing_type_default` preference, plugin types included; the owner's switches for
 * share tags, JSON-LD and contact details; and the update default for existing sites.
 *
 * DB-backed.  Usage: php tests/unit/admin/listing-type-settings.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\admin\form\ItemSettingsScreen;
use mindstellar\database\Connection;
use mindstellar\seo\event\ListingTypesCollecting;
use mindstellar\seo\ListingTypeMap;
use mindstellar\seo\ListingTypes;
use mindstellar\seo\PageGraph;
use mindstellar\settings\SettingsPageRegistry;

$admin = scratchdb_session('osc_listing_type_settings');
seed_locale($admin, 'en_US', 'English');
seed_currency($admin, 'USD', 'US Dollar');
foreach ([['language', 'en_US'], ['currency', 'USD'], ['admin_language', 'en_US'], ['admin_theme', 'modern'], ['version', OSCLASS_VERSION]] as [$k, $v]) {
    $admin->query('REPLACE INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', '$k', '$v', 'STRING')");
}
osc_reset_preferences();
test_sign_in_admin(seed_admin($admin));

osc_add_hook('seo_listing_types', static function (ListingTypesCollecting $event): void {
    $event->add('course', 'Course', static fn () => ['@type' => 'Course']);
});
ListingTypes::forget();

/** The screen, declared afresh. */
$screen = static function (): array {
    $registry = SettingsPageRegistry::getInstance();
    $entries  = new ReflectionProperty($registry, 'entries');
    $all      = $entries->getValue($registry);
    unset($all[ItemSettingsScreen::PAGE_ID]);
    $entries->setValue($registry, $all);

    ItemSettingsScreen::register();

    return $registry->fields(ItemSettingsScreen::PAGE_ID);
};
$save = static function (array $extra): void {
    test_admin_request(
        static fn () => (new CAdminItems())->doModel(),
        'items',
        'settings_post',
        $extra + ['items_wait_time' => '0', 'moderate_items' => '', 'max_chars_per_title' => '80', 'max_chars_per_description' => '4000']
    );
    osc_reset_preferences();
};

harness_section('The select');
$fields = $screen();
check('the screen has a listing_type_default select', ($fields['listing_type_default']['type'] ?? '') === 'select');
check('it offers the core types', isset($fields['listing_type_default']['options']['sports_activity_location'], $fields['listing_type_default']['options']['none']));
check('a plugin type shows in it', ($fields['listing_type_default']['options']['course'] ?? '') === 'Course');
pin('nothing saved reads as product', 'product', ListingTypeMap::load()->siteDefault(ListingTypes::forRequest()->options()));

harness_section('Saving');
$save(['listing_type_default' => 'place']);
pin('the default is saved', 'place', osc_get_preference(ListingTypeMap::DEFAULT_PREFERENCE));
$save(['listing_type_default' => 'course']);
pin('a plugin type can be the default', 'course', osc_get_preference(ListingTypeMap::DEFAULT_PREFERENCE));
$save(['listing_type_default' => 'bogus']);
pin('an unknown value does not stick', 'product', osc_get_preference(ListingTypeMap::DEFAULT_PREFERENCE));

harness_section('The switches');
$save(['listing_type_default' => 'place']);
pin('unticked share tags and JSON-LD are stored off', ['0', '0'], [osc_get_preference(PageGraph::SOCIAL_PREFERENCE), osc_get_preference(PageGraph::JSONLD_PREFERENCE)]);
$save(['listing_type_default' => 'place', PageGraph::SOCIAL_PREFERENCE => '1', PageGraph::JSONLD_PREFERENCE => '1', PageGraph::CONTACT_PREFERENCE => '1']);
pin('ticked, all three are on', ['1', '1', '1'], [osc_get_preference(PageGraph::SOCIAL_PREFERENCE), osc_get_preference(PageGraph::JSONLD_PREFERENCE), osc_get_preference(PageGraph::CONTACT_PREFERENCE)]);
$fields = $screen();
pin('never saved, share tags and JSON-LD read as on and contact as off', [true, true, false], [
    (bool) ($fields[PageGraph::SOCIAL_PREFERENCE]['default'] ?? false),
    (bool) ($fields[PageGraph::JSONLD_PREFERENCE]['default'] ?? false),
    (bool) ($fields[PageGraph::CONTACT_PREFERENCE]['default'] ?? false),
]);

harness_section('An updated site');
$p      = DB_TABLE_PREFIX;
$mig    = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0110_listing_type_default.php';
$stored = static fn (): ?string => $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'listing_type_default'")->fetch_row()[0] ?? null;
$admin->query("DELETE FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name IN ('listing_type_default', 'site_mode')");
$mig->up(Connection::getInstance());
pin('a classifieds site gets none', 'none', $stored());
$admin->query("UPDATE {$p}t_preference SET s_value = 'place' WHERE s_section = 'osclass' AND s_name = 'listing_type_default'");
$mig->up(Connection::getInstance());
pin('a saved choice is kept', 'place', $stored());
$admin->query("DELETE FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'listing_type_default'");
$admin->query("INSERT INTO {$p}t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', 'site_mode', 'shop', 'STRING')");
$mig->up(Connection::getInstance());
pin('a shop keeps product: nothing is stored', null, $stored());

exit(harness_result());
