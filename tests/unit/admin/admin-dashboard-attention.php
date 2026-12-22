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
 * The dashboard "Needs attention" part: action and critical notices only, escaped, nothing when empty.
 *
 * Usage: php tests/unit/admin/admin-dashboard-attention.php
 */

declare(strict_types=1);

use mindstellar\admin\AdminNotice;
use mindstellar\admin\AdminNoticeView;

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

test_sign_in_admin(1);

function dash_row(string $id, string $level, array $over = array()): AdminNotice
{
    return AdminNotice::fromArray($over + array('id' => $id, 'type' => 'info', 'level' => $level, 'text' => 'Text ' . $id, 'since' => time() - 7200));
}

function dash_html(array $notices, array $review = array()): string
{
    $view   = new AdminNoticeView($notices);
    $widget = array('id' => 'attention', 'data' => array('review' => $review, 'notices' => $view->attention()));

    return html_of(static function () use ($widget) {
        require ABS_PATH . 'oc-admin/themes/modern/dashboard/attention.php';
    });
}

harness_section('rows');
$html = dash_html(array(
    dash_row('c', 'critical', array('title' => 'Disk <b>full</b>', 'link' => '?page=tools')),
    dash_row('a', 'action'),
    dash_row('h', 'headsup'),
));
check('critical row shows, title escaped', str_contains($html, 'Disk &lt;b&gt;full&lt;/b&gt;') && !str_contains($html, '<b>full'));
check('action row shows, text as label', str_contains($html, 'Text a'));
check('heads-up row is left out', !str_contains($html, 'Text h'));
check('critical row is marked', substr_count($html, 'dash-attention-critical') === 1);
check('link goes to the admin page', str_contains($html, 'oc-admin/index.php?page=tools'));
check('age shows', str_contains($html, '2 hours'));
check('no hide button', !str_contains($html, 'data-osc-notice-hide'));

harness_section('empty');
check('nothing at all for no rows', trim(dash_html(array(dash_row('h', 'headsup')))) === '');
check('nothing for an empty list', trim(dash_html(array())) === '');
check('waiting reviews alone add nothing; the tiles count them', trim(dash_html(array(), array(array('id' => 'comment.pending', 'count' => 2, 'text' => '2 comments', 'url' => '?page=comments')))) === '');

exit(harness_result());
