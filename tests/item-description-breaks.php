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
 * The listing page turns a description's line breaks into <br />. A description from the
 * rich editor already has a paragraph per line, so a <br /> between two paragraphs showed
 * as an extra blank line. Plain text keeps its line breaks as before.
 *
 * DB-free.  Usage: php tests/item-description-breaks.php
 */

define('ABS_PATH', dirname(__DIR__) . '/');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';

$html = static fn (string $text): string => (new ReflectionMethod(CWebItem::class, 'descriptionHtml'))->invoke(null, $text);

harness_section('plain text');
pin('a single line break stays one break', "One<br />\nTwo", $html("One\nTwo"));
pin('a blank line stays a blank line', "One<br />\n<br />\nTwo", $html("One\n\nTwo"));

harness_section('rich editor markup');
pin('paragraphs get no break between them', "<p>One</p>\n<p>Two</p>", $html("<p>One</p>\n<p>Two</p>"));
pin('nor do list items', "<ul>\n<li>One</li>\n<li>Two</li>\n</ul>", $html("<ul>\n<li>One</li>\n<li>Two</li>\n</ul>"));
pin('a break inside a paragraph stays', "<p>One<br />\nTwo</p>", $html("<p>One\nTwo</p>"));
pin('text after a list starts on its own line once', "<ul><li>One</li></ul>\nTwo", $html("<ul><li>One</li></ul>\nTwo"));

exit(harness_result());
