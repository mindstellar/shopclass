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
 * Pins CWebSearch::carriesLists(): a search whose params hold a list the friendly URL
 * cannot carry (a theme's opt[Size][]=M) is not redirected, so the choice is not lost.
 *
 * DB-free.  Usage: php tests/unit/search/search-redirect-keeps-lists.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

harness_section('lists the friendly URL drops stop the redirect');

pin('opt[Size][]', true, CWebSearch::carriesLists(array('sCategory' => 'fashion', 'sale' => '1', 'opt' => array('Size' => array('M')))));
pin('a plain list', true, CWebSearch::carriesLists(array('option' => array('red', 'blue'))));

harness_section('what the friendly URL carries still redirects');

pin('plain values', false, CWebSearch::carriesLists(array('sCategory' => 'fashion', 'sale' => '1')));
pin('several categories', false, CWebSearch::carriesLists(array('sCategory' => array('3', '4'))));
pin('several sellers', false, CWebSearch::carriesLists(array('sUser' => array('1', '2'))));
pin('custom fields', false, CWebSearch::carriesLists(array('meta' => array('5' => 'x'))));
pin('an empty list', false, CWebSearch::carriesLists(array('opt' => array())));

exit(harness_result());
