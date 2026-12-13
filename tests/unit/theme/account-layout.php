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
 * Checks shared account and billing views, navigation, hooks and theme override order.
 * Usage: php tests/unit/theme/account-layout.php
 */
declare(strict_types=1);

use mindstellar\boot\CoreServices;
use mindstellar\theme\event\AccountLayoutResolving;

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

osc_set_preference('site_mode', 'classifieds');
osc_set_preference('enabled_user_avatars', '0');
osc_reset_preferences();
test_sign_in_user(['pk_i_id' => '7', 's_name' => 'Pat & Sam', 's_email' => 'pat@example.test']);
test_visit(['page' => 'user', 'action' => 'change_email']);
$theme = osc_themes_path() . 'child/';
$base  = osc_themes_path() . 'base/';
mkdir($theme);
mkdir($base);
file_put_contents($theme . 'index.php', "<?php\n/*\nTheme Name: Child\nParent Theme: base\n*/\n");
file_put_contents($base . 'index.php', "<?php\n/*\nTheme Name: Base\n*/\n");
file_put_contents($base . 'header.php', '<header>Site</header>');
file_put_contents($base . 'footer.php', '<footer>Site</footer>');
WebThemes::getInstance()->setCurrentTheme('child');
osc_add_theme_support('core-styles', false);
$events = [];
foreach (['account_page_before', 'account_page_after'] as $event) {
    osc_add_hook($event, static function ($page) use (&$events, $event): void {
        $events[] = [$event, $page];
    });
}
$view = static function (string $file = 'user-change_email.php') use (&$events): string {
    $events = [];
    ob_start();
    osc_gui_account_view($file);

    return (string) ob_get_clean();
};

harness_section('existing theme and opt-in layout');
$legacy = $view();
pin('legacy nav is still rendered once', 1, substr_count($legacy, 'class="oe-account-nav"'));
check('no layout without opt-in', !str_contains($legacy, 'oe-account-layout'));

osc_add_theme_support('account-layout', [
    'navigation' => 'tabs', 'mobile' => 'drawer', 'identity' => true,
    'pages' => [
        'user-signin' => ['navigation' => 'sidebar', 'position' => 'right', 'width' => 'wide'],
        'user-delete_account' => ['navigation' => 'none', 'heading' => false],
    ],
]);
osc_add_filter('account_layout', static function (array $options, string $page): array {
    $options['context']  = 'buy';
    $options['contexts'] = [
        'buy' => ['url' => '/buy', 'label' => 'Buy & browse', 'icons' => false],
        'sell' => ['url' => '/sell', 'label' => 'Sell'],
        'restricted' => ['url' => '/private', 'label' => 'Restricted', 'role' => 'jobs_employer'],
        'hidden' => ['url' => "java\tscript:void(0)", 'label' => 'Unsafe'],
    ];
    $options['actions'] = [
        ['url' => '/back', 'label' => '<Back>'],
        ['url' => 'javascript:alert(1)', 'label' => 'Bad action'],
    ];
    $options['breadcrumbs'] = [['label' => $page, 'url' => '/account']];

    return $options;
});
foreach (['email', 'password', 'username'] as $which) {
    test_visit(['page' => 'user', 'action' => "change_$which"]);
    $html = $view("user-change_$which.php");
    $form = test_html_xpath($html)->query('//input[@autofocus]/ancestor::form/input[@name="action"]');
    pin("only the $which form gets focus", [1, "change_{$which}_post"], [$form->length, $form->item(0)?->getAttribute('value')]);
    pin('one account frame', 1, substr_count($html, 'class="oe-account"'));
    pin('one navigation', 1, substr_count($html, 'class="oe-account-nav"'));
    pin('one heading', 1, substr_count($html, '<h1'));
    pin('sign-in hooks once in order', [['account_page_before', 'user-signin'], ['account_page_after', 'user-signin']], $events);
    check('sign-in page overrides win', str_contains($html, 'data-navigation="sidebar" data-position="right" data-mobile="drawer" data-width="wide"'));
    check('identity, context and heading links', str_contains($html, 'Pat &amp; Sam') && str_contains($html, 'href="/buy" aria-current="true"')
        && str_contains($html, 'Buy &amp; browse') && str_contains($html, '&lt;Back&gt;') && str_contains($html, '>user-signin</a>'));
    check('unheld role omitted from switch', !str_contains($html, 'Restricted'));
    check('unsafe links and disabled icons omitted', !str_contains($html, 'Unsafe') && !str_contains($html, 'Bad action')
        && !str_contains($html, 'class="oe-nav-icon"'));
    pin('one email form', 1, substr_count($html, 'value="change_email_post"'));
}
$events = [];
ob_start();
file_put_contents($theme . 'user-custom.php', 'old billing wrapper');
$controller = (new ReflectionClass(CWebBilling::class))->newInstanceWithoutConstructor();
$controller->doView('user-billing-publish.php');
$billing = (string) ob_get_clean();
check('billing gets the shared navigation and its own heading', str_contains($billing, 'data-navigation="tabs"')
    && str_contains($billing, '>Publish your listing</h1>') && str_contains($billing, '>billing-publish</a>'));
