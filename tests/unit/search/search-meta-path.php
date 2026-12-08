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
 * Custom-field filters in a friendly search URL: an empty end of a range leaves no segment.
 *
 * DB-free.  Usage: php tests/unit/search/search-meta-path.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');

require_once __DIR__ . '/../../lib/harness.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSearch.php';

pin('a plain value', '/meta4,red', _aux_search_meta_path(array(4 => 'red')));
pin('a full range', '/meta4-min,1/meta4-max,9', _aux_search_meta_path(array(4 => array('min' => '1', 'max' => '9'))));
pin('an empty end of a range adds nothing', '/meta4-max,9', _aux_search_meta_path(array(4 => array('min' => '', 'max' => '9'))));
pin('an empty value adds nothing', '', _aux_search_meta_path(array(4 => '')));
pin('not an array', '', _aux_search_meta_path('x'));

exit(harness_result());
