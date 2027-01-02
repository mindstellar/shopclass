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
 * Pins what a child theme inherits from its parent.
 *
 * The pieces of this worked before anything was pinned -- the `Parent Theme:` header is
 * parsed, views walk to the parent, chrome walks to the parent -- but nothing described
 * the order or held it still, so it could be reordered by accident and no test would say
 * so. A theme is somebody else's code: a walk that changes silently breaks a site we
 * cannot see.
 *
 * What is pinned here:
 *
 *  - the walk is child, then parent, then storefront, in that order and without repeats;
 *  - a theme naming itself as its own parent resolves once, not forever;
 *  - an A -> B -> A pair is one level deep, so it terminates;
 *  - a `Parent Theme:` naming a directory that is not installed is skipped, and the child
 *    still renders on storefront rather than on nothing;
 *  - a parent name carrying a path is refused before it reaches the filesystem.
 *
 * DB-free. Usage:  php tests/unit/theme/theme-child.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

/** Show a theme as the one on screen. */
$show = static function (string $slug): void {
    WebThemes::getInstance()->setCurrentTheme($slug);
};

/** Create a theme directory with a Parent Theme header, optionally with files in it that print their own slug. */
$makeTheme = static function (string $slug, string $parent = '', array $files = array()) {
    $dir = osc_themes_path() . $slug . '/';
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($dir . 'index.php', "<?php\n/*\nTheme Name: $slug\n" . ($parent === '' ? '' : "Parent Theme: $parent\n") . "*/\n");
    foreach ($files as $rel) {
        $sub = dirname($dir . $rel);
        if (!is_dir($sub)) {
            mkdir($sub, 0777, true);
        }
        // Echoes its own slug, so a pin can say which theme's copy was rendered.
        file_put_contents($dir . $rel, '<?php echo ' . var_export($slug, true) . ';');
    }
};

/** The walk as theme slugs, so a pin reads as an order rather than as temp paths. */
$walk = static function () {
    // The helper caches per active theme; each case below uses its own slug, so the
    // cache never answers for a shape it did not see.
    $names = array();
    foreach (osc_theme_template_paths() as $path) {
        $names[] = basename(rtrim($path, '/'));
    }

    return $names;
};

$makeTheme('storefront');

harness_section('The walk is child, parent, storefront');

$makeTheme('parent-a');
$makeTheme('child-a', 'parent-a');
$show('child-a');
pin('a child with an installed parent walks through it', array('child-a', 'parent-a', 'storefront'), $walk());

$makeTheme('plain-a');
$show('plain-a');
pin('a theme with no parent still falls back to storefront', array('plain-a', 'storefront'), $walk());

$show('storefront');
pin('storefront does not appear twice in its own walk', array('storefront'), $walk());

harness_section('A parent that cannot be walked to');

$makeTheme('child-missing', 'nowhere');
$show('child-missing');
pin(
    'a parent that is not installed is skipped, the child still renders',
    array('child-missing', 'storefront'),
    $walk()
);

$makeTheme('child-dots', '../../etc');
$show('child-dots');
pin('a parent name carrying a path is refused', array('child-dots', 'storefront'), $walk());

// No slash, so it passed the name check, and it named the folder above the themes.
$makeTheme('child-dotdot', '..');
$show('child-dotdot');
pin('a parent named .. is refused', array('child-dotdot', 'storefront'), $walk());

$makeTheme('child-blank', '');
$show('child-blank');
pin('an empty Parent Theme is not a parent', array('child-blank', 'storefront'), $walk());

harness_section('Which names count as a theme or plugin folder');

$names = array('storefront', 'my-theme', 'my.theme', 'a..b', '.', '..', '...', '', 'a/b', '../x', null, 5);
pin(
    'letters, digits, dots, underscores and hyphens, but never only dots',
    array(true, true, true, true, false, false, false, false, false, false, false, false),
    array_map(array(\mindstellar\utility\Validate::class, 'packageName'), $names)
);

harness_section('A walk cannot loop');

$makeTheme('selfie', 'selfie');
$show('selfie');
pin('a theme naming itself resolves once, not forever', array('selfie', 'storefront'), $walk());

$makeTheme('loop-a', 'loop-b');
$makeTheme('loop-b', 'loop-a');
$show('loop-a');
pin('an A -> B -> A pair is one level deep, so it terminates', array('loop-a', 'loop-b', 'storefront'), $walk());

harness_section('A file resolves to the first theme in the walk that has it');

$makeTheme('parent-v', '', array('item.php', 'search.php'));
$makeTheme('child-v', 'parent-v', array('item.php'));
$show('child-v');

/** Which theme in the walk owns $view -- the resolution every caller of the walk does. */
$owner = static function (string $view) {
    foreach (osc_theme_template_paths() as $path) {
        if (file_exists($path . $view)) {
            return basename(rtrim($path, '/'));
        }
    }

    return null;
};
pin('the child wins for a file it ships', 'child-v', $owner('item.php'));
pin('the parent answers for one it does not', 'parent-v', $owner('search.php'));
pin('a file neither ships resolves to nothing', null, $owner('nothing-here.php'));

