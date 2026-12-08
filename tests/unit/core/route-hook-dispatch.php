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
 * Pins ?page=route dispatch (CWebRoute). The route name comes from the request, so only a
 * route registered with osc_add_route_hook() may run its hook; any other name, cron_hourly
 * included, is a 404. The hook runs after `init`, so init-registered gateways exist.
 *
 * DB-free: dispatches page=route through the real page table, Plugins, Params, Rewrite and
 * CWebRoute; BaseModel is stood in by a class that fires `init` as the real constructor
 * does.  Usage: php tests/unit/core/route-hook-dispatch.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

// The 404 sends a status header, so nothing may go out before the test ends.
ob_start();

/** Thrown by the theme's 404 page, after which the product exits. */
class RouteTestNotFound extends Exception
{
}
mkdir(osc_themes_path() . osc_theme());
file_put_contents(osc_themes_path() . osc_theme() . '/404.php', '<?php throw new RouteTestNotFound();');
$_SERVER['HTTP_HOST'] = 'localhost';
Params::init();

// The page=route dispatch, through the same table index.php uses.
$dispatcher = new \mindstellar\routing\PageDispatcher(\mindstellar\routing\PageRoutes::web(), \mindstellar\routing\PageRoutes::WEB_FALLBACK);
pin('page=route runs CWebRoute', 'CWebRoute', $dispatcher->resolve('route', '', static fn (): bool => true));

// Routes as a plugin registers them: one hook route, one file route.
$rw = Rewrite::getInstance();
$rw->addRouteHook('demo-pay', 'demo/pay', 'demo/pay');
$rw->addRoute('demo-page', 'demo/page', 'demo/page', 'demo/page.php');

$fired = array();
$gatewayReady = false;
osc_add_hook('init', static function () use (&$gatewayReady) {
    $gatewayReady = true;
});
foreach (array('cron_hourly', 'demo-pay', 'demo-page') as $hook) {
    osc_add_hook($hook, static function () use (&$fired, &$gatewayReady, $hook) {
        $fired[] = array($hook, $gatewayReady);
    });
}

/**
 * Dispatch ?page=route&route=$name. Returns 'ran', '404' or the error class.
 *
 * @param string|array $name
 */
function dispatch_route($name): string
{
    global $fired, $gatewayReady, $dispatcher;
    $fired        = array();
    $gatewayReady = false;
    Params::setParam('page', 'route');
    Params::setParam('route', $name);
    try {
        $dispatcher->dispatch('route', '');
    } catch (RouteTestNotFound $e) {
        return '404';
    } catch (Throwable $e) {
        return get_class($e);
    }

    return 'ran';
}

/** The route hooks that fired, each with whether init had run first. */
function fired_route_hooks(): array
{
    return $GLOBALS['fired'];
}

harness_section('a registered hook route runs, after init');
pin('demo-pay dispatches', 'ran', dispatch_route('demo-pay'));
pin('its hook fired once, with init already run', array(array('demo-pay', true)), fired_route_hooks());

harness_section('anything else is a 404 and fires nothing');
foreach (array('cron_hourly', 'demo-page', 'no-such-route', '') as $name) {
    pin("route=$name is 404", '404', dispatch_route($name));
    pin("route=$name fired no route hook", array(), fired_route_hooks());
}
pin('route[] array is 404', '404', dispatch_route(array('cron_hourly')));
pin('route[] array fired no route hook', array(), fired_route_hooks());

pin('a request for no route runs init too', array('404', true), array(dispatch_route('no-such-route'), $gatewayReady));

exit(harness_result());

/* file end: ./tests/unit/core/route-hook-dispatch.php */
