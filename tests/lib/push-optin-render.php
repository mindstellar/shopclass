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
 * Renders gui/account/parts/push-optin.php with the real helpers, for user 7 on a site at
 * https://example.test/sub/ whose push key comes from the key store in memory. Loads boot.php.
 */

defined('WEB_PATH') || define('WEB_PATH', 'https://example.test/sub/');
defined('REL_WEB_URL') || define('REL_WEB_URL', '/sub/');

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/fake-key-value.php';

test_sign_in_user(array('pk_i_id' => '7'));
osc_set_preference('pageTitle', 'Shop & Co');
osc_set_preference('enabled_users', '1');
osc_set_preference('enabled_messaging', '1');

/** The site's push key, as the browser gets it. */
function push_test_key(): string
{
    osc_set_preference('enabled_push', '1');

    return osc_push_public_key();
}

/** The same key as the bytes the browser's subscribe call gets. */
function push_test_key_bytes(): array
{
    return array_values(unpack('C*', (string) base64_decode(strtr(push_test_key(), '-_', '+/'), true)));
}

function push_optin_render(bool $enabled, bool $hasKey = true): string
{
    osc_set_preference('enabled_push', $enabled ? '1' : '0');
    osc_reset_preferences();
    // The key store cannot make a key: the site has none.
    mindstellar\container\Container::root()->set(mindstellar\push\Vapid::class, static function () use ($hasKey) {
        if (!$hasKey) {
            throw new RuntimeException('no key');
        }

        return new mindstellar\push\Vapid(new mindstellar\model\KeyValue(), new mindstellar\utility\SystemClock());
    });
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/account/parts/push-optin.php';

    return (string) ob_get_clean();
}