harness_section('The child has the last word on theme support');

// The child's functions.php is required first and the parent's second, so a registry
// that simply takes the newest value hands every contested feature to the parent --
// the opposite of what a child theme is for. Declaring nothing must still inherit.
$supports = \mindstellar\theme\ThemeSupports::getInstance();

$supports->reset();
$supports->add('views', array('from-child'));
$supports->beginInherited();
$supports->add('views', array('from-parent'));
$supports->add('widgets', array('parent-only'));
$supports->endInherited();

pin('a feature both declare belongs to the child', array('from-child'), $supports->get('views'));
pin('a feature only the parent declares is inherited', array('parent-only'), $supports->get('widgets'));

$supports->reset();
$supports->beginInherited();
$supports->add('views', array('from-parent'));
$supports->endInherited();
pin('with no child declaration the parent stands', array('from-parent'), $supports->get('views'));

// A theme declares on `init`, after both functions.php files have loaded, so the
// marker is down by then; the parent's hook still runs as the parent's code.
$supports->reset();
$supports->inheritFrom('parent');
Plugins::runAs('theme', 'child', static fn () => $supports->add('menus', array('from-child')));
Plugins::runAs('theme', 'parent', static function () use ($supports): void {
    $supports->add('menus', array('from-parent'));
    $supports->add('widgets', array('parent-only'));
});
pin('a later declaration by the parent\'s hook leaves the child\'s', array('from-child'), $supports->get('menus'));
pin('a later declaration by the parent\'s hook fills a gap', array('parent-only'), $supports->get('widgets'));
Plugins::runAs('plugin', 'parent', static fn () => $supports->add('widgets', array('a-plugin')));
pin('a plugin that shares the parent\'s name is not the parent', array('a-plugin'), $supports->get('widgets'));

$supports->reset();
$supports->add('views', array('first'));
$supports->add('views', array('second'));
pin('a theme may still change its own mind', array('second'), $supports->get('views'));
$supports->reset();

harness_section('An asset falls back without moving the theme');

$makeTheme('parent-s', '', array('css/style.css', 'js/app.js'));
$makeTheme('child-s', 'parent-s', array('css/child.css'));
$show('child-s');

/** The theme directory an asset URL points at, through the long-standing public helper. */
$asset = static function (string $file) {
    $url   = osc_current_web_theme_url($file);
    $parts = explode('/themes/', $url, 2);

    return count($parts) === 2 ? $parts[1] : $url;
};

pin('a file the child ships comes from the child', 'child-s/css/child.css', $asset('css/child.css'));
pin('a file only the parent ships comes from the parent', 'parent-s/css/style.css', $asset('css/style.css'));

// Resolving used to run through setParentTheme(), which switches the active theme for the
// rest of the request -- so one parent-only asset sent every later lookup to the parent,
// and the child's own stylesheet came back as a 404 under the parent's directory.
pin('resolving a parent asset leaves the active theme alone', 'child-s', WebThemes::getInstance()->getCurrentTheme());
pin('the child is still the child afterwards', 'child-s/css/child.css', $asset('css/child.css'));

pin('a file neither ships stays on the child, so the 404 names the right theme',
    'child-s/css/nothing.css', $asset('css/nothing.css'));
pin('the styles helper walks too', 'parent-s/css/style.css', osc_current_web_theme_styles_url('style.css')
    ? explode('/themes/', osc_current_web_theme_styles_url('style.css'), 2)[1] : '');
pin('the js helper walks too', 'parent-s/js/app.js',
    explode('/themes/', osc_current_web_theme_js_url('app.js'), 2)[1]);

harness_section('Loading a parent view does not change the active theme');

$makeTheme('parent-w', '', array('footer.php'));
$makeTheme('child-w', 'parent-w', array('header.php'));
$show('child-w');

ob_start();
osc_current_web_theme_path('header.php');
$own = trim(ob_get_clean());
pin('the child renders its own view', 'child-w', $own);
pin('and is still the active theme', 'child-w', WebThemes::getInstance()->getCurrentTheme());

ob_start();
osc_current_web_theme_path('footer.php');
$inherited = trim(ob_get_clean());
pin('a view only the parent has renders from the parent', 'parent-w', $inherited);
// setParentTheme() does not describe the parent, it becomes it -- so this used to leave
// every later lookup, including the child's own assets, resolving under the parent.
pin('and the child is STILL the active theme', 'child-w', WebThemes::getInstance()->getCurrentTheme());

pin(
    'the child asset still points at the child afterwards',
    'child-w/css/x.css',
    explode('/themes/', osc_current_web_theme_url('css/x.css'), 2)[1]
);

exit(harness_result());
