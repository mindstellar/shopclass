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
 * Renders the Categories drawer (categories/iframe.php) without a database, with one
 * language; $vars are the values the controller exports (parent, subcategory_count, ...).
 */

defined('OC_ADMIN') || define('OC_ADMIN', true);

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/admin-shell.php';

/**
 * @param array<string,mixed> $category A category row as editIframe() exports it
 * @param array<string,mixed> $vars     Other exported values (parent, subcategory_count, has_subcategories)
 */
function categories_drawer_html(array $category, array $vars = []): string
{
    $view = View::getInstance();
    $view->_exportVariableToView('category', $category);
    foreach (['parent' => null, 'subcategory_count' => 0, 'has_subcategories' => false, 'listing_type' => '', 'listing_type_inherited' => ''] as $k => $default) {
        $view->_exportVariableToView($k, $vars[$k] ?? $default);
    }
    ob_start();
    osc_current_admin_theme_path('categories/iframe.php');

    return (string) ob_get_clean();
}
