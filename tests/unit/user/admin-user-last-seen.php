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
 * The user editor's "Last seen" line in Modern, for a user with a date and no address on record.
 * Usage: php tests/unit/user/admin-user-last-seen.php
 */

define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

$db = api_admin_boot('osc_admin_user_last_seen');
seed_locale($db);
osc_set_preference('version', OSCLASS_VERSION);
$id = seed_user($db);
test_sign_in_admin(api_admin_seed_admin($db, 'owner'));
$db->query('UPDATE ' . DB_TABLE_PREFIX . "t_user SET dt_access_date = '2026-05-04 10:00:00', s_access_ip = '' WHERE pk_i_id = $id");

$page = test_admin_request(static fn () => (new CAdminUsers())->doModel(), 'users', 'edit', [], ['id' => $id])['html'];
$seen = test_html_xpath($page)->evaluate("normalize-space(//dt[.='Last seen']/following-sibling::dd)");
check('it shows the date', str_contains($seen, '2026'), $seen);
check('and no "from" with nothing after it', !str_contains($seen, 'from'), $seen);

exit(harness_result());
