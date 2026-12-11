<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\database\Connection;
use mindstellar\migration\MigrationInterface;

/**
 * Guest checkout stays off on an updated site until the owner turns it on; a new install has it on
 * from basic_data.sql. A stored value is kept, so it is safe to run again.
 *
 * @title Guest checkout setting
 */
return new class () implements MigrationInterface {
    /** @throws \mindstellar\database\DbException */
    public function up(Connection $conn): void
    {
        $conn->execute(
            'INSERT IGNORE INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', 'billing_guest_checkout', '0', 'BOOLEAN')"
        );
    }
};
