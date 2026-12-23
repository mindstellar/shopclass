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
 * The "Sign in as user" link in a listing row on the admin Listings screen: shown for a
 * listing with an owner account, not for a guest listing, and not to a moderator who cannot
 * open the Users page.
 * Usage: php tests/unit/listing/admin-items-login-as.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = api_admin_boot('osc_admin_items_loginas');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', null, 'en_US', 1, 30);
$tom = seed_user($admin, 'tom', 'tom@example.test');
$adminId = api_admin_seed_admin($admin, 'boss');
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'enabled_users' => '1', 'language' => 'en_US', 'currency' => 'USD', 'moderate_items' => '-1'] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

test_sign_in_admin($adminId);

/** The screen, with the admin signed in. */
final class LoginAsItemsScreen extends CAdminItems
{
    use StopsAtRedirect;

    /** The page is not drawn: its template declares a function, so it can be drawn once a process. */
    public function doView($view)
    {
    }
}

/** One request to the screen. */
function drive(string $action, array $query = array(), bool $token = true): array
{
    $sent = test_admin_request(static fn () => (new LoginAsItemsScreen())->doModel(), 'items', $action, array(), $query, $token);
    $GLOBALS['redirects'] = $sent['redirect'] === '' ? array() : array($sent['redirect']);

    return array('flashes' => $sent['messages'], 'aData' => __get('aData'), 'filterChips' => __get('filterChips'), 'statusUrls' => __get('statusUrls'));
}

$owned = seed_item($admin, $cat, $tom, 'Owned one');
$guest = seed_item($admin, $cat, null, 'Guest one');
$rowFor = static function (array $aData, int $id): string {
    foreach ($aData['aRows'] ?? array() as $r) {
        if (str_contains((string) ($r['bulkactions'] ?? ''), 'value="' . $id . '"')) {
            return implode(' ', array_map('strval', $r));
        }
    }

    return '';
};
$link = '#<a href="[^"]*\?page=users&amp;action=user_login&amp;id=' . $tom . '&amp;\w+=[^"]+" target="_blank">Sign in as user</a>#';

harness_section('administrator');
$all = drive('')['aData'];
check('an owned listing links to that user with a token', (bool) preg_match($link, $rowFor($all, $owned)));
check('a guest listing has no link', !str_contains($rowFor($all, $guest), 'user_login'));

harness_section('moderator');
test_sign_in_admin(api_admin_seed_admin($admin, 'helper', true), true);
$all = drive('')['aData'];
check('a moderator without Users access gets none', !str_contains($rowFor($all, $owned), 'user_login'));
osc_add_filter('moderator_access', static fn (array $pages): array => array_merge($pages, array('users')));
$all = drive('')['aData'];
check('with Users access added, the moderator gets it', (bool) preg_match($link, $rowFor($all, $owned)));
check('...and still none on a guest listing', !str_contains($rowFor($all, $guest), 'user_login'));

exit(harness_result());
