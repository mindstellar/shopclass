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
 * The finder's core actions and docs topics follow the site mode, open only forms, and
 * come with the default order of each group. DB-free.
 *
 * Usage: php tests/unit/admin/admin-finder-catalogue.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\admin\finder\FinderCatalogue;

$labels = static fn (array $rows): array => array_column($rows, 'label');
$ids    = static fn (array $rows): array => array_column($rows, 'id');

osc_set_preference('site_mode', 'classifieds');
check('classifieds has New listing', in_array('New listing', $labels(FinderCatalogue::actions()), true));
check('classifieds has no New product', !in_array('New product', $labels(FinderCatalogue::actions()), true));
check('classifieds has the listings topic, not the shop topic', in_array('listings', $ids(FinderCatalogue::help()), true) && !in_array('shop', $ids(FinderCatalogue::help()), true));
check('classifieds order has no Orders', !in_array('billing_orders', FinderCatalogue::order('pages'), true));
check('classifieds help order is getting started, listings, updating', FinderCatalogue::order('help') === ['getting-started', 'listings', 'updating']);

osc_set_preference('site_mode', 'shop');
check('shop has New product', in_array('New product', $labels(FinderCatalogue::actions()), true));
check('shop has no New listing', !in_array('New listing', $labels(FinderCatalogue::actions()), true));
check('shop has the shop topic, not the listings topic', in_array('shop', $ids(FinderCatalogue::help()), true) && !in_array('listings', $ids(FinderCatalogue::help()), true));
check('shop order starts with Orders', FinderCatalogue::order('pages')[0] === 'billing_orders');
check('shop help order uses the shop topic', FinderCatalogue::order('help') === ['getting-started', 'shop', 'updating']);

$bad = [];
foreach (FinderCatalogue::actions() as $a) {
    parse_str($a['query'], $q);
    if (preg_match('/_post$|delete|enable|disable|activate|clear|run|start|install|uninstall/', (string) ($q['action'] ?? ''))
        || ($q['type'] ?? '') === 'add_post'
    ) {
        $bad[] = $a['id'];
    }
}
check('no action query changes data', $bad === [], implode(', ', $bad));

$ids = $ids(FinderCatalogue::actions());
check('action ids are unique', count($ids) === count(array_unique($ids)));
foreach (['actions' => FinderCatalogue::order('actions'), 'help' => FinderCatalogue::order('help')] as $group => $order) {
    $known = $group === 'actions' ? $ids : array_column(FinderCatalogue::help(), 'id');
    check("default $group order names real rows", array_diff($order, $known) === [], implode(', ', array_diff($order, $known)));
}
check('settings order is site name, thumbnail size, SMTP host (not the Mail server page)', FinderCatalogue::order('settings') === ['pageTitle', 'dimThumbnail', 'mailserver_host']);
check('unknown group has no order', FinderCatalogue::order('nope') === []);

$notHttps = array_filter(FinderCatalogue::help(), static fn (array $h): bool => !str_starts_with($h['url'], 'https://'));
check('help urls are https', $notHttps === []);

exit(harness_result());
