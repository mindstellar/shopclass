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
 * Loads one page in headless Chrome and reads back what its own script wrote as JSON into
 * <pre id="osc-out">. Needs tests/lib/boot.php and tests/lib/harness.php loaded first.
 */

/**
 * The reading of $body with the admin scripts $scripts (paths under the admin theme's js/) and
 * then $js. Null when there is no browser: a skip line, or a failure on CI.
 *
 * @param list<string> $scripts
 */
function chrome_page_reading(string $body, array $scripts, string $js): mixed
{
    $chrome = test_browser();
    if ($chrome === '') {
        if ((string) getenv('CI') !== '') {
            check('a browser is available', false, 'no Chrome or Chromium');
        }
        echo "  (skipped: no Chrome or Chromium)\n";

        return null;
    }
    $dir  = test_temp_dir('chrome-page');
    // The admin head starts the osc object the scripts add to.
    $tags = '<script>window.osc = window.osc || {};</script>';
    foreach ($scripts as $script) {
        $tags .= '<script src="file://' . ABS_PATH . 'oc-admin/themes/modern/js/' . $script . '"></script>';
    }
    file_put_contents($dir . 'page.html', '<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body>'
        . $body . '<pre id="osc-out"></pre>' . $tags . '<script>' . $js . '</script></body></html>');
    $out = (string) shell_exec(escapeshellarg($chrome) . ' --headless=new --disable-gpu --no-sandbox --allow-file-access-from-files --virtual-time-budget=5000'
        . ' --user-data-dir=' . escapeshellarg($dir . 'profile') . ' --dump-dom ' . escapeshellarg('file://' . $dir . 'page.html') . ' 2>/dev/null');
    preg_match('~<pre id="osc-out">(.*?)</pre>~s', $out, $m);
    $reading = json_decode(html_entity_decode($m[1] ?? ''), true);
    check('the browser run produced a reading', $reading !== null, substr($out, 0, 400));

    return $reading ?? array();
}

/* file end: ./tests/lib/page-in-chrome.php */
