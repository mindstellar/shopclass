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
use mindstellar\site\SiteMode;

/**
 * An updated classifieds site prints no listing node until the owner picks a type; a shop and a
 * new install read as "product". A stored value is kept, so it is safe to run again.
 *
 * @title Listing type default
 */
return new class () implements MigrationInterface {
    /** @throws \mindstellar\database\DbException */
    public function up(Connection $conn): void
    {
        $p    = DB_TABLE_PREFIX;
        $mode = $conn->select("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = 'site_mode'");
        if (SiteMode::normalize((string) ($mode[0]['s_value'] ?? '')) === SiteMode::SHOP) {
            return;
        }
        $conn->execute(
            "INSERT IGNORE INTO {$p}t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', 'listing_type_default', 'none', 'STRING')"
        );
    }
};
