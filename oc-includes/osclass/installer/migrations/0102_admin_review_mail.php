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
 * Add the two admin review e-mail templates and the settings that choose how the admin hears about
 * review items. Templates are found by name and added per enabled locale only where missing; saved
 * settings and edited texts are left alone, so it can run again.
 *
 * @title Admin review e-mails
 */
return new class () implements MigrationInterface {
    /**
     * @param Connection $conn
     *
     * @throws \mindstellar\database\DbException
     */
    public function up(Connection $conn): void
    {
        $p = DB_TABLE_PREFIX;
        foreach (array(
            'email_admin_review_item' => array(
                '{WEB_TITLE} - {REVIEW_KIND}',
                '<p>Dear {WEB_TITLE} admin,</p><p>{REVIEW_KIND}: {REVIEW_TEXT}</p><p>Open it here: {REVIEW_LINK}</p><p>Regards,</p><p>{WEB_LINK}</p>',
            ),
            'email_admin_review_summary' => array(
                '{WEB_TITLE} - Waiting for your review: {REVIEW_COUNT}',
                '<p>Dear {WEB_TITLE} admin,</p><p>New since the last summary:</p>{REVIEW_LIST}<p>Waiting for you now:</p>{REVIEW_COUNTS}<p>Regards,</p><p>{WEB_LINK}</p>',
            ),
        ) as $name => [$title, $text]) {
            $id = $conn->scalar('SELECT pk_i_id FROM ' . $p . 't_pages WHERE s_internal_name = ?', [$name]);
            if ($id === null || $id === false) {
                $id = $conn->insertGetId(
                    'INSERT INTO ' . $p . 't_pages (s_internal_name, b_indelible, dt_pub_date) VALUES (?, 1, NOW())',
                    [$name]
                );
            }
            $conn->execute(
                'INSERT IGNORE INTO ' . $p . 't_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text)'
                . ' SELECT ?, pk_c_code, ?, ? FROM ' . $p . "t_locale WHERE b_enabled = 1 OR pk_c_code = 'en_US'",
                [(int) $id, $title, $text]
            );
            // Fingerprint of the English text, so a language pack imported later replaces it; must match Page::emailTextHash.
            // Only where the stored text is still that text, so an admin's edit is never recorded as shipped.
            $conn->execute(
                'INSERT IGNORE INTO ' . $p . 't_key_value (s_group, s_key, s_value, dt_created)'
                . " SELECT ?, CONCAT(?, ':', fk_c_locale_code), ?, NOW() FROM " . $p . 't_pages_description'
                . ' WHERE fk_i_pages_id = ? AND s_title = ? AND s_text = ?',
                ['email_template_hash', (int) $id, json_encode(hash('sha256', $title . "\0" . $text)), (int) $id, $title, $text]
            );
        }

        // Upgraded sites keep today's behaviour: the old three mails stay on, the new kinds start off.
        $conn->execute(
            'INSERT IGNORE INTO ' . $p . "t_preference (s_section, s_name, s_value, e_type) VALUES
                ('osclass', 'admin_review_mail', 'each', 'STRING'),
                ('osclass', 'admin_review_mail_max', '10', 'INTEGER'),
                ('osclass', 'notify_review_listings', '0', 'BOOLEAN'),
                ('osclass', 'notify_review_messages', '0', 'BOOLEAN')"
        );
    }
};
