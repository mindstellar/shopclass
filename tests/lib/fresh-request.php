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
 * A function that starts a new request in this process: with the hooks and services there are
 * now, and no setting, page value or request value of the one before. Load it after boot.php.
 */
function test_fresh_request(): Closure
{
    $site  = \mindstellar\container\Container::root();
    $hooks = new ReflectionProperty(Plugins::class, 'hooks');
    $core  = $hooks->getValue();

    return static function () use ($site, $hooks, $core): void {
        \mindstellar\container\Container::use($site);
        $site->rebuild();
        $hooks->setValue(null, $core);
        osc_reset_preferences();
        test_forget_settings();
        test_instance(View::class, null);
        \mindstellar\language\RequestLocale::reset();
        $_GET = $_POST = $_REQUEST = $_COOKIE = $_FILES = array();
        Params::init();
    };
}
