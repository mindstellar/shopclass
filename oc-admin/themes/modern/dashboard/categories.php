<?php

if (!defined('OC_ADMIN')) {
    exit('Direct access is not allowed.');
}
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** @var array<string,mixed> $widget */
/** Dashboard body: listings per category. `$widget['data']['tree']` is the category tree with counts. */
$tree = $widget['data']['tree'] ?? array();
if (empty($tree)) {
    echo osc_mode_text(__("There aren't any uploaded listing yet"), __('There are no products yet'));

    return;
}
$categoryRow = static function (array $category, string $class = ''): array {
    $url = osc_admin_base_url(true) . '?page=items&amp;catId=' . (int) $category['pk_i_id'];

    return array(
        'name'  => array('html' => '<a href="' . $url . '">' . osc_esc_html($category['s_name']) . '</a>', 'class' => $class),
        'count' => $category['i_num_items'],
    );
};
$categoryRows = array();
foreach ($tree as $c) {
    $categoryRows[] = $categoryRow($c);
    foreach ($c['categories'] as $subc) {
        $categoryRows[] = $categoryRow($subc, 'children-cat');
    }
}
osc_admin_table(array(
    'name'  => __('Category'),
    'count' => array('label' => osc_mode_text(__('Listings'), __('Products')), 'numeric' => true),
), $categoryRows, array('wrap' => false));
