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
 * Every 'docs' path an admin screen gives osc_admin_page() points at a page in docs/site and,
 * when it has an anchor, at a real heading on that page. DB-free.
 *
 * Usage: php tests/unit/rules/admin-help-docs.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/docs-links.php';

$found = 0;
$bad   = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(ABS_PATH . 'oc-admin/themes/modern', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    foreach (file($file->getPathname()) as $line) {
        if (!preg_match("/^\s+'docs'\s*=>(.+)$/", $line, $m)) {
            continue;
        }
        preg_match_all("/'([^']+)'/", $m[1], $paths);
        $found += count($paths[1]);
        foreach ($paths[1] as $path) {
            $fault = docs_link_fault($path);
            if ($fault !== '') {
                $bad[] = $file->getFilename() . ': ' . $path . ' (' . $fault . ')';
            }
        }
    }
}

check('admin screens link to the docs', $found > 0);
check('every docs link on an admin screen goes to a real page and heading', $bad === [], implode(', ', $bad));
check('a missing page and a missing heading are both caught', docs_link_fault('use/no-such-page/') === 'page' && docs_link_fault('use/pages/#no-such-heading') === 'anchor');

exit(harness_result());
