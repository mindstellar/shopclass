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

use mindstellar\admin\finder\FinderCatalogue;

/** The anchor the docs site gives a heading. */
function finder_slug(string $heading): string
{
    $heading = strtolower(trim($heading));
    $heading = preg_replace('/[^\p{L}\p{N}\s_-]/u', '', $heading);

    return preg_replace('/\s/', '-', (string) $heading);
}

$missing = [];
$noAnchor = [];
foreach (FinderCatalogue::topics() as [$id, , $path]) {
    [$page, $anchor] = array_pad(explode('#', $path, 2), 2, '');
    $base            = ABS_PATH . 'docs/site/' . rtrim($page, '/');
    $file            = is_file($base . '.md') ? $base . '.md' : (is_file($base . '.mdx') ? $base . '.mdx' : null);
    if ($file === null) {
        $missing[] = $id;
        continue;
    }
    if ($anchor === '') {
        continue;
    }
    $slugs = [];
    foreach (file($file) as $line) {
        if (preg_match('/^#{2,3}\s+(.+?)\s*$/', $line, $m)) {
            $slugs[] = finder_slug($m[1]);
        }
    }
    if (!in_array($anchor, $slugs, true)) {
        $noAnchor[] = $id;
    }
}

check('every help topic maps to a docs/site page', $missing === [], implode(', ', $missing));
check('every help anchor is a ## or ### heading on its page', $noAnchor === [], implode(', ', $noAnchor));
check('the slug helper matches a known docs anchor', finder_slug('Behind a proxy or Cloudflare') === 'behind-a-proxy-or-cloudflare');

exit(harness_result());
