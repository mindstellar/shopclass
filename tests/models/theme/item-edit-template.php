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
 * The listing edit page picks its view like osc_locate_template() says: a theme with only
 * item-post.php edits with it, and a theme that ships item-edit.php edits with that one.
 *
 * Usage:  php tests/models/theme/item-edit-template.php      (standalone, own scratch database)
 *         php tests/run-models.php item-edit-template   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/scratchdb.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

/** The real edit page, with the view only named. */
final class ItemEditPage extends CWebItem
{
    use StopsAtRedirect;

    public string $drawn = '';

    public function doView($file)
    {
        $this->drawn = (string) $file;
    }
}

$admin = scratchdb_session('osc_models_item_edit_template');
// A shop's public form edits no listing.
scratchdb_pin_site_mode($admin, 'classifieds');
seed_locale($admin);
seed_country($admin);
seed_currency($admin);
$cat   = seed_category($admin, 'Edit');
$owner = seed_user($admin, 'et_owner', 'et_owner@example.test');
$item  = seed_item($admin, $cat, $owner, 'Edited listing');
osc_set_preference('enabled_users', '1', 'osclass', 'BOOLEAN');
osc_reset_preferences();

/** A theme folder holding exactly $views. */
$makeTheme = static function (string $theme, array $views): void {
    $dir = CONTENT_PATH . 'themes/' . $theme . '/';
    @mkdir($dir, 0777, true);
    file_put_contents($dir . 'index.php', "<?php\n/*\nTheme Name: $theme\n*/\n");
    foreach ((array) glob($dir . '*.php') as $file) {
        if (basename($file) !== 'index.php') {
            unlink($file);
        }
    }
    foreach ($views as $view) {
        file_put_contents($dir . $view, '<?php /* fixture */');
    }
};
/** The view the edit page of the listing hands to doView() under $theme. */
$viewFor = static function (string $theme) use ($item, $owner): string {
    WebThemes::getInstance()->setCurrentTheme($theme);
    test_sign_in_user(User::getInstance()->findByPrimaryKey($owner));
    $_GET = $_REQUEST = array('page' => 'item', 'action' => 'item_edit', 'id' => (string) $item);
    $_POST = array();
    Params::init();
    $page = new ItemEditPage();
    test_request(static fn () => $page->doModel(), 'pubMessages');

    return basename($page->drawn);
};

harness_section('editing falls back to the publishing form');

$makeTheme('storefront', array());
$makeTheme('postonly', array('item-post.php'));
$makeTheme('both', array('item-edit.php', 'item-post.php'));
pin('a theme that ships only item-post.php edits with it', 'item-post.php', $viewFor('postonly'));
pin('a theme that ships item-edit.php edits with that one, first', 'item-edit.php', $viewFor('both'));

test_sign_in_user(null);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