pin('billing keeps its content once', 1, substr_count($billing, 'Open the listing you want to publish'));
pin('billing hooks run once', [['account_page_before', 'billing-publish'], ['account_page_after', 'billing-publish']], $events);

$delete = $view('user-delete_account.php');
check('hidden title and nav keep the warning and form', !str_contains($delete, '<h1') && !str_contains($delete, 'oe-account-aside')
    && str_contains($delete, 'cannot be undone') && str_contains($delete, 'value="delete_post"'));

harness_section('layout listeners');
check('legacy filter adds the page breadcrumb', str_contains($view(), '>user-signin</a>'));
CoreServices::dispatcher()->listen(AccountLayoutResolving::class, static function (AccountLayoutResolving $event): void {
    if ($event->page() === 'user-signin') {
        $options = $event->options();
        $options['heading'] = 'Security settings';
        $event->setOptions($options);
    }
}, 10);
$html = $view();
check('typed listener sets the heading and keeps the legacy breadcrumb',
    str_contains($html, '>Security settings</h1>') && str_contains($html, '>user-signin</a>'));
$received = null;
osc_add_filter('account_layout', static function (array $options) use (&$received): bool {
    $received = $options['heading'] ?? null;

    return false;
}, 20);
$html = $view();
pin('later filter receives the typed change', 'Security settings', $received);
check('invalid filter result keeps earlier options',
    str_contains($html, '>Security settings</h1>') && str_contains($html, '>user-signin</a>'));

harness_section('theme layout, full overrides, and fallbacks');
file_put_contents($base . 'account-layout.php', '<article><?php $account->content(); $account->content(); ?></article>');
$parent = $view();
check('parent layout replaces the default', str_contains($parent, '<article>') && !str_contains($parent, 'oe-account-aside'));
pin('content cannot render twice', 1, substr_count($parent, 'value="change_email_post"'));
file_put_contents($theme . 'account-layout.php', '<div>Child layout</div>');
$html = $view();
check('child wins and a missing content call keeps the form', str_contains($html, 'Child layout') && !str_contains($html, '<article>')
    && str_contains($html, 'value="change_email_post"'));
file_put_contents($base . 'user-change_email.php', 'parent override');
pin('parent full page takes priority over shared layout', 'parent override', $view());
file_put_contents($theme . 'user-change_email.php', 'child override');
pin('child full page takes priority', 'child override', $view());
check('public reset form outside the layout', !str_contains($view('user-recover.php'), 'oe-account-layout'));
test_sign_in_user(null);
check('signed-out requests never resolve contexts', !str_contains($view('user-change_password.php'), 'oe-account-layout'));
exit(harness_result());
