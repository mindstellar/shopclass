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
 * A real 7.1.11 site, with migration 0101 applied and its admin mail edited by hand, takes every
 * later migration. The edited texts stay, the new mails and settings arrive, the review counts
 * work, and running the migrations again changes nothing.
 *
 * Usage:  php tests/models/install/review-queue-upgrade.php   (standalone, own scratch database)
 *         php tests/run-models.php review-queue-upgrade        (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/role-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\admin\review\ReviewQueue;
use mindstellar\database\Connection;
use mindstellar\migration\MigrationRunner;
use mindstellar\moderation\ListingApproval;

$admin = api_admin_boot('osc_models_review_queue_upgrade');
$p     = DB_TABLE_PREFIX;
$fix   = ABS_PATH . 'tests/fixtures/upgrade-7.1.11/';

harness_section('a 7.1.11 site');
$admin->query('SET FOREIGN_KEY_CHECKS = 0');
foreach ($admin->query('SHOW TABLES')->fetch_all() as [$table]) {
    $admin->query("DROP TABLE `$table`");
}
$admin->query('SET FOREIGN_KEY_CHECKS = 0');
$sub = array('/*TABLE_PREFIX*/' => $p, '/*OSCLASS_VERSION*/' => '7.1.11');
$struct = preg_replace('#/\*(?:[^*]*(?:\*(?!/))*)*\*/#', '', strtr(file_get_contents($fix . 'struct.sql'), $sub));
$failed = array();
foreach (explode(';', $struct) as $q) {
    if (trim($q) !== '' && !$admin->query($q)) {
        $failed[] = $admin->error;
    }
}
pin('the 7.1.11 tables are built', array(), $failed);
seed_locale($admin);
$data = strtr(file_get_contents($fix . 'basic_data.sql') . file_get_contents($fix . 'pages.sql'), $sub);
if ((string) getenv('OSC_TEST_SITE_MODE') !== '') {
    $data = str_replace(",('osclass', 'site_mode', 'classifieds', 'STRING')", '', $data);
}
check('7.1.11 data runs', $admin->multi_query($data));
while ($admin->more_results() && $admin->next_result()) {
    // drain
}
scratchdb_site_mode($admin);
foreach (json_decode(file_get_contents($fix . 'mail.json'), true)['template'] as $t) {
    $stmt = $admin->prepare("INSERT INTO {$p}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) SELECT pk_i_id, 'en_US', ?, ? FROM {$p}t_pages WHERE s_internal_name = ?");
    $stmt->bind_param('sss', $t['s_title'], $t['s_description'], $t['s_internal_name']);
    $stmt->execute();
}
$conn   = Connection::getInstance();
$runner = MigrationRunner::forCore();
$runner->ensureLedger();
$later = array();
foreach ($runner->pending() as $name) {
    if ($name <= '0101_admin_edited_item_mail.php') {
        $admin->query("INSERT INTO {$p}t_migration (s_migration, dt_applied) VALUES ('" . $admin->real_escape_string($name) . "', NOW())");
    } else {
        $later[] = $name;
    }
}
check('0101 is the last migration 7.1.11 has', in_array('0102_admin_review_mail.php', $later, true) && $later !== array());
pin('7.1.11 has no review settings', 0, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_preference WHERE s_name IN ('admin_review_mail','notify_review_listings','notify_review_messages','notify_review_roles')")->fetch_row()[0]);
pin('7.1.11 has the edited-listing mail', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_pages WHERE s_internal_name = 'email_admin_edited_item'")->fetch_row()[0]);

$texts = static function (string $name) use ($admin, $p): ?array {
    $row = $admin->query("SELECT d.s_title, d.s_text FROM {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id WHERE g.s_internal_name = '$name' AND d.fk_c_locale_code = 'en_US'")->fetch_row();

    return $row === null ? null : array_values($row);
};
$mine = array('My new listing title', '<p>My own words</p>');
foreach (array('email_admin_new_item', 'email_admin_edited_item') as $name) {
    $admin->query("UPDATE {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id SET d.s_title = '$mine[0]', d.s_text = '$mine[1]' WHERE g.s_internal_name = '$name'");
}
foreach (array('email_admin_review_item', 'email_role_approved') as $name) {
    $admin->query("INSERT INTO {$p}t_pages (s_internal_name, b_indelible, dt_pub_date) VALUES ('$name', 1, NOW())");
    $admin->query("INSERT INTO {$p}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES ({$admin->insert_id}, 'en_US', '$mine[0]', '$mine[1]')");
}
$admin->query("INSERT INTO {$p}t_pages (s_internal_name, b_indelible, dt_pub_date) VALUES ('email_role_refused', 0, NOW())");
$clashId = $admin->insert_id;
$cat  = seed_category($admin, 'Cars');
$off  = seed_category($admin, 'Closed', null, 'en_US', 0);
$sue  = seed_user($admin, 'sue', 'sue@example.test');
$bob  = seed_user($admin, 'bob', 'bob@example.test', 1, 0);
$cal  = seed_user($admin, 'cal', 'cal@example.test', 0, 1);
$held = seed_item($admin, $cat, $sue, 'Waiting car', 10, 1, 0);
ListingApproval::await($held);
$ofBob   = seed_item($admin, $cat, $bob, 'Bob blocked', 10, 1, 0);
$ofCal   = seed_item($admin, $cat, $cal, 'Cal inactive', 10, 1, 0);
$ofSue   = seed_item($admin, $cat, $sue, 'Sue off, no mark', 10, 1, 0);
$marked  = seed_item($admin, $cat, $bob, 'Bob already held', 10, 1, 0);
ListingApproval::await($marked);
$ofClosed = seed_item($admin, $off, $bob, 'Bob closed category', 10, 1, 0);

harness_section('the upgrade');
$result = $runner->run();
check('every later migration succeeds', $result['ok'], (string) ($result['failed'] . ' ' . $result['error']));
pin('it ran exactly the migrations after 0101', $later, $result['applied']);
pin('an upgrade leaves the listing type unset', 0, (int) $admin->query(
    "SELECT COUNT(*) FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'listing_type_default'"
)->fetch_row()[0]);
osc_reset_preferences();
scratchdb_forget_cache();

$review = array('email_admin_review_summary');
pin('an edited new-listing mail is kept', $mine, $texts('email_admin_new_item'));
pin('an edited edited-listing mail is kept', $mine, $texts('email_admin_edited_item'));
foreach ($review as $name) {
    pin("$name has the bundled text", array_values(Page::bundledEmailTemplates()[$name]), $texts($name));
}
$hashKeys = static function (string $name) use ($admin, $p): array {
    $keys = array();
    foreach ($admin->query("SELECT k.s_key FROM {$p}t_key_value k JOIN {$p}t_pages g ON k.s_key LIKE CONCAT(g.pk_i_id, ':%') WHERE k.s_group = 'email_template_hash' AND g.s_internal_name = '$name' ORDER BY k.s_key") as $r) {
        $keys[] = $r['s_key'];
    }

    return $keys;
};
foreach (array('email_admin_review_item', 'email_role_approved') as $name) {
    pin("an edited $name is kept", $mine, $texts($name));
    pin("an edited $name is not recorded as the bundled text", array(), $hashKeys($name));
}
pin('an untouched email_admin_review_summary is recorded as the bundled text', true, $hashKeys('email_admin_review_summary') !== array());
pin('a page that takes the role-refused name is left alone', array(1, 0, null), array(
    (int) $admin->query("SELECT COUNT(*) FROM {$p}t_pages WHERE s_internal_name = 'email_role_refused'")->fetch_row()[0],
    (int) $admin->query("SELECT b_indelible FROM {$p}t_pages WHERE pk_i_id = $clashId")->fetch_row()[0],
    $texts('email_role_refused'),
));
pin('the clashing page gets no bundled-text record', array(), $hashKeys('email_role_refused'));
$prefs = static function () use ($admin, $p): array {
    $out = array();
    foreach ($admin->query("SELECT s_name, s_value FROM {$p}t_preference WHERE s_name IN ('admin_review_mail','admin_review_mail_max','notify_new_item','notify_new_comment','notify_new_user','notify_review_listings','notify_review_messages','notify_review_roles') ORDER BY s_name") as $r) {
        $out[$r['s_name']] = $r['s_value'];
    }

    return $out;
};
$wanted = array(
    'admin_review_mail'      => 'each',
    'admin_review_mail_max'  => '10',
    'notify_new_comment'     => '1',
    'notify_new_item'        => '1',
    'notify_new_user'        => '1',
    'notify_review_listings' => '0',
    'notify_review_messages' => '0',
    'notify_review_roles'    => '0',
);
pin('the old mails stay on, the new kinds start off', $wanted, $prefs());
pin('the roles table is there', 1, (int) $admin->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}t_user_role'")->fetch_row()[0]);

$counts = (new ReviewQueue())->counts();
pin('both held listings are counted', 2, $counts['listing.held'] ?? null);
$state = static function (int $id) use ($admin, $p): ?string {
    $row = $admin->query("SELECT s_value FROM {$p}t_key_value WHERE s_group = 'account.blocked_listing' AND s_key = '$id'")->fetch_row();

    return $row === null ? null : (string) $row[0];
};
pin('a held listing of a blocked owner is remembered', (string) $bob, $state($ofBob));
pin('a held listing of an inactive owner is remembered', (string) $cal, $state($ofCal));
pin('a held listing of an active owner is not', null, $state($ofSue));
pin('a listing already marked held is not remembered again', null, $state($marked));
pin('a listing in a disabled category is skipped', null, $state($ofClosed));
$indexes = static function (string $table) use ($admin, $p): array {
    $out = array();
    foreach ($admin->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}$table' ORDER BY INDEX_NAME") as $r) {
        $out[] = $r['INDEX_NAME'];
    }

    return $out;
};
$roleIdx = $indexes('t_user_role');
pin('the role request indexes exist', array(true, true), array(in_array('idx_request_date', $roleIdx, true), in_array('idx_role_request_date', $roleIdx, true)));
pin('the pack name column exists', 1, (int) $admin->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$p}t_location_name' AND COLUMN_NAME = 's_pack_name'")->fetch_row()[0]);
pin('the place indexes exist', array(true, true), array(
    in_array('idx_locale_places', $indexes('t_location_name'), true),
    in_array('idx_country_name', $indexes('t_city'), true),
));
role_kit_load();
$admin->query("INSERT INTO {$p}t_user_role (fk_i_user_id, s_role, s_state, dt_date) VALUES ($sue, 'teacher', 'asked', NOW())");
$withRole = (new ReviewQueue())->counts();
pin('a role request is counted from the migrated roles table', 1, $withRole['role.request'] ?? null);
check('every kind has a number', $counts !== array() && count(array_filter($counts, 'is_int')) === count($counts));

harness_section('running them again');
$snapshot = static function () use ($admin, $p): array {
    $out = array();
    foreach (array('t_pages' => 'pk_i_id', 't_pages_description' => 'fk_i_pages_id, fk_c_locale_code', 't_preference' => 's_section, s_name', 't_key_value' => 's_group, s_key') as $table => $order) {
        $out[$table] = $admin->query("SELECT * FROM {$p}$table ORDER BY $order")->fetch_all(MYSQLI_ASSOC);
    }
    $out['t_user_role'] = $admin->query("SELECT * FROM {$p}t_user_role")->fetch_all(MYSQLI_ASSOC);

    return $out;
};
$before = $snapshot();
$again  = $runner->run();
pin('nothing is left to run', array(), $again['applied']);
foreach ($later as $name) {
    (require ABS_PATH . 'oc-includes/osclass/installer/migrations/' . $name)->up($conn);
}
$after = $snapshot();
foreach ($before as $table => $rows) {
    pin("$table is unchanged by a second run", $rows, $after[$table]);
}
pin('the edited text is still kept', $mine, $texts('email_admin_new_item'));

$admin->query("UPDATE {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id SET d.s_title = '$mine[0]', d.s_text = '$mine[1]' WHERE g.s_internal_name = 'email_admin_review_summary'");
$admin->query("DELETE k FROM {$p}t_key_value k JOIN {$p}t_pages g ON k.s_key LIKE CONCAT(g.pk_i_id, ':%') WHERE k.s_group = 'email_template_hash' AND g.s_internal_name = 'email_admin_review_summary'");
foreach ($later as $name) {
    (require ABS_PATH . 'oc-includes/osclass/installer/migrations/' . $name)->up($conn);
}
pin('a template edited after the upgrade keeps its text', $mine, $texts('email_admin_review_summary'));
pin('its removed bundled-text record is not added back', array(), $hashKeys('email_admin_review_summary'));

exit(harness_result());
