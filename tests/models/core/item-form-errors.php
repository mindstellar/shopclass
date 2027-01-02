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
 * The listing page's share and contact forms, sent wrong: each goes back to its form with a
 * message per wrong field and one flash line, through osc_keep_form().
 *
 * Usage:  php tests/models/core/item-form-errors.php
 *         php tests/run-models.php item-form-errors
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

// A controller redirect exits once an earlier file swapped the shared session or defined IS_AJAX.
if (api_admin_isolated(__FILE__)) {
    return;
}

$admin = scratchdb_session('osc_models_item_form_errors');
seed_locale($admin);
seed_country($admin);
seed_currency($admin);
$item = seed_item($admin, seed_category($admin, 'Bikes'), seed_user($admin, 'sam', 'sam@example.test'), 'Bike');
foreach (array('enable_send_friend' => '1', 'reg_user_can_contact' => '0', 'reg_user_can_send_friend' => '0', 'enabled_messaging' => '0') as $key => $value) {
    Preference::getInstance()->replace($key, $value);
}
scratchdb_forget_cache();
osc_reset_preferences();

/** Posts $action for the listing with these fields: the field messages kept and the flash lines. */
$send = static function (string $action, array $fields) use ($item): array {
    Session::getInstance()->_dropKeepForm();
    $res = test_public_request(static fn () => (new class () extends CWebItem {
        use StopsAtRedirect;
    })->doModel(), array('page' => 'item', 'action' => $action), $fields + array('id' => (string) $item));

    return array(array_keys(osc_form_errors()), $res['messages'] !== array(), $res['redirect'] !== '');
};

harness_section('send to a friend');
pin('empty fields come back marked, with a flash line', array(array('/yourName', '/yourEmail', '/friendName', '/friendEmail'), true, true), $send('send_friend_post', array()));

harness_section('contact the seller');
pin('empty fields come back marked, with a flash line', array(array('/yourName', '/yourEmail', '/message'), true, true), $send('contact_post', array()));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
