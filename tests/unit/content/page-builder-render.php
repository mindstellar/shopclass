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
 * Pins how core.page_builder renders when the active theme ships no
 * template-widgets.php.
 *
 * It used to call the theme's root header.php and footer.php. Neither is part of
 * core's view-filename contract: storefront has no root header.php at all, and
 * shopclass's carries site chrome only — the document head lives in each view.
 * So a page built from blocks shipped as a fragment with no <head>: no title, no
 * description, no canonical, no robots meta, on every theme. The blocks now go
 * through the theme's page.php, which the contract does guarantee.
 *
 * The themes are small folders in the temporary site, whose views note that they ran.
 *   php tests/unit/content/page-builder-render.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

// Themes in the temporary site: one with no canvas whose views note that they ran, one with a canvas, and a child of it.
$themes = osc_themes_path();
foreach (array('plain', 'withcanvas', 'withcanvas-child') as $name) {
    mkdir($themes . $name);
}
foreach (array('page.php', 'header.php', 'footer.php') as $view) {
    file_put_contents($themes . 'plain/' . $view, "<?php \$GLOBALS['rendered'][] = '$view';\n");
}
file_put_contents($themes . 'plain/index.php', "<?php\n/*\nTheme Name: plain\n*/\n");
file_put_contents($themes . 'withcanvas/index.php', "<?php\n/*\nTheme Name: withcanvas\n*/\n");
file_put_contents($themes . 'withcanvas/template-widgets.php', "<?php \$GLOBALS['ownCanvas'] = true;\n");
file_put_contents($themes . 'withcanvas-child/index.php', "<?php\n/*\nTheme Name: Child\nParent Theme: withcanvas\n*/\n");
/** Show a theme as the one on screen. */
$showTheme = static function (string $name): void {
    test_instance(WebThemes::class, null);
    WebThemes::getInstance()->setCurrentTheme($name);
};
$showTheme('plain');
// The page's blocks: one heading whose text the page output must carry.
test_instance(Widget::class, new class () extends Widget {
    public function findByLocation($location)
    {
        return array(array('pk_i_id' => '1', 's_location' => $location, 's_type' => 'core.heading', 's_config' => '{"text":"BLOCKS"}', 's_content' => '', 's_description' => '', 'e_kind' => 'html', 'i_order' => '0'));
    }
});
View::getInstance()->_exportVariableToView('page', array('pk_i_id' => '42'));
Styles::getInstance()->addStyle('osc-page-blocks', 'https://assets.test/page-blocks.css');
Styles::getInstance()->removeFromQueue('osc-page-blocks');
$GLOBALS['rendered'] = array();

$spec = osc_page_template('core.page_builder');

harness_section('the template is registered unconditionally');

check('core.page_builder exists with no plugin installed', is_array($spec), gettype($spec));
check('it is marked as a builder', !empty($spec['builder']));

harness_section('with no theme canvas, the blocks go through the theme page view');

$GLOBALS['rendered'] = array();
($spec['render'])(array('pk_i_id' => 42));

pin('page.php is the view rendered', array('page.php'), $GLOBALS['rendered']);
check(
    'header.php / footer.php are NOT called — neither is contract, and that lost the <head>',
    !in_array('header.php', $GLOBALS['rendered'], true)
        && !in_array('footer.php', $GLOBALS['rendered'], true),
    implode(',', $GLOBALS['rendered'])
);

harness_section('the blocks reach the view as the page text');

pin('the block layout stylesheet is queued', array('https://assets.test/page-blocks.css'), Styles::getInstance()->getStyles());
check('a static_page_text filter is registered', osc_apply_filter('static_page_text', 'ORIGINAL', '') !== 'ORIGINAL');
$text = osc_apply_filter('static_page_text', 'ORIGINAL', '');
check('the canvas replaces the editor text', strpos($text, 'BLOCKS') !== false, $text);
check('wrapped for styling', strpos($text, '<div class="page-builder">') === 0, $text);
check(
    'no <h1> of its own — page.php already prints the title, and two would be wrong',
    stripos($text, '<h1') === false,
    $text
);

harness_section('a theme that ships its own canvas still owns the page');

$GLOBALS['rendered']  = array();
$GLOBALS['ownCanvas'] = false;

$showTheme('withcanvas');
($spec['render'])(array('pk_i_id' => 42));
check('the theme file is required instead', $GLOBALS['ownCanvas'] === true);
pin('and no core view is rendered', array(), $GLOBALS['rendered']);

harness_section('a child theme uses its parent\'s canvas');

$GLOBALS['rendered']  = array();
$GLOBALS['ownCanvas'] = false;
$showTheme('withcanvas-child');
($spec['render'])(array('pk_i_id' => 42));
check('the parent\'s template-widgets.php is required', $GLOBALS['ownCanvas'] === true);
pin('and no core view is rendered', array(), $GLOBALS['rendered']);

exit(harness_result());

/* file end: ./tests/unit/content/page-builder-render.php */
