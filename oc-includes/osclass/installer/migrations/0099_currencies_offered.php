<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\cache\CacheGroup;
use mindstellar\database\Connection;
use mindstellar\migration\MigrationInterface;

/**
 * Switch every currency on for sellers, so the post form lists the same currencies after the
 * update as before it. An empty fees currency read as USD and now means the site's, so it is
 * stored as USD. Safe to run again.
 *
 * @title Offer every currency to sellers
 */
return new class () implements MigrationInterface {
    /** @throws \mindstellar\database\DbException */
    public function up(Connection $conn): void
    {
        $conn->execute('UPDATE ' . DB_TABLE_PREFIX . 't_currency SET b_enabled = 1 WHERE b_enabled = 0');
        $conn->execute(
            'INSERT INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', 'billing_currency', 'USD', 'STRING')"
            . " ON DUPLICATE KEY UPDATE s_value = IF(TRIM(s_value) = '', 'USD', s_value)"
        );
        CacheGroup::invalidate('currency');
    }
};
