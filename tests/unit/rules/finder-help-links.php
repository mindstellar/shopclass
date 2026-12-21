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
 * Every docs topic the admin finder offers points at a page in docs/site and, when it has
 * an anchor, at a real heading on that page. DB-free.
 *
 * Usage: php tests/unit/rules/finder-help-links.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/docs-links.php';

use mindstellar\admin\finder\FinderCatalogue;

$missing  = [];
$noAnchor = [];
foreach (FinderCatalogue::topics() as [$id, , $path]) {
    $fault = docs_link_fault($path);
    if ($fault === 'page') {
        $missing[] = $id;
    } elseif ($fault === 'anchor') {
        $noAnchor[] = $id;
    }
}

check('every help topic maps to a docs/site page', $missing === [], implode(', ', $missing));
check('every help anchor is a ## or ### heading on its page', $noAnchor === [], implode(', ', $noAnchor));
check('the slug helper matches a known docs anchor', docs_slug('Behind a proxy or Cloudflare') === 'behind-a-proxy-or-cloudflare');

exit(harness_result());
