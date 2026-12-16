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
use mindstellar\language\LanguagePrefixes;
use mindstellar\migration\MigrationInterface;
use mindstellar\routing\ReservedSlugs;

/**
 * Give each enabled web language its URL prefix. A prefix already stored is never changed.
 *
 * @title Seed language URL prefixes
 */
return new class () implements MigrationInterface {
    public function up(Connection $conn): void
    {
        $p       = DB_TABLE_PREFIX;
        $prefs   = $conn->select("SELECT s_name, s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name IN ('language', 'language_prefixes')");
        $values  = array_column($prefs, 's_value', 's_name');
        $default = (string) ($values['language'] ?? 'en_US');
        $raw     = (string) ($values['language_prefixes'] ?? '');
        $stored  = json_decode($raw, true);
        if ($raw !== '' && !is_array($stored)) {
            error_log('Migration 0109: language_prefixes is not a JSON map, left as it is.');

            return;
        }

        $codes   = array_column($conn->select("SELECT pk_c_code FROM {$p}t_locale WHERE b_enabled = 1 ORDER BY pk_c_code"), 'pk_c_code');
        $enabled = array_values(array_unique(array_merge([$default], $codes)));

        // Checks fixed names, core routes, categories and pages; plugins may not be loaded here,
        // so System info checks plugin routes again once they are.
        $prefixes = new LanguagePrefixes($stored ?? [], $default, ReservedSlugs::prefixClash(...));
        $prefixes->seed($enabled);
        $json = $prefixes->toJson();
        if ($json === $raw) {
            return;
        }

        $conn->execute(
            "INSERT INTO {$p}t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', 'language_prefixes', ?, 'STRING')"
            . ' ON DUPLICATE KEY UPDATE s_value = VALUES(s_value)',
            [$json]
        );
    }
};
