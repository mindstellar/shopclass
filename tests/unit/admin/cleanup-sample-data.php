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
 * Tools, Cleanup offers to remove the installer's sample data while there is any, and not to a moderator.
 * Usage: php tests/unit/admin/cleanup-sample-data.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

use mindstellar\install\SampleData;

$admin = scratchdb_session('osc_admin_cleanup_sample');
seed_locale($admin);
seed_currency($admin);
foreach (array('language' => 'en_US', 'admin_language' => 'en_US', 'admin_theme' => 'modern', 'version' => OSCLASS_VERSION) as $name => $value) {
    osc_set_preference($name, $value);
}
$adminId = seed_admin($admin);
$modId   = seed_admin($admin, 'mod', array('b_moderator' => 1));
osc_add_filter('moderator_access', static fn (array $pages): array => array_merge($pages, array('tools')));

$offered = static function (int $id): array {
    test_sign_in_admin($id);
    $html = (string) (test_admin_request(static fn () => (new CAdminTools())->doModel(), 'tools', 'cleanup', array(), array())['html'] ?? '');

    return array(str_contains($html, 'cleanup-run-dialog'), str_contains($html, 'data-osc-dialog-open="#sample-remove-dialog"'), str_contains($html, 'value="remove_sample"'));
};
$remove = static function (int $id, bool $token = true): array {
    test_sign_in_admin($id);

    return test_admin_request(static fn () => (new CAdminItems())->doModel(), 'items', 'remove_sample', array(), array(), $token);
};
$sample = new SampleData();

harness_section('the offer');
pin('no sample data, no offer', array(true, false, false), $offered($adminId));
osc_kv_set(SampleData::GROUP, 'items', array(999999));
pin('sample data: a button and its question', array(true, true, true), $offered($adminId));
pin('a moderator let into Tools sees the page without it', array(true, false, false), $offered($modId));

harness_section('removing');
$remove($modId);
check('a moderator removes nothing', $sample->present());
$remove($adminId, false);
check('nor does a request without a token', $sample->present());
$done = $remove($adminId);
pin('the admin is told and is back on Cleanup', array(array('ok:The sample data has been removed'), true, false), array($done['messages'], str_contains($done['redirect'], 'page=tools&action=cleanup'), $sample->present()));
pin('the offer is gone', array(true, false, false), $offered($adminId));

exit(harness_result());
