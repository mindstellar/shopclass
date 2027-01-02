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
 * Add the two role request e-mail templates and the admin switch for role requests. Templates are found
 * by name and added per enabled locale only where missing; an edited text or a saved switch is left
 * alone, so it can run again.
 *
 * @title Role request e-mails
 */
return new class () implements MigrationInterface {
    /**
     * @param Connection $conn
     *
     * @throws \mindstellar\database\DbException
     */
    public function up(Connection $conn): void
    {
        $p         = DB_TABLE_PREFIX;
        $templates = array(
            'email_role_approved' => array(
                '{WEB_TITLE} - Your request was approved',
                '<p>Hi {USER_NAME},</p><p>Your request to be a <b>{ROLE}</b> on {WEB_TITLE} was approved.</p><p>You can start now: {ROLE_LINK}</p><p>Regards,</p><p>{WEB_LINK}</p>',
            ),
            'email_role_refused' => array(
                '{WEB_TITLE} - Your request was not approved',
                '<p>Hi {USER_NAME},</p><p>Your request to be a <b>{ROLE}</b> on {WEB_TITLE} was not approved.</p>{ROLE_ANSWER}<p>You can ask again from {ASK_AGAIN_DATE} in {ACCOUNT_LINK}.</p><p>Regards,</p><p>{WEB_LINK}</p>',
            ),
        );
        foreach ($templates as $name => [$title, $text]) {
            $page = $conn->selectOne(
                'SELECT pk_i_id, b_indelible FROM ' . $p . 't_pages WHERE s_internal_name = ? ORDER BY b_indelible LIMIT 1',
                [$name]
            );
            if ($page !== null && (int) $page['b_indelible'] !== 1) {
                error_log('Shopclass skipped the email template "' . $name . '". Rename page #'
                    . $page['pk_i_id'] . ' in Pages to free the internal name. Role mail will use the bundled text.');

                continue;
            }
            $id = $page['pk_i_id'] ?? null;
            if ($id === null) {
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

        // Upgraded sites keep today's behaviour: the new kind starts off.
        $conn->execute(
            'INSERT IGNORE INTO ' . $p . "t_preference (s_section, s_name, s_value, e_type) VALUES
                ('osclass', 'notify_review_roles', '0', 'BOOLEAN')"
        );
    }
};
