<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Result counts and page links in list footers of a theme that keeps them on short lists.
 * Usage: php tests/unit/admin/admin-pager-footer.php
 */
declare(strict_types=1);

define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/admin-shell.php';

AdminThemes::getInstance()->declare(['features' => ['single-page-counts', 'footer-page-size']]);

$_REQUEST = $_GET = ['page' => 'settings', 'action' => 'locations'];
Params::init();
$locations = static function (int $count): string {
    ob_start();
    osc_admin_pager(['total' => $count, 'per_page' => 50, 'base_url' => osc_admin_base_url(true) . '?page=settings&action=locations']);

    return (string) ob_get_clean();
};

pin('empty lists have no footer', '', $locations(0));
$full = $locations(50);
check('one full page keeps the range without page links', str_contains($full, 'Showing 1 to 50 of 50 results') && !str_contains($full, '<nav'));
$more = $locations(51);
check('a second page adds links', str_contains($more, 'Showing 1 to 50 of 51 results') && str_contains($more, 'iPage=2'));

$_REQUEST = $_GET = ['page' => 'settings', 'action' => 'locations', 'partial' => 'list', 'id' => 'US', 'iPage' => '2'];
Params::init();
ob_start();
osc_admin_per_page();
check('the toolbar defers a selector even with default options', ob_get_clean() === '');
ob_start();
osc_show_pagination_admin(['iTotalDisplayRecords' => 78, 'iDisplayLength' => 37]);
$html = (string) ob_get_clean();
check('a remembered non-standard size is selected', str_contains($html, 'value="37" selected'));
check('a page-size change starts at the first page of the full screen', preg_match('/name="id"\s+value="US"/', $html) === 1
    && !str_contains($html, 'name="partial"') && !str_contains($html, 'name="iPage"'));
ob_start();
osc_show_pagination_admin(['iTotalDisplayRecords' => 78, 'iDisplayLength' => 25]);
check('a second list does not inherit the selector', !str_contains((string) ob_get_clean(), 'osc-per-page'));

exit(harness_result());
