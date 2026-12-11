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
 * Add the e-mail template that tells the admins a member's edit waits for their approval. Found by
 * name, never by id; every enabled locale without a text gets the English one, so a re-run adds only what is missing.
 *
 * @title Edited listing mail to the admin
 */
return new class () implements MigrationInterface {
    /**
     * @param Connection $conn
     *
     * @throws \mindstellar\database\DbException
     */
    public function up(Connection $conn): void
    {
        $name = 'email_admin_edited_item';
        $id   = $conn->scalar('SELECT pk_i_id FROM ' . DB_TABLE_PREFIX . 't_pages WHERE s_internal_name = ?', [$name]);
        if ($id === null || $id === false) {
            $id = $conn->insertGetId(
                'INSERT INTO ' . DB_TABLE_PREFIX . 't_pages (s_internal_name, b_indelible, dt_pub_date) VALUES (?, 1, NOW())',
                [$name]
            );
        }
        $title = '{WEB_TITLE} - A listing was edited and waits for your approval';
        $text  = '<p>Dear {WEB_TITLE} admin,</p><p>A listing at {WEB_LINK} was edited. It stays hidden until you approve the changes.</p>'
            . '<p>Listing details:</p><p>Contact name: {USER_NAME}<br />Contact email: {USER_EMAIL}</p><p>Title: {ITEM_TITLE}</p>'
            . '<p>{ITEM_DESCRIPTION}</p><p>Url: {ITEM_URL}</p>'
            . '<p>You can review and approve this listing here: {EDIT_LINK}</p><p>Regards,</p><p>{WEB_LINK}</p>';
        $conn->execute(
            'INSERT IGNORE INTO ' . DB_TABLE_PREFIX . 't_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text)'
            . " SELECT ?, pk_c_code, ?, ? FROM " . DB_TABLE_PREFIX . "t_locale WHERE b_enabled = 1 OR pk_c_code = 'en_US'",
            [(int) $id, $title, $text]
        );
        // Fingerprint of the English text, so a language pack imported later replaces it; must match Page::emailTextHash.
        $conn->execute(
            'INSERT IGNORE INTO ' . DB_TABLE_PREFIX . 't_key_value (s_group, s_key, s_value, dt_created)'
            . " SELECT ?, CONCAT(?, ':', pk_c_code), ?, NOW() FROM " . DB_TABLE_PREFIX . "t_locale WHERE b_enabled = 1 OR pk_c_code = 'en_US'",
            ['email_template_hash', (int) $id, json_encode(hash('sha256', $title . "\0" . $text))]
        );
    }
};
