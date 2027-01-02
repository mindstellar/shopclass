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
 * MenuService::coreBuiltins(): the built-in menu pages come from core's URL helpers on each
 * call, so they follow the friendly-URL setting; login and register go when users are off,
 * register when sign-up is off, and post when guests may not post or the site is a shop.
 * A MenuService builds them once a request, and only the pages its menus use.
 * Usage: php tests/unit/content/menu-builtins.php
 */

define('WEB_PATH', 'http://example.com/');
define('OC_ADMIN', false);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

foreach (array(
    'rewrite_search_url'      => 'search',
    'rewrite_contact'        => 'contact',
    'rewrite_item_new'       => 'item/new',
    'rewrite_user_login'     => 'user/login',
    'rewrite_user_register'  => 'user/register',
    'enabled_users'          => '1',
    'enabled_user_registration' => '1',
    'reg_user_post'          => '0',
    'site_mode'              => 'classifieds',
    'rewriteEnabled'         => '0',
) as $name => $value) {
    osc_set_preference($name, $value);
}
/** Set one setting and let the helpers read it afresh. */
$site = static function (string $name, string $value): void {
    osc_set_preference($name, $value);
    osc_reset_preferences();
};

use mindstellar\menu\MenuService;

$urls = static fn (): array => array_map(static fn (array $b): string => $b['url'], MenuService::coreBuiltins());

harness_section('permalinks');
pin('friendly URLs off: the ?page= form', array(
    'home'     => 'http://example.com/',
    'search'   => 'http://example.com/index.php?page=search',
    'contact'  => 'http://example.com/index.php?page=contact',
    'post'     => 'http://example.com/index.php?page=item&action=item_add',
    'login'    => 'http://example.com/index.php?page=login',
    'register' => 'http://example.com/index.php?page=register&action=register',
), $urls());
$site('rewriteEnabled', '1');
pin('friendly URLs on: the same call gives the friendly form', array(
    'home'     => 'http://example.com/',
    'search'   => 'http://example.com/search',
    'contact'  => 'http://example.com/contact',
    'post'     => 'http://example.com/item/new',
    'login'    => 'http://example.com/user/login',
    'register' => 'http://example.com/user/register',
), $urls());
pin('labels are core\'s own', 'Browse', MenuService::coreBuiltins()['search']['label']);

harness_section('switched off');
$site('enabled_user_registration', '0');
pin('sign-up off: no register', array('home', 'search', 'contact', 'post', 'login'), array_keys($urls()));
$site('enabled_users', '0');
$site('reg_user_post', '1');
pin('users off and only members post: no login, register or post', array('home', 'search', 'contact'), array_keys($urls()));
$site('reg_user_post', '0');
pin('users off but guests post: post stays', array('home', 'search', 'contact', 'post'), array_keys($urls()));
$site('site_mode', 'shop');
pin('a shop has no post link', array('home', 'search', 'contact'), array_keys($urls()));

harness_section('one build per request');
$site('site_mode', 'classifieds');
$site('enabled_users', '1');
/** The settings, counting which ones are read. */
$counted = new class (Preference::getInstance()) extends Preference {
    /** @var array<string,int> */
    public array $read = array();

    public function __construct(private readonly Preference $inner)
    {
    }

    public function get($key, $section = 'osclass')
    {
        $this->read[$key] = ($this->read[$key] ?? 0) + 1;

        return $this->inner->get($key, $section);
    }
};
$counter = test_instance(Preference::class, $counted);
$service = new MenuService($counted, 'en_US', array('en_US'), static fn (int $id): string => '', static fn (int $id, string $slug, string $title, string $locale): string => '');
$first   = $service->builtins();
$service->builtins();
pin('every menu on a page shares core\'s links, built once', array(true, 1), array($service->builtins() === $first, $counted->read['site_mode'] ?? 0));
$counted->read = array();
$home          = MenuService::coreBuiltin('home');
$asked         = $counted->read['enabled_users'] ?? 0;
pin('one page alone is built without asking about the others', array(MenuService::coreBuiltins()['home'], 0), array($home, $asked));
test_instance(Preference::class, $counter);
pin('an unknown page is none', null, MenuService::coreBuiltin('admin'));

exit(harness_result());
