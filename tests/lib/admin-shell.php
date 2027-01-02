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
 * Draws real admin pages without the menu, the toolbar and the footer, which read many tables.
 * The header is only the page's title row; every other part is the real one. Load it after boot.php.
 */

/** The admin theme, from a folder of links to its files with a short header and an empty footer. */
final class TestAdminShell extends AdminThemes
{
    public function setCurrentThemePath()
    {
        parent::setCurrentThemePath();
        $real  = $this->theme_path;
        $shell = test_temp_dir('admin');
        mkdir($shell . 'parts');
        foreach (['', 'parts/'] as $dir) {
            foreach (array_diff(scandir($real . $dir) ?: [], ['.', '..', 'parts', 'header.php', 'footer.php']) as $entry) {
                symlink($real . $dir . $entry, $shell . $dir . $entry);
            }
        }
        file_put_contents($shell . 'parts/header.php', '<?php test_admin_header();');
        file_put_contents($shell . 'parts/footer.php', '');
        $this->theme_path = $shell;
    }
}

/**
 * The title row the page declared with osc_admin_page(). The next page starts with none.
 */
function test_admin_header(): void
{
    $page = osc_admin_page_declared();
    if ($page !== []) {
        osc_admin_page_header($page['section'] ?? '', ['help' => isset($page['help'])] + $page);
    }
    osc_admin_page_declared([]);
}

test_instance(AdminThemes::class, new TestAdminShell());
require_once AdminThemes::getInstance()->getCurrentThemePath() . 'functions.php';

/* file end: ./tests/lib/admin-shell.php */
