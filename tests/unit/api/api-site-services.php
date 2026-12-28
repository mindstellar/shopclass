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
 * The API, API key and webhook services of the site live in the one site-wide container.
 * Usage: php tests/unit/api/api-site-services.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\api\ApiServices;
use mindstellar\apikey\ApiAccess;
use mindstellar\container\Container;
use mindstellar\webhook\WebhookServices;

$sites = array(ApiAccess::class, WebhookServices::class, ApiServices::class);
$first = array();
foreach ($sites as $site) {
    $first[$site] = $site::site();
    check("$site::site() is the container's object", Container::root()->get($site) === $first[$site]);
}
check('the API uses the same keys and sign-ins as core', ApiServices::site()->access() === ApiAccess::site());
Container::root()->rebuild();
foreach ($sites as $site) {
    check("one rebuild() renews $site", $site::site() !== $first[$site]);
}
check('and the API still shares them with core', ApiServices::site()->access() === ApiAccess::site());

exit(harness_result());
