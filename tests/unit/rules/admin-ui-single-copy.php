<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * The stock admin theme draws page heads and panels through the one copy in hAdminUi.php.
 * A live admin loads the theme file first, so a copy coming back to it would win there.
 *
 * Usage:  php tests/unit/rules/admin-ui-single-copy.php
 */

declare(strict_types=1);

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once ABS_PATH . 'oc-admin/themes/modern/parts/ui.php';

test_sign_in_admin(1);
// A shop's menu also counts orders, and the Submissions entry asks the database.
osc_set_preference('site_mode', 'classifieds');
\mindstellar\cache\CacheGroup::remember('form_submission_menu', 'visible', static fn (): int => 1, 60);
$_SERVER['QUERY_STRING'] = 'page=settings';
$_GET                    = array('page' => 'settings');
Params::init();
AdminMenu::getInstance()->init();

function render(callable $fn): string
{
    ob_start();
    $fn();

    return (string)ob_get_clean();
}

harness_section('one copy');
$helpers = realpath(ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php');
$names   = array('osc_admin_page_head', 'osc_admin_panel_open', 'osc_admin_panel_close', 'osc_admin_action_button', 'osc_admin_definition', 'osc_admin_form_actions', 'osc_admin_status');
// In the order of a live admin: the theme file, then the helpers.
$live = 'define("OC_ADMIN", true); foreach (array_slice($argv, 1, 3) as $file) { require $file; }'
    . ' foreach (array_slice($argv, 4) as $fn) { echo (new ReflectionFunction($fn))->getFileName(), "\n"; }';
$files = array(ABS_PATH . 'oc-includes/vendor/autoload.php', ABS_PATH . 'oc-admin/themes/modern/parts/ui.php', $helpers);
$found = explode("\n", trim((string) shell_exec(implode(' ', array_map('escapeshellarg', array_merge(array(PHP_BINARY, '-r', $live), $files, $names))) . ' 2>&1')));
foreach ($names as $i => $fn) {
    pin($fn . ' is defined in hAdminUi.php', $helpers, $found[$i] ?? null);
}

harness_section('action button');
$danger = render(static fn () => osc_admin_action_button(array('label' => 'Delete', 'url' => '#', 'variant' => 'outline-danger')));
check('a quiet destructive button uses the theme-safe danger class', str_contains($danger, 'osc-btn-danger') && !str_contains($danger, 'btn-outline-danger'), $danger);

$def = render(static fn () => osc_admin_definition(array(array('label' => 'Size', 'value' => '5 MB', 'note' => 'After cleanup'))));
check('a definition row keeps its note', str_contains($def, '<p class="osc-deflist-note">After cleanup</p>'), $def);

harness_section('page head');
$first = render(static fn () => osc_admin_page_head('General'));
check('the page title is a level-2 heading', str_contains($first, '<h2 class="render-title osc-page-title">General</h2>'), $first);
check('a Settings page draws its group tabs under the title', str_contains($first, 'osc-tabnav-group'), $first);
$second = render(static fn () => osc_admin_page_head('Section', array(), array('level' => 3)));
check('a section asks for level 3 and is not the page title', str_contains($second, '<h3 class="render-title osc-section-title">Section</h3>'), $second);
check('the group tabs are drawn once per page', !str_contains($second, 'osc-tabnav-group'), $second);

exit(harness_result());
