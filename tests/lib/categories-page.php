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
 * Renders the admin Categories screen from a category tree, with no database.
 * Usage: categories_page_html($tree, ['status' => 'off', 'depthLimit' => 3, 'shell' => true]).
 */

defined('OC_ADMIN') || define('OC_ADMIN', true);

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/admin-shell.php';

// menus-browser.php assigns its view variables to this name; it is the list the real View reads.
// phpcs:disable PHPCompatibility.FunctionDeclarations.NewClosure.ThisFoundOutsideClass
(function (): void {
    $GLOBALS['categories_page_vars'] = &$this->aExported;
})->call(View::getInstance());
// phpcs:enable

// With 'shell' the page head stands in the admin's frame, as the real header draws it; without it there is none.
$GLOBALS['categories_page_shell'] = false;
file_put_contents(AdminThemes::getInstance()->getCurrentThemePath() . 'parts/header.php', <<<'PHP'
<?php if (!empty($GLOBALS['categories_page_shell'])) { ?>
<main class="admin-main" style="padding-inline:.7rem"><div id="content-head" class="row"><div class="col"><?php test_admin_header(); ?></div></div>
<?php } ?>
PHP);
file_put_contents(AdminThemes::getInstance()->getCurrentThemePath() . 'parts/footer.php', <<<'PHP'
<?php if (!empty($GLOBALS['categories_page_shell'])) { ?></main><?php } ?>
PHP);

/**
 * @param array<int,array<string,mixed>> $tree Category::toTreeAll() shape
 * @param array{status?:string,depthLimit?:?int,shell?:bool} $opts
 */
function categories_page_html(array $tree, array $opts = []): string
{
    $view = View::getInstance();
    $view->_exportVariableToView('categories', $tree);
    $view->_exportVariableToView('category_table', new \mindstellar\admin\CategoryTable($tree, $opts['depthLimit'] ?? null));
    $view->_exportVariableToView('category_status', $opts['status'] ?? '');
    $GLOBALS['categories_page_shell'] = !empty($opts['shell']);
    ob_start();
    osc_current_admin_theme_path('categories/index.php');

    return (string) ob_get_clean();
}
