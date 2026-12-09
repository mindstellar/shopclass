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
 * Router for PHP's built-in server: runs the site's FrontController for one request, so a test can
 * read the status line, the Set-Cookie headers and the body. The page "acme" prints "[page]", and
 * "[stale-cookie]" when the request still carries a browsing cookie by then.
 * The body ends with "[cron-checked]" where auto-cron was asked after the page, and with "[end]"
 * when the front controller returned.
 *
 * After an API answer the body lists its steps: "[begin]", then "[maintenance]" or "[serve]" with
 * what the request carried at that point, "[nobody]" or "[signed-in]", and "[stale-cookie]" for a
 * browsing cookie. The last marker is what it carries at the end.
 *
 * Query: page=acme|api, maintenance=1 puts the site in maintenance, cron=1 turns auto-cron on.
 */

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/throttle-cache.php';

use mindstellar\routing\FrontController;

final class FrontRunPage
{
    public static function show(): void
    {
        echo '[page]', isset($_COOKIE['oc_admin_browsing']) ? '[stale-cookie]' : '';
    }
}

test_throttle_cache();
osc_set_preference('auto_cron', isset($_GET['cron']) ? '1' : '0');
// The full run has had its slot, so the page only asks for the jobs slot.
_osc_auto_cron_due('tick', 300);

osc_add_filter('page_routes', static fn (array $routes): array => $routes + ['acme' => ['handler' => FrontRunPage::class . '::show']]);

osc_set_preference('version', OSCLASS_VERSION);
if (isset($_GET['maintenance'])) {
    osc_set_preference(OSC_MAINTENANCE_PREF_LOCKOUT, '1', OSC_MAINTENANCE_PREF_SECTION);
    file_put_contents(ABS_PATH . '.maintenance', 'back soon');
}

// The REST API's own steps, each announced and followed by the real one.
$api   = (new ReflectionProperty(\mindstellar\apikey\ApiAccess::class, 'api'))->getValue();
$trail = [];
$state = static fn (): string => (array_intersect(array_keys($_COOKIE), \mindstellar\api\identity\WebIdentity::COOKIES) === [] ? '[nobody]' : '[signed-in]')
    . (isset($_COOKIE['oc_admin_browsing']) ? '[stale-cookie]' : '');
\mindstellar\apikey\ApiAccess::connect(
    static function () use ($api, $state, &$trail): void {
        $trail[] = '[serve]' . $state();
        $api['serve']();
    },
    static function () use ($api, &$trail): void {
        $trail[] = '[begin]';
        $api['begin']();
    },
    static function () use ($api, $state, &$trail): void {
        $trail[] = '[maintenance]' . $state();
        $api['maintenance']();
    },
    $api['call'] ?? null
);

// What the request still carries when the script ends, whichever way it ends.
register_shutdown_function(static function () use (&$trail): void {
    echo implode('', $trail);
    $left = array_intersect(array_keys($_COOKIE), \mindstellar\api\identity\WebIdentity::COOKIES);
    echo $left === [] ? '[nobody]' : '[signed-in]';
});

Params::init();
FrontController::run(false);
echo '[end]';
