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
 * The web installer's page as a visitor gets it, for the installer tests. Load it after boot.php.
 */

require_once LIB_PATH . 'osclass/helpers/hErrors.php';
require_once LIB_PATH . 'osclass/install-functions.php';

/**
 * The installer page at $step, drawn by gui/install.php. $vars replaces the values install.php
 * hands it, such as requirements, error or site_choice_saved.
 *
 * @param array<string,mixed> $vars
 */
function test_install_page(int $step, array $vars = []): string
{
    $vars += [
        'error'             => false,
        'requirements'      => [['requirement' => 'PHP', 'fn' => true, 'solution' => '']],
        'jsonLocales'       => ['en_US' => 'English'],
        'already_installed' => false,
        'password'          => '',
        'shop_offer'        => ['available' => false, 'reason' => 'offline', 'plugins' => []],
        'site_choice_saved' => true,
    ];

    return html_of(static function () use ($step, $vars): void {
        extract($vars);
        include LIB_PATH . 'osclass/installer/gui/install.php';
    });
}

/** XPath over a page or a part of one. */
function test_install_xpath(string $html): DOMXPath
{
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);

    return new DOMXPath($doc);
}

/* file end: ./tests/lib/install-page.php */
