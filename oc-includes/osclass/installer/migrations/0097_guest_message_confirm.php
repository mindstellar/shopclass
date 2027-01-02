<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\database\Connection;
use mindstellar\migration\MigrationInterface;

/**
 * Add the guest_message_confirm preference, on, so guests keep confirming their e-mail. A saved
 * value is left alone, so it can run again.
 *
 * @title Guest message confirmation switch
 */
return new class () implements MigrationInterface {
    /** @throws \mindstellar\database\DbException */
    public function up(Connection $conn): void
    {
        $conn->execute(
            'INSERT IGNORE INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', 'guest_message_confirm', '1', 'BOOLEAN')"
        );
    }
};
