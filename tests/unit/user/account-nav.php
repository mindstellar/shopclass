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
 * The one account menu: old three-key entries land in the main group in their order, a repeated
 * entry shows once, `roles` and `audience` decide who sees an entry, groups sort with log out
 * last, `match` marks the current entry, and the drawn menu has one current link, group headings
 * only with two groups or more, and the `user_menu` hook just before log out. DB-free.
 * Usage: php tests/unit/user/account-nav.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\user\AccountNav;

osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();
test_sign_in_user(array('pk_i_id' => '7'));

$GLOBALS['extra'] = array();
osc_add_filter('user_menu_filter', static fn ($options) => array_merge($options, $GLOBALS['extra']));
$GLOBALS['hooked'] = static function (): void {
    echo '<li class="opt_hooked"><a href="#">Hooked</a></li>';
};
osc_add_hook('user_menu', $GLOBALS['hooked']);

$classes = static fn (array $items): array => array_map(static fn ($e) => $e['class'] ?? '', $items);
$nav     = static fn (array $extra, ?Closure $holds = null): array
    => ($GLOBALS['extra'] = $extra) !== null ? (new AccountNav($holds))->items(null, false) : array();
$teacher = array('name' => 'Teach', 'url' => 't', 'class' => 'opt_teach', 'roles' => array('lms_teacher'), 'group' => 'teaching', 'group_label' => 'Teaching');

harness_section('order and groups');
$out = $nav(array(
    array('name' => 'Wishlist', 'url' => 'w', 'class' => 'opt_wishlist'),
    array('name' => 'Bookings', 'url' => 'b', 'class' => 'opt_bookings'),
));
pin(
    'main entries by order, old entries at 50 in filter order, then Selling, then Settings, log out last',
    array('opt_dashboard', 'opt_alerts', 'opt_wishlist', 'opt_bookings', 'opt_items', 'opt_publicprofile', 'opt_account', 'opt_signin', 'opt_logout'),
    $classes($out)
);
$out = $nav(array(
    array('name' => 'Course B', 'url' => 'b', 'class' => 'opt_b', 'group' => 'teaching', 'order' => 20),
    array('name' => 'Course A', 'url' => 'a', 'class' => 'opt_a', 'group' => 'teaching', 'order' => 10, 'group_label' => 'Teaching'),
    array('name' => 'Gifts', 'url' => 'g', 'class' => 'opt_g', 'group' => 'gifts'),
));
pin(
    'plugin groups sit between Selling and Settings, first seen first, each sorted by order',
    array('opt_items', 'opt_publicprofile', 'opt_a', 'opt_b', 'opt_g', 'opt_account'),
    array_slice($classes($out), 2, 6)
);
$groups = (new AccountNav())->groups($out);
pin('groups() keys in order, log out alone at the end', array('', 'selling', 'teaching', 'gifts', 'account', AccountNav::END), array_keys($groups));
pin('a plugin label comes from any entry that gives one; core labels its own', array('Selling', 'Teaching', 'Gifts', 'Settings'), array(
    $groups['selling']['label'], $groups['teaching']['label'], $groups['gifts']['label'], $groups['account']['label'],
));
$out = $nav(array(
    array('name' => 'Leave', 'url' => osc_user_logout_url(), 'class' => 'opt_logout'),
    array('name' => 'Profile again', 'url' => osc_user_profile_url(), 'class' => 'opt_account', 'group' => 'teaching'),
    array('name' => 'Profile elsewhere', 'url' => 'y', 'class' => 'opt_account'),
    array('name' => 'No class', 'url' => 'n'),
    array('name' => 'No class again', 'url' => 'n'),
));
pin('a repeated class and url shows once, the first one; another url or no class is kept', array(1, 2, 'Sign out', 2), array(
    count(array_keys($classes($out), 'opt_logout')),
    count(array_keys($classes($out), 'opt_account')),
    end($out)['name'],
    count(array_keys($classes($out), '')),
));

