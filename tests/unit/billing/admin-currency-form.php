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
 * The currencies screen's Decimals field: the add form prefills it from the code, a save
 * stores what was typed, a bad value is refused with a message, and the list shows it.
 *
 * Usage:  php tests/unit/billing/admin-currency-form.php
 * Env:    DRIFT_DB_HOST DRIFT_DB_PORT DRIFT_DB_USER DRIFT_DB_PASS
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-billing.php';

$admin = admin_billing_site('osc_admin_currency_form');

/** One request to the currencies screen; $token false leaves the CSRF token out. */
function currencies(array $fields = array(), array $query = array(), bool $token = true): array
{
    $_GET  = $query + array('page' => 'settings', 'action' => 'currencies');
    $_POST = $fields + ($fields !== array() && $token ? test_csrf_fields() : array());
    Params::init();
    View::getInstance()->_erase('aCurrency');

    return test_request(static function (): void {
        $screen = new class () extends CAdminSettingsCurrencies {
            use StopsAtRedirect;

            /** The form view declares functions, so one process can draw it only once. */
            public function doView($file)
            {
                static $drawn = array();
                if (!isset($drawn[$file])) {
                    $drawn[$file] = true;
                    parent::doView($file);
                }
            }
        };
        $screen->doModel();
    }) + array('currency' => View::getInstance()->_get('aCurrency'));
}

function decimals_of(mysqli $admin, string $code): ?int
{
    $res = $admin->query('SELECT i_decimals FROM ' . DB_TABLE_PREFIX . "t_currency WHERE pk_c_code = '" . $admin->real_escape_string($code) . "'");
    $row = $res ? $res->fetch_assoc() : null;

    return $row ? (int) $row['i_decimals'] : null;
}

function decimals_box(string $html): ?string
{
    return preg_match('/<input type="number"[^>]*name="i_decimals"[^>]*value="([^"]*)"/', $html, $m)
        || preg_match('/<input type="number"[^>]*value="([^"]*)"[^>]*name="i_decimals"/', $html, $m) ? $m[1] : null;
}

harness_section('the add form prefills Decimals from the code');

$r = currencies(array(), array('type' => 'add', 'code' => 'JPY'));
pin('JPY is prefilled with 0', '0', decimals_box($r['html']));
$r = currencies(array(), array('type' => 'add', 'code' => 'KWD'));
pin('KWD is prefilled with 3', 3, $r['currency']['i_decimals']);
$r = currencies(array(), array('type' => 'add'));
pin('no code gives the usual 2', 2, $r['currency']['i_decimals']);

harness_section('a save stores the decimals that were typed');

$r = currencies(array('type' => 'add_post', 'pk_c_code' => 'JPY', 's_name' => 'Yen', 's_description' => '¥', 'i_decimals' => '0'));
pin('JPY added with 0', 0, decimals_of($admin, 'JPY'));
$r = currencies(array('type' => 'add_post', 'pk_c_code' => 'CHF', 's_name' => 'Franc', 's_description' => 'Fr'));
pin('an empty box falls back to the code default (2)', 2, decimals_of($admin, 'CHF'));
$r = currencies(array('type' => 'add_post', 'pk_c_code' => 'KWD', 's_name' => 'Dinar', 's_description' => 'KD'));
pin('an empty box on KWD gives 3', 3, decimals_of($admin, 'KWD'));
$r = currencies(array('type' => 'edit_post', 'pk_c_code' => 'CHF', 's_name' => 'Franc', 's_description' => 'Fr', 'i_decimals' => '3'));
pin('editing to 3 stores 3', 3, decimals_of($admin, 'CHF'));
$r = currencies(array('type' => 'edit_post', 'pk_c_code' => 'CHF', 's_name' => 'Franc', 's_description' => 'Fr', 'i_decimals' => '1'), array(), false);
pin('a save without a CSRF token is refused', array(3, array('error:Probable invalid request.')), array(decimals_of($admin, 'CHF'), $r['messages']));

harness_section('a bad value is refused with a message');

$r = currencies(array('type' => 'edit_post', 'pk_c_code' => 'CHF', 's_name' => 'Franc', 's_description' => 'Fr', 'i_decimals' => '9'));
pin('9 on edit leaves the stored 3', 3, decimals_of($admin, 'CHF'));
pin('9 on edit says why', array('error:Decimals must be between 0 and 4.'), $r['messages']);
$r = currencies(array('type' => 'add_post', 'pk_c_code' => 'SEK', 's_name' => 'Krona', 's_description' => 'kr', 'i_decimals' => '9'));
pin('9 on add stores nothing', null, decimals_of($admin, 'SEK'));
pin('9 on add says why', array('error:Decimals must be between 0 and 4.'), $r['messages']);

harness_section('the edit form and the list show it');

$r = currencies(array(), array('type' => 'edit', 'code' => 'CHF'));
pin('edit carries the stored 3', 3, (int) $r['currency']['i_decimals']);
$r = currencies();
check('the list has a Decimals column', str_contains($r['html'], '<th scope="col" class="col-numeric">Decimals</th>'));
check('and the JPY row shows 0', (bool) preg_match('/data-col-name="Decimals"[^>]*>\s*0\s*</', $r['html']), $r['html']);

exit(harness_result());
