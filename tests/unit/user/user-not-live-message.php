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
 * Pins the message the contact form gives for an e-mail whose account is not verified or is
 * disabled: it says what to do and does not read like a ban.  DB-free.
 * Usage: php tests/unit/user/user-not-live-message.php
 */

require_once __DIR__ . '/../../../oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\user\UserStore;

if (!function_exists('_m')) {
    function _m($s)
    {
        return $s;
    }
}

$unverified = UserStore::notLiveMessage(array('b_active' => 0, 'b_enabled' => 1));
$disabled   = UserStore::notLiveMessage(array('b_active' => 1, 'b_enabled' => 0));
$both       = UserStore::notLiveMessage(array('b_active' => 0, 'b_enabled' => 0));

check('unverified account says to verify', stripos($unverified, 'not verified') !== false);
check('disabled account says it is disabled', stripos($disabled, 'disabled') !== false);
check('a disabled account wins over unverified', $both === $disabled);
check('neither reads like a ban', stripos($unverified . $disabled, 'not allowed') === false);

exit(harness_result());