harness_section('who sees an entry');
$asked = array();
$holds = static function (int $userId, string $role) use (&$asked): bool {
    $asked[] = "$userId:$role";

    return $role === 'lms_teacher';
};
check('a role holder sees the entry', in_array('opt_teach', $classes($nav(array($teacher), $holds)), true));
pin('...asked for the signed-in user', array('7:lms_teacher'), $asked);
check('a user without the role does not', !in_array('opt_teach', $classes($nav(array($teacher), static fn () => false)), true));
check('holding any one of the roles is enough', in_array('opt_teach', $classes($nav(array(array('roles' => array('editor', 'lms_teacher')) + $teacher), $holds)), true));
test_sign_in_user(null);
check('a guest never sees a role entry, even when the role check says yes', !in_array('opt_teach', $classes($nav(array($teacher), static fn () => true)), true));
test_sign_in_user(array('pk_i_id' => '7'));
check('an entry with no roles key is shown to everyone', in_array('opt_wishlist', $classes($nav(array(array('name' => 'W', 'url' => 'w', 'class' => 'opt_wishlist')), static fn () => false)), true));

$audience = array(
    array('name' => 'Payouts', 'url' => 'p', 'class' => 'opt_payouts', 'audience' => 'seller'),
    array('name' => 'Returns', 'url' => 'r', 'class' => 'opt_returns', 'audience' => 'shopper'),
);
pin('classifieds: a seller entry shows, a shopper entry does not', array(true, false), array(
    in_array('opt_payouts', $classes($nav($audience)), true),
    in_array('opt_returns', $classes($nav($audience)), true),
));
osc_set_preference('site_mode', 'shop');
osc_reset_preferences();
// The base has no Alerts and already has Addresses, so nothing here reads the database.
$shopBase = array(
    array('name' => 'Dashboard', 'url' => 'd', 'class' => 'opt_dashboard', 'order' => 10),
    array('name' => 'Addresses', 'url' => 'a', 'class' => 'opt_addresses', 'group' => 'account'),
    array('name' => 'Sign out', 'url' => 'o', 'class' => 'opt_logout'),
);
$GLOBALS['extra'] = $audience;
$shop = $classes((new AccountNav())->items($shopBase, false));
pin('shop, a shopper: the shopper entry shows, the seller entry does not', array(false, true), array(
    in_array('opt_payouts', $shop, true),
    in_array('opt_returns', $shop, true),
));
check('...and core adds Your orders for them', in_array('opt_billing_orders', $shop, true));
osc_set_preference('site_mode', 'classifieds');
osc_reset_preferences();

harness_section('the current entry');
test_visit(array('page' => 'custom', 'route' => 'my-courses'));
$courses = array('name' => 'My courses', 'url' => 'c', 'class' => 'opt_courses', 'match' => array('route:lms-course', 'route:my-courses'));
$GLOBALS['extra'] = array($courses);
$current = static fn (): array => array_column(array_filter((new AccountNav())->items(), static fn ($e) => $e['current']), 'class');
pin('a route in `match` marks that entry, and only it', array('opt_courses'), $current());
test_visit(array('page' => 'custom', 'route' => 'other'));
pin('another route marks nothing', array(), $current());
$GLOBALS['extra'] = array(array('name' => 'Old courses', 'url' => 'o', 'class' => 'opt_old', 'match' => array('route:my-courses')), $courses);
test_visit(array('page' => 'custom', 'route' => 'my-courses'));
pin('when two entries match, the first in the menu wins', array('opt_old'), $current());
$GLOBALS['extra'] = array(array('name' => 'Empty', 'url' => 'e', 'class' => 'opt_empty', 'match' => array('route:')));
test_visit(array('page' => 'user', 'action' => 'dashboard'));
pin('core pages carry their own rule; an empty route rule never matches', array('opt_dashboard'), $current());
$GLOBALS['extra'] = array(array('name' => 'Orders', 'url' => 'o', 'class' => 'opt_billing_orders', 'match' => array('route:my-order')));
test_visit(array('page' => 'custom', 'route' => 'my-order'));
pin('a theme rule on a core entry adds to core\'s rules', array('opt_billing_orders'), $current());
test_visit(array('page' => 'billing', 'action' => 'orders'));
pin('...which still hold', array('opt_billing_orders'), $current());
$GLOBALS['extra'] = array(
    array('name' => 'Credits', 'url' => 'c', 'class' => 'opt_billing_wallet'),
    array('name' => 'Buy', 'url' => 'b', 'class' => 'opt_billing_buy', 'order' => 60),
    array('name' => 'Orders', 'url' => 'o', 'class' => 'opt_billing_orders'),
);
test_visit(array('page' => 'billing', 'action' => 'return'));
pin('a return belongs to orders, not credits', array('opt_billing_orders'), $current());
test_visit(array('page' => 'billing', 'action' => 'buy'));
pin('a named section beats an earlier `/*` rule', array('opt_billing_buy'), $current());
test_visit(array('page' => 'billing', 'action' => 'history'));
pin('`/*` takes any other section', array('opt_billing_wallet'), $current());

