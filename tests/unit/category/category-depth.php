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
 * The theme's category depth limit: reading it, the move and create rules, and the stored copy
 * the API reads.
 *
 * DB-free.  Usage: php tests/unit/category/category-depth.php
 */

define('OC_ADMIN', true);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\category\CategoryDepth;
use mindstellar\category\CategoryTree;

/** What the active theme declares; false withdraws it. */
function declared($depth): void
{
    $depth === false ? osc_remove_theme_support('category-depth') : osc_add_theme_support('category-depth', $depth);
}

/** Whether the request is one to the API. */
function to_api(bool $api): void
{
    $_GET = $api ? array('page' => 'api') : array();
    Params::init();
}

/** The stored limit and, since the last call, how often a setting was written. */
$stored = static fn (): ?string => array_column(Preference::getInstance()->findBySection('osclass') ?: array(), 's_value', 's_name')['category_depth'] ?? null;
$writes = static function (): int {
    static $before = 0;
    $now    = Preference::revision();
    $since  = $now - $before;
    $before = $now;

    return $since;
};

// 1-2-3-4-5 chain; 10-11-12; 20-21 (height 2); 40-41-42-43-44 chain
$tree = new CategoryTree(array(
    1 => null, 2 => 1, 3 => 2, 4 => 3, 5 => 4,
    10 => null, 11 => 10, 12 => 11,
    20 => null, 21 => 20,
    40 => null, 41 => 40, 42 => 41, 43 => 42, 44 => 43,
));

harness_section('reading the limit');
foreach (array(false, '3', 0, -1, true, array(3), 2.0) as $bad) {
    declared($bad);
    pin('not a limit: ' . harness_export($bad), null, CategoryDepth::limit());
}
declared(3);
pin('int 3', 3, CategoryDepth::limit());
declared(false);
pin('nothing declared, everything allowed', true, CategoryDepth::allows($tree, 20, 44));
pin('nothing declared, child allowed', true, CategoryDepth::allowsChild($tree, 44));

harness_section('limit 3');
declared(3);
pin('child of a level-3 parent refused', false, CategoryDepth::allowsChild($tree, 12));
pin('child of a level-2 parent allowed', true, CategoryDepth::allowsChild($tree, 11));
pin('top-level child allowed', true, CategoryDepth::allowsChild($tree, null));
pin('height-2 subtree under level 2 refused', false, CategoryDepth::allows($tree, 20, 11));
pin('height-2 subtree under level 1 allowed', true, CategoryDepth::allows($tree, 20, 10));
pin('height-2 subtree to the top allowed', true, CategoryDepth::allows($tree, 21, null));

harness_section('a tree already too deep');
pin('level-5 leaf to another level-5 slot', true, CategoryDepth::allows($tree, 5, 43));
pin('level-5 leaf up', true, CategoryDepth::allows($tree, 5, 2));
pin('level-5 leaf to level 6 refused', false, CategoryDepth::allows($tree, 5, 44));
pin('deep chain to the top', true, CategoryDepth::allows($tree, 41, null));

harness_section('the API reads the stored copy');
to_api(true);
declared(2);
pin('nothing stored, no limit', null, CategoryDepth::limit());
osc_set_preference('category_depth', '4');
pin('stored 4', 4, CategoryDepth::limit());
osc_set_preference('category_depth', 'x');
pin('junk stored', null, CategoryDepth::limit());
osc_set_preference('category_depth', '0');
pin('zero stored', null, CategoryDepth::limit());
to_api(false);

harness_section('sync');
osc_set_preference('category_depth', '');
declared(3);
$writes();
CategoryDepth::sync();
pin('stored', '3', $stored());
CategoryDepth::sync();
pin('same value written once', 1, $writes());
declared(false);
CategoryDepth::sync();
pin('theme dropped the limit, stored empty', '', $stored());
pin('second write', 1, $writes());
to_api(true);
declared(5);
CategoryDepth::sync();
pin('no write on an API request', 0, $writes());

harness_section('admin requests save the theme depth');
to_api(false);
declared(3);
check('after_init_web_theme runs CategoryDepth::sync', in_array(array(CategoryDepth::class, 'sync'), Plugins::callbacks('after_init_web_theme'), true));
osc_run_hook('after_init_web_theme');
pin('a theme declaring 3 stores 3', '3', $stored());
$public = 'require ' . var_export(__DIR__ . '/../../lib/boot.php', true) . '; osc_add_theme_support("category-depth", 3);'
    . ' osc_run_hook("after_init_web_theme"); echo "stored:", osc_get_preference("category_depth");';
pin('a page of the public site does not', 'stored:', (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($public) . ' 2>&1'));

harness_section('a theme switch stores the new limit');
$dir = rtrim(osc_themes_path(), '/');
file_put_contents($dir . '/child.php', "<?php\n// osc_add_theme_support('category-depth', 9);\nosc_add_theme_support( 'category-depth' , 2 );\n");
file_put_contents($dir . '/parent.php', "<?php\nosc_add_theme_support('category-depth', 4);\n");
file_put_contents($dir . '/runtime.php', "<?php\nosc_add_theme_support('category-depth', get_depth());\n");
file_put_contents($dir . '/none.php', "<?php\nosc_add_theme_support('menus', 3);\n");
pin('a literal is read, comments are not', 2, CategoryDepth::readFrom(array($dir . '/child.php', $dir . '/parent.php')));
pin('the parent fills in when the child is silent', 4, CategoryDepth::readFrom(array($dir . '/none.php', $dir . '/parent.php')));
pin('a value worked out at run time is not guessed', null, CategoryDepth::readFrom(array($dir . '/runtime.php')));
pin('a missing file means no limit', null, CategoryDepth::readFrom(array($dir . '/gone.php')));
foreach (array('kid' => "Parent Theme: base\n", 'base' => '') as $slug => $head) {
    @mkdir($dir . '/' . $slug, 0700, true);
    file_put_contents($dir . '/' . $slug . '/index.php', "<?php\n/*\nTheme Name: " . $slug . "\n" . $head . "*/\n");
}
file_put_contents($dir . '/base/functions.php', "<?php\nosc_add_theme_support('category-depth', 3);\n");
osc_set_preference('category_depth', '');
$writes();
CategoryDepth::activated('kid');
pin('activating a child theme stores its parent\'s limit', '3', $stored());
CategoryDepth::activated('kid');
pin('...and writes once', 1, $writes());
CategoryDepth::activated('base');
pin('switching to the same limit writes nothing', 0, $writes());
file_put_contents($dir . '/kid/functions.php', "<?php\n");
file_put_contents($dir . '/base/functions.php', "<?php\n");
CategoryDepth::activated('kid');
pin('a theme with no limit clears it', ['', 1], [$stored(), $writes()]);
check('theme_activate runs CategoryDepth::activated on every request', in_array(array(CategoryDepth::class, 'activated'), Plugins::callbacks('theme_activate'), true));

exit(harness_result());
