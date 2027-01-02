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
 * A new install has the two admin review mails and their settings; migration 0102 gives an
 * upgraded site the same, without touching edited texts or saved settings, and can run again.
 *
 * Usage:  php tests/models/install/review-mail-migration.php   (standalone, own scratch database)
 *         php tests/run-models.php review-mail-migration        (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\database\Connection;

$admin = api_admin_boot('osc_models_review_mail_migration');
$p     = DB_TABLE_PREFIX;
$names = ['email_admin_review_item', 'email_admin_review_summary'];
$keys  = ['admin_review_mail', 'admin_review_mail_max', 'notify_review_listings', 'notify_review_messages'];

$prefs = static function () use ($admin, $p, $keys): array {
    $out = [];
    foreach ($keys as $k) {
        $row     = $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = '$k'")->fetch_row();
        $out[$k] = $row[0] ?? null;
    }

    return $out;
};
$texts = static function (string $name, string $locale = 'en_US') use ($admin, $p): ?array {
    $row = $admin->query("SELECT d.s_title, d.s_text FROM {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id WHERE g.s_internal_name = '$name' AND d.fk_c_locale_code = '$locale'")->fetch_row();

    return $row === null ? null : array_values($row);
};
$count = static fn (string $name): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id WHERE g.s_internal_name = '$name'")->fetch_row()[0];

harness_section('a new install');
seed_locale($admin);
check('install SQL runs', $admin->multi_query(scratchdb_install_sql()));
while ($admin->more_results() && $admin->next_result()) {
    // drain
}
$bundled = [];
foreach (Page::bundledEmailTemplates() as $name => $row) {
    $bundled[] = ['s_internal_name' => $name, 's_title' => $row['s_title'], 's_description' => $row['s_text']];
}
Page::getInstance()->importEmailJsonTemplates(json_encode(['language' => 'en_US', 'template' => $bundled]));
foreach ($names as $name) {
    pin("$name has its text", array_values(Page::bundledEmailTemplates()[$name]), $texts($name));
}
pin('the new settings have the new-install values', ['admin_review_mail' => 'each', 'admin_review_mail_max' => '10', 'notify_review_listings' => '1', 'notify_review_messages' => '1'], $prefs());

harness_section('an upgraded 7.1 site');
$admin->query("DELETE FROM {$p}t_preference WHERE s_name IN ('" . implode("','", $keys) . "')");
$admin->query("DELETE d FROM {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id WHERE g.s_internal_name IN ('" . implode("','", $names) . "')");
$admin->query("DELETE FROM {$p}t_pages WHERE s_internal_name IN ('" . implode("','", $names) . "')");
$admin->query("DELETE FROM {$p}t_key_value WHERE s_group = 'email_template_hash'");
seed_locale($admin, 'fr_FR', 'French');
$admin->query("UPDATE {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id SET d.s_text = 'My own words' WHERE g.s_internal_name = 'email_admin_new_item'");
$mig  = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0102_admin_review_mail.php';
$conn = Connection::getInstance();
$mig->up($conn);
pin('an edited text is kept', 'My own words', $texts('email_admin_new_item')[1] ?? null);
foreach ($names as $name) {
    pin("$name is stored once per enabled language", 2, $count($name));
    pin("$name is the text a new install gets", array_values(Page::bundledEmailTemplates()[$name]), $texts($name));
    pin("$name is also there in the second language", array_values(Page::bundledEmailTemplates()[$name]), $texts($name, 'fr_FR'));
    $id   = (int) $admin->query("SELECT pk_i_id FROM {$p}t_pages WHERE s_internal_name = '$name'")->fetch_row()[0];
    $want = json_encode(Page::emailTextHash(...array_values(Page::bundledEmailTemplates()[$name])));
    $row  = $admin->query("SELECT s_value FROM {$p}t_key_value WHERE s_group = 'email_template_hash' AND s_key = '$id:en_US'")->fetch_row();
    pin("$name has its fingerprint", $want, $row[0] ?? null);
}
pin('the new kinds start off, the rest as before', ['admin_review_mail' => 'each', 'admin_review_mail_max' => '10', 'notify_review_listings' => '0', 'notify_review_messages' => '0'], $prefs());

harness_section('a second run, and saved settings');
$admin->query("UPDATE {$p}t_preference SET s_value = 'hourly' WHERE s_name = 'admin_review_mail'");
$admin->query("UPDATE {$p}t_preference SET s_value = '1' WHERE s_name = 'notify_review_messages'");
$admin->query("UPDATE {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id SET d.s_title = 'Edited title' WHERE g.s_internal_name = 'email_admin_review_item' AND d.fk_c_locale_code = 'en_US'");
$mig->up($conn);
foreach ($names as $name) {
    pin("$name is not added twice", 2, $count($name));
}
pin('a saved setting is not overwritten', ['admin_review_mail' => 'hourly', 'admin_review_mail_max' => '10', 'notify_review_listings' => '0', 'notify_review_messages' => '1'], $prefs());
pin('an edited new template is kept', 'Edited title', $texts('email_admin_review_item')[0] ?? null);
pin('the page rows are not duplicated', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_pages WHERE s_internal_name = 'email_admin_review_item'")->fetch_row()[0]);

$itemId = (int) $admin->query("SELECT pk_i_id FROM {$p}t_pages WHERE s_internal_name = 'email_admin_review_item'")->fetch_row()[0];
$admin->query("DELETE FROM {$p}t_key_value WHERE s_group = 'email_template_hash' AND s_key LIKE '$itemId:%'");
$mig->up($conn);
$hashed = array_column($admin->query("SELECT s_key FROM {$p}t_key_value WHERE s_group = 'email_template_hash' AND s_key LIKE '$itemId:%' ORDER BY s_key")->fetch_all(), 0);
pin('a rerun fingerprints only the unedited text', [$itemId . ':fr_FR'], $hashed);

exit(harness_result());