harness_section('the drawn menu');
test_visit(array('page' => 'user', 'action' => 'dashboard'));
$GLOBALS['extra'] = array();
$html  = osc_account_nav();
$xpath = test_html_xpath($html);
pin('one link is current, Dashboard', array(1, 'Dashboard'), array(
    $xpath->query('//a[@aria-current="page"]')->length,
    trim($xpath->query('//a[@aria-current="page"]')->item(0)?->textContent ?? ''),
));
pin('the toggle names the current page', 'Dashboard', trim($xpath->query('//summary[@class="oe-account-nav-toggle"]/b')->item(0)?->textContent ?? ''));
pin('the menu ships open, inside the nav', 1, $xpath->query('//nav[@class="oe-account-nav"]/details[@open]')->length);
pin('the user_menu hook prints last in the list before log out', 'opt_hooked', $xpath->query('//div[@data-group="account"]/ul/li[last()]')->item(0)?->getAttribute('class'));
pin('Selling and Settings have headings', array('Selling', 'Settings'), array_map(
    static fn ($n) => trim($n->textContent),
    iterator_to_array($xpath->query('//h3[@class="oe-account-nav-heading"]'))
));
pin('log out is alone in the last list', array('opt_logout'), array_map(
    static fn ($n) => $n->getAttribute('class'),
    iterator_to_array($xpath->query('//ul[contains(@class,"oe-account-nav-end")]/li'))
));
pin('each core entry has its icon, and the sprite holds it', array(true, 1), array(
    $xpath->query('//li[@class="opt_dashboard"]//svg[@class="oe-nav-icon"]/use[@href="#oe-i-home"]')->length === 1,
    $xpath->query('//symbol[@id="oe-i-home"]')->length,
));
pin('the first menu loads the stylesheet and the script from files, with no inline style or script', [1, 1, 0, 0], [
    $xpath->query('//link[@rel="stylesheet"][contains(@href, "osclass/account-nav.css")]')->length,
    $xpath->query('//script[contains(@src, "osclass/account-nav.js")]')->length,
    $xpath->query('//style')->length,
    $xpath->query('//script[not(@src)]')->length,
]);
check('the sprite and the files come once per page', !preg_match('/<symbol|<script|<link/', osc_account_nav()));

$GLOBALS['extra'] = array(
    array('name' => '<b>Mine</b>', 'url' => 'x" onclick="y', 'class' => 'opt_x', 'icon' => 'nope'),
    array('name' => 'Script', 'url' => ' JavaScript:alert(1)', 'class' => 'opt_js'),
);
$xpath = test_html_xpath(osc_account_nav());
pin('names and urls are escaped; an unknown icon draws none', array('<b>Mine</b>', 'x" onclick="y', 0, 0), array(
    trim($xpath->query('//li[@class="opt_x"]/a')->item(0)?->textContent ?? ''),
    $xpath->query('//li[@class="opt_x"]/a')->item(0)?->getAttribute('href'),
    $xpath->query('//li[@class="opt_x"]/a/@onclick')->length,
    $xpath->query('//li[@class="opt_x"]//svg')->length,
));
pin('a javascript: url is not drawn', 0, $xpath->query('//li[@class="opt_js"]')->length);

