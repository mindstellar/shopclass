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
 * The page title of the Messages, Conversation and API access account pages. DB-free.
 * Usage: php tests/unit/user/account-titles.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

osc_set_preference('pageTitle', 'Site');

harness_section('Account page titles');
foreach (
    [
        'messages inbox'      => [['page' => 'messages'], 'Messages - Site'],
        'a conversation'      => [['page' => 'messages', 'id' => '4'], 'Conversation - Site'],
        'API access'          => [['page' => 'user', 'action' => 'api_access'], 'API access - Site'],
        'API access, posted'  => [['page' => 'user', 'action' => 'api_access_post'], 'API access - Site'],
    ] as $label => [$query, $title]
) {
    test_visit($query);
    pin($label, $title, meta_title());
}

exit(harness_result());

/* file end: ./tests/unit/user/account-titles.php */
