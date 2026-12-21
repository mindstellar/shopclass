<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/** The anchor the docs site gives a heading. */
function docs_slug(string $heading): string
{
    $heading = strtolower(trim($heading));
    $heading = preg_replace('/[^\p{L}\p{N}\s_-]/u', '', $heading);

    return preg_replace('/\s/', '-', (string) $heading);
}

/** What is wrong with a docs path: 'page' (no such page), 'anchor' (no such ## or ### heading), or ''. */
function docs_link_fault(string $path): string
{
    [$page, $anchor] = array_pad(explode('#', $path, 2), 2, '');
    $base            = ABS_PATH . 'docs/site/' . rtrim($page, '/');
    $file            = is_file($base . '.md') ? $base . '.md' : (is_file($base . '.mdx') ? $base . '.mdx' : null);
    if ($file === null) {
        return 'page';
    }
    if ($anchor === '') {
        return '';
    }
    foreach (file($file) as $line) {
        if (preg_match('/^#{2,3}\s+(.+?)\s*$/', $line, $m) && docs_slug($m[1]) === $anchor) {
            return '';
        }
    }

    return 'anchor';
}