// Only the Settings entries left: one group, so no heading.
$keepMain = static fn ($options) => array_values(array_filter($options, static fn ($e) => ($e['group'] ?? '') === 'account'));
osc_add_filter('user_menu_filter', $keepMain, 99);
$xpath = test_html_xpath(osc_account_nav());
pin('one group draws no heading', array(0, 3), array($xpath->query('//h3')->length, $xpath->query('//li')->length));
osc_remove_filter('user_menu_filter', $keepMain);
$empty = static fn () => array();
osc_add_filter('user_menu_filter', $empty, 99);
pin('with no entries, a `user_menu` entry is still drawn', ['opt_hooked'], array_map(
    static fn ($n) => $n->getAttribute('class'),
    iterator_to_array(test_html_xpath(osc_account_nav())->query('//li'))
));
osc_remove_hook('user_menu', $GLOBALS['hooked']);
pin('no entries and no hook output draw nothing', '', osc_account_nav());
osc_add_hook('user_menu', $GLOBALS['hooked']);
osc_remove_filter('user_menu_filter', $empty);

harness_section('account layout menu');
foreach (["\0javascript:alert(1)", "java\tscript:1", "java\nscript:1", ' javascript:1', 'javascript&colon;1', 'java&#9;script:1', '\\hidden', '  '] as $bad) {
    check('unsafe or empty href rejected', !AccountNav::safeUrl($bad));
}
check('protocol-relative plugin link', AccountNav::safeUrl('//example.test/account'));
check('relative and absolute hrefs work', AccountNav::safeUrl('/help') && AccountNav::safeUrl('https://example.test/help'));
$link = static fn (string $url, string $label): array => ['type' => 'link', 'url' => $url, 'label' => $label];
osc_add_theme_support('menus', [
    'desk' => ['label' => 'Desk', 'depth' => 1, 'default' => [
        $link('/courses', 'Classes'),
        $link(osc_user_profile_url(), 'Personal details'),
        $link(osc_user_profile_url(), 'Duplicate'),
        $link('/index.php?page=custom&route=help', 'Help'),
        $link('/teach#more', 'Teach'),
        $link('/returns', 'Returns'),
        $link(osc_user_addresses_url(), 'Addresses'),
        $link(osc_user_logout_url(), 'Move logout'),
    ]],
]);
$GLOBALS['extra'] = [
    ['name' => 'Courses', 'class' => 'opt_courses', 'url' => '/courses', 'contexts' => ['student'], 'badge' => '<b>4</b>'],
    ['url' => '/teach'] + $teacher,
    ['name' => 'Returns', 'url' => '/returns', 'audience' => 'shopper'],
    ['name' => 'Unlisted', 'url' => '/other', 'badge' => 12],
];
$menu = new AccountNav(static fn () => false);
$opts = ['menu' => 'desk', 'context' => 'student', 'icons' => false];
test_visit(['page' => 'user', 'action' => 'profile']);
$drawn = test_html_xpath($menu->render($opts));
$labels = array_column($menu->items(null, true, $opts), 'name');
pin('translated pins first, remaining links grouped, logout last', [
    'Classes', 'Personal details', 'Help', 'Dashboard', 'Alerts', 'Unlisted', 'Your listings', 'Public profile', 'Sign-in details', 'Sign out',
], $labels);
pin('profile keeps its active rule and only appears once', ['Personal details', 1], [
    $drawn->query('//a[@aria-current="page"]')->item(0)?->textContent,
    $drawn->query('//li[@class="opt_account"]')->length,
]);
pin('icons can be hidden and badges are text', [0, '<b>4</b>', '12', 0], [
    $drawn->query('//a/svg')->length,
    $drawn->query('//span[@class="oe-account-nav-badge"]')->item(0)?->textContent,
    $drawn->query('//span[@class="oe-account-nav-badge"]')->item(1)?->textContent,
    $drawn->query('//span[@class="oe-account-nav-badge"]/*')->length,
]);
$opts['context'] = 'instructor';
test_visit(['page' => 'custom', 'route' => 'help']);
$drawn = test_html_xpath($menu->render($opts));
pin('a pinned entry stays hidden outside its context', 0, $drawn->query('//a[contains(@href, "/courses")]')->length);
pin('a custom menu link marks the current location', 'Help', $drawn->query('//a[@aria-current="page"]')->item(0)?->textContent);
osc_add_filter('user_menu_filter', static fn ($rows) => array_filter($rows, static fn ($row) => ($row['class'] ?? '') !== 'opt_account'), 99);
check('pins cannot restore a core link removed by a filter', !in_array('Personal details', array_column($menu->items(null, true, $opts), 'name'), true));

exit(harness_result());
