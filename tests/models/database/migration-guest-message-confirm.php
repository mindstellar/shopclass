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
 * Migration 0097 adds the guest message confirmation switch as on, once, and keeps a saved off.
 * Usage: php tests/models/database/migration-guest-message-confirm.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\database\Connection;

$admin = api_admin_boot('osc_models_migration_guest_message_confirm');
$conn  = Connection::getInstance();
$mig   = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0097_guest_message_confirm.php';
$count = static fn (): int => (int) $admin->query(
    'SELECT COUNT(*) c FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_section = 'osclass' AND s_name = 'guest_message_confirm'"
)->fetch_assoc()['c'];
$value = static function () use ($admin): string {
    $row = $admin->query(
        'SELECT s_value FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_section = 'osclass' AND s_name = 'guest_message_confirm'"
    )->fetch_assoc();

    return (string) ($row['s_value'] ?? '');
};

harness_section('guest message confirmation row');

$admin->query('DELETE FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_section = 'osclass' AND s_name = 'guest_message_confirm'");
$mig->up($conn);
pin('the row is added', 1, $count());
pin('and is on', '1', $value());
$mig->up($conn);
pin('a second run adds nothing', 1, $count());
$admin->query('UPDATE ' . DB_TABLE_PREFIX . "t_preference SET s_value = '0' WHERE s_section = 'osclass' AND s_name = 'guest_message_confirm'");
$mig->up($conn);
pin('and keeps a saved off', '0', $value());

exit(harness_result());
