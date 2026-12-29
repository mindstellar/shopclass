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
 * The English mail templates ship twice: installer/mail.json (core's fallback) and the en_US
 * language pack. Both copies must stay the same.
 *
 * DB-free.  Usage: php tests/unit/mail/mail-templates-copy.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require_once __DIR__ . '/../../lib/harness.php';

$installer = (string) @file_get_contents(ABS_PATH . 'oc-includes/osclass/installer/mail.json');
check('the installer mail.json has content', $installer !== '');
check(
    'oc-content/languages/en_US/mail.json matches oc-includes/osclass/installer/mail.json',
    $installer === @file_get_contents(ABS_PATH . 'oc-content/languages/en_US/mail.json')
);

exit(harness_result());
