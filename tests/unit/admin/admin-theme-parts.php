<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

/**
 * What an admin theme can add to Modern's templates: header slots, its own charts. The listing editor shows the approval state in every theme.
 * Usage: php tests/unit/admin/admin-theme-parts.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

use mindstellar\moderation\ListingApproval;

$db = api_admin_boot('osc_unit_admin_theme_parts');
$locale = seed_locale($db);
$admin = api_admin_seed_admin($db, 'owner');
foreach (['version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'language' => $locale] as $key => $value) {
    osc_set_preference($key, $value);
}
osc_set_preference((string) $admin, 'dark', 'admin_theme');
osc_reset_preferences();
test_sign_in_admin($admin);

/** Modern's files, with the test theme's own files on top. */
final class TestAdminTheme extends AdminThemes
{
    public string $own = '';

    public function setCurrentThemePath()
    {
        parent::setCurrentThemePath();
        $this->theme_path = $this->own !== '' ? $this->own : $this->theme_path;
    }
}

$modern  = AdminThemes::fallbackPath();
$fixture = dirname(__DIR__, 2) . '/fixtures/admin-theme/';
$theme   = new TestAdminTheme();
test_instance(AdminThemes::class, $theme);
require_once $modern . 'functions.php';

$header = static fn (): string => html_of(static function () use ($modern): void {
    require $modern . 'parts/header.php';
});
$editor = static function (int $id): array {
    $result = test_admin_request(static fn () => (new class () extends CAdminItems {
        public function doView($file)
        {
            echo json_encode([__get('itemStatus')[0], __get('itemActions')['danger'][0]['label']]);
        }
    })->doModel(), 'items', 'item_edit', [], ['id' => $id]);

    return json_decode($result['html'], true, 512, JSON_THROW_ON_ERROR);
};

seed_currency($db);
seed_country($db, 'US', 'United States');
$category = seed_category($db, 'Cars', null, $locale);
$seller   = seed_user($db, 'seller', 'seller@example.test');
$held     = seed_item($db, $category, $seller, 'Waiting', enabled: 0);
$blocked  = seed_item($db, $category, $seller, 'Blocked', enabled: 0);
ListingApproval::await($held);
$block = [['blocked', 'Blocked'], osc_mode_text('Unblock listing', 'Unblock product')];

osc_admin_page_declared(['section' => 'Catalogue']);

harness_section('Modern');
$plain = $header();
check('no slot adds markup', !str_contains($plain, 'my-') && !str_contains($plain, 'data-look'));
check('the breadcrumb is in the top bar', str_contains($plain, 'class="admin-breadcrumb"'));
$chart = html_of(static fn () => (require AdminThemes::partPath('stats/chart.php'))('by_country', [], 'Country'));
check('Modern keeps its chart box and the empty message', str_contains($chart, 'id="by_country" class="graph-placeholder" style="height:200px"') && str_contains($chart, 'There are no statistics yet'));
$waits = [['waiting', 'Waiting for approval'], 'Approve'];
pin('a held listing can be approved in any theme', $waits, $editor($held));

harness_section('a theme with its own parts');
$theme->own = $fixture;
$theme->setCurrentThemePath();
require $fixture . 'functions.php';
osc_add_filter('admin_body_class', static fn (array $classes): array => [...$classes, 'from-plugin']);
$html    = $header();
$slotted = test_html_xpath($html);
check('the html slot reads the admin scheme', preg_match('/<html [^>]*data-look="dark"/', $html) === 1);
check('a slot cannot replace the attributes core prints', substr_count($html, 'data-bs-theme=') === 1 && str_contains($html, 'data-bs-theme="dark"') && substr_count($html, ' lang="') === 1);
pin('the body has one class list, with the theme class first', 1, preg_match_all('/<body [^>]*?class="my-body from-plugin"/', $html));
check('the body slot value is escaped', preg_match('/<body [^>]*data-note="&quot;quoted&quot;"/', $html) === 1);
pin('the brand slot is in the site link', 1.0, $slotted->evaluate("count(//a[@id='osc_toolbar_home']/b[@id='my-brand'])"));
pin('the sidebar slot comes before the menu', 1.0, $slotted->evaluate("count(//b[@id='my-sidebar-head']/following-sibling::div[contains(@class,'sidebar-scroll-frame')])"));
pin('the top bar slot is drawn', 1.0, $slotted->evaluate("count(//b[@id='my-topbar'])"));
check('the breadcrumb gives way to the slot', $slotted->evaluate("count(//*[contains(@class,'breadcrumb')])") === 0.0);

$drawn = test_html_xpath(html_of(static fn () => (require AdminThemes::partPath('stats/chart.php'))('placeholder', ['May' => 1], 'Views', ['views' => 'Views'])));
pin('the theme draws the chart from the same data', ['placeholder', 'Views', 'views', '1'], array_map(
    static fn (string $name): string => $drawn->evaluate("string(//table/@data-$name)"),
    ['chart', 'label', 'series', 'rows']
));
pin('a held listing can be approved', $waits, $editor($held));
pin('a block is never an approval', $block, $editor($blocked));

exit(harness_result());
