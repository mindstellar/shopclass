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
 * The real admin billing screen on a scratch database, with an admin signed in and the
 * e-mails kept. Define OC_ADMIN as true and load boot.php first.
 */

require_once __DIR__ . '/scratchdb.php';
require_once __DIR__ . '/seeds.php';
require_once __DIR__ . '/stops-at-redirect.php';
require_once __DIR__ . '/admin-shell.php';
require_once __DIR__ . '/mail-recorder.php';

/** The screen, with the CSV download kept instead of sent. */
final class AdminBillingScreen extends CAdminBilling
{
    use StopsAtRedirect;

    public static string $csv = '';

    public static string $csvName = '';

    protected function sendCsv(string $csv, string $name): void
    {
        self::$csv     = $csv;
        self::$csvName = $name;
    }
}

/**
 * A scratch site with billing on and an admin signed in.
 *
 * @param string|null          $mode     classifieds or shop; null is the mode the tests run in
 * @param array<string,string> $settings more settings, or other values
 */
function admin_billing_site(string $scratch, ?string $mode = null, array $settings = []): mysqli
{
    $db = scratchdb_session($scratch);
    if ($mode !== null) {
        scratchdb_pin_site_mode($db, $mode);
    }
    seed_locale($db);
    seed_currency($db);
    $settings += [
        'version'          => OSCLASS_VERSION,
        'admin_theme'      => 'modern',
        'enabled_users'    => '1',
        'language'         => 'en_US',
        'currency'         => 'USD',
        'billing_enabled'  => '1',
        'billing_currency' => 'USD',
    ];
    foreach ($settings as $name => $value) {
        osc_set_preference($name, $value);
    }
    test_sign_in_admin(seed_admin($db, 'ada'));
    test_record_mail();

    return $db;
}

/**
 * One request to the screen; $token false leaves the CSRF token out.
 *
 * @return array{html:string, redirect:string, messages:list<string>}
 */
function drive(string $action, array $fields = [], array $query = [], bool $token = true, ?string $method = null): array
{
    return test_admin_request(static fn () => (new AdminBillingScreen())->doModel(), 'billing', $action, $fields, $query, $token, $method);
}

/* file end: ./tests/lib/admin-billing.php */
