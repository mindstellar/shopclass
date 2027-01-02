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
 * A new install has the two role request mails and the admin switch on; migration 0105 gives an upgraded
 * site the mails with the switch off, keeps edited texts and saved switches, and can run again.
 *
 * Usage:  php tests/models/install/role-mail-migration.php   (standalone, own scratch database)
 *         php tests/run-models.php role-mail-migration        (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\database\Connection;
use mindstellar\mail\CoreEmails;

$admin = api_admin_boot('osc_models_review_role_mail_migration');
$p     = DB_TABLE_PREFIX;
$names = ['email_role_approved', 'email_role_refused'];

$switch = static function () use ($admin, $p): ?string {
    $row = $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'notify_review_roles'")->fetch_row();

    return $row[0] ?? null;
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
    check("$name is bundled", isset(Page::bundledEmailTemplates()[$name]));
    pin("$name has its text", array_values(Page::bundledEmailTemplates()[$name]), $texts($name));
    $id = (int) $admin->query("SELECT pk_i_id FROM {$p}t_pages WHERE s_internal_name = '$name'")->fetch_row()[0];
    check("$name has its fingerprint", $admin->query("SELECT 1 FROM {$p}t_key_value WHERE s_group = 'email_template_hash' AND s_key = '$id:en_US'")->fetch_row() !== null);
}
pin('the switch is on', '1', $switch());

harness_section('an upgraded 7.1 site');
$admin->query("DELETE FROM {$p}t_preference WHERE s_name = 'notify_review_roles'");
$admin->query("DELETE d FROM {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id WHERE g.s_internal_name IN ('" . implode("','", $names) . "')");
$admin->query("DELETE FROM {$p}t_pages WHERE s_internal_name IN ('" . implode("','", $names) . "')");
$admin->query("DELETE FROM {$p}t_key_value WHERE s_group = 'email_template_hash'");
seed_locale($admin, 'fr_FR', 'French');
$admin->query("UPDATE {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id SET d.s_text = 'My own words' WHERE g.s_internal_name = 'email_admin_new_item'");
$mig  = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0105_role_request_mails.php';
$conn = Connection::getInstance();

harness_section('a page already uses the second template name');
$admin->query("INSERT INTO {$p}t_pages (s_internal_name, b_indelible, dt_pub_date) VALUES ('email_role_refused', 0, NOW())");
$page = $admin->insert_id;
$admin->query("INSERT INTO {$p}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES ($page, 'en_US', 'My page', 'Keep this')");
$log = tempnam(sys_get_temp_dir(), 'role-mail-');
$previous = ini_set('error_log', $log);
try {
    $mig->up($conn);
    $warning = (string) file_get_contents($log);
} finally {
    ini_set('error_log', (string) $previous);
    unlink($log);
}
check('the warning identifies the page to rename', str_contains($warning, 'email_role_refused') && str_contains($warning, '#' . $page) && str_contains(strtolower($warning), 'rename'), $warning);
pin('the page keeps its text', ['My page', 'Keep this'], $texts('email_role_refused'));
pin('no template text is added to the page', 1, $count('email_role_refused'));
pin('the other template is installed in both languages', 2, $count('email_role_approved'));
pin('the ordinary page has no mail fingerprint', 0, (int) $conn->scalar("SELECT COUNT(*) FROM {$p}t_key_value WHERE s_group = 'email_template_hash' AND s_key LIKE '$page:%'"));
pin('the switch is installed', '0', $switch());
pin('mail uses bundled text while the name is taken', Page::bundledEmailTemplates()['email_role_refused'] + ['locale' => 'en_US'], CoreEmails::template('email_role_refused', 'fr_FR'));

harness_section('retry after renaming the page');
$admin->query("UPDATE {$p}t_pages SET s_internal_name = 'my_page' WHERE pk_i_id = $page");
$mig->up($conn);
pin('a retry preserves the renamed page', ['My page', 'Keep this'], $texts('my_page'));
pin('an edited text elsewhere is kept', 'My own words', $texts('email_admin_new_item')[1] ?? null);
foreach ($names as $name) {
    pin("$name is stored once per enabled language", 2, $count($name));
    pin("$name is the text a new install gets", array_values(Page::bundledEmailTemplates()[$name]), $texts($name));
    pin("$name is also there in the second language", array_values(Page::bundledEmailTemplates()[$name]), $texts($name, 'fr_FR'));
    $id   = (int) $admin->query("SELECT pk_i_id FROM {$p}t_pages WHERE s_internal_name = '$name'")->fetch_row()[0];
    $want = json_encode(Page::emailTextHash(...array_values(Page::bundledEmailTemplates()[$name])));
    $row  = $admin->query("SELECT s_value FROM {$p}t_key_value WHERE s_group = 'email_template_hash' AND s_key = '$id:en_US'")->fetch_row();
    pin("$name has its fingerprint", $want, $row[0] ?? null);
}
pin('the switch starts off', '0', $switch());

harness_section('a second run, and saved settings');
$admin->query("UPDATE {$p}t_preference SET s_value = '1' WHERE s_name = 'notify_review_roles'");
$admin->query("UPDATE {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id SET d.s_title = 'Edited title' WHERE g.s_internal_name = 'email_role_approved' AND d.fk_c_locale_code = 'en_US'");
$mig->up($conn);
foreach ($names as $name) {
    pin("$name is not added twice", 2, $count($name));
    pin("$name has one page row", 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_pages WHERE s_internal_name = '$name'")->fetch_row()[0]);
}
pin('a saved switch is not overwritten', '1', $switch());
pin('an edited template is kept', 'Edited title', $texts('email_role_approved')[0] ?? null);

$id = (int) $admin->query("SELECT pk_i_id FROM {$p}t_pages WHERE s_internal_name = 'email_role_approved'")->fetch_row()[0];
$admin->query("DELETE FROM {$p}t_key_value WHERE s_group = 'email_template_hash' AND s_key LIKE '$id:%'");
$mig->up($conn);
$hashed = array_column($admin->query("SELECT s_key FROM {$p}t_key_value WHERE s_group = 'email_template_hash' AND s_key LIKE '$id:%' ORDER BY s_key")->fetch_all(), 0);
pin('a rerun fingerprints only the unedited text', [$id . ':fr_FR'], $hashed);

exit(harness_result());
