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
 * The listing, page, e-mail and category editors of the admin, each drawn in a process of its own: both views
 * declare global functions of the same names, so a second include would stop.
 *
 * Call editor_database() first, then editor_screen().
 */

require_once __DIR__ . '/boot.php';
require_once __DIR__ . '/harness.php';
require_once __DIR__ . '/scratchdb.php';
require_once __DIR__ . '/seeds.php';
require_once __DIR__ . '/admin-shell.php';

/* ----------------------------------------------------------------------------
 * The fixtures. Both are the shape the controller exports to the view.
 * ------------------------------------------------------------------------- */

$GLOBALS['fixtureItem'] = array(
    'pk_i_id'            => 42,
    's_secret'           => 'sekrit42',
    'fk_i_category_id'   => 7,
    'fk_i_user_id'       => 3,
    'i_price'            => 19900000,
    'fk_c_currency_code' => 'EUR',
    's_contact_name'     => 'Ada Lovelace',
    's_contact_email'    => 'ada@example.test',
    's_contact_phone'    => '555-0100',
    'b_show_email'       => 1,
    's_ip'               => '203.0.113.7',
    'fk_c_country_code'  => 'US',
    's_country'          => 'United States',
    'fk_i_region_id'     => 12,
    's_region'           => 'California',
    'fk_i_city_id'       => 340,
    's_city'             => 'San Jose',
    'fk_i_city_area_id'  => 88,
    's_city_area'        => 'Downtown',
    's_zip'              => '95110',
    's_address'          => '1 Market Street',
    'locale'             => array(
        'en_US' => array('s_title' => 'A red bicycle', 's_description' => '<p>Barely used.</p>'),
        'es_ES' => array('s_title' => 'Una bici roja', 's_description' => '<p>Casi nueva.</p>'),
    ),
);

$GLOBALS['fixtureResources'] = array(
    array('pk_i_id' => 101, 'fk_i_item_id' => 42, 's_name' => 'front', 's_path' => 'oc-content/uploads/', 's_extension' => 'jpg'),
    array('pk_i_id' => 102, 'fk_i_item_id' => 42, 's_name' => 'side', 's_path' => 'oc-content/uploads/', 's_extension' => 'jpg'),
    array('pk_i_id' => 103, 'fk_i_item_id' => 42, 's_name' => 'rear', 's_path' => 'oc-content/uploads/', 's_extension' => 'jpg'),
);

$GLOBALS['fixturePage'] = array(
    'pk_i_id'         => 9,
    's_internal_name' => 'about-us',
    'b_indelible'     => 0,
    'b_link'          => 1,
    's_meta'          => '{"template":"landing"}',
    'locale'          => array(
        'en_US' => array('s_title' => 'About us', 's_text' => '<p>Who we are.</p>'),
        'es_ES' => array('s_title' => 'Sobre nosotros', 's_text' => '<p>Quienes somos.</p>'),
    ),
);

/** Make the database the screens are drawn from. Name it after the test. */
function editor_database(string $database): mysqli
{
    $admin = scratchdb_session($database);
    seed_locale($admin, 'en_US', 'English');
    seed_locale($admin, 'es_ES', 'Espanol');
    seed_currency($admin, 'USD', 'US Dollar');
    seed_currency($admin, 'EUR', 'Euro');
    seed_country($admin, 'US', 'United States');
    seed_country($admin, 'ES', 'Spain');
    // The ids the fixture listing names.
    foreach (array(4 => 'Vehicles', 7 => 'Bicycles') as $id => $name) {
        $admin->query('ALTER TABLE ' . DB_TABLE_PREFIX . 't_category AUTO_INCREMENT = ' . $id);
        seed_category($admin, $name, $id === 7 ? 4 : null, 'en_US', 1, 30);
    }
    seed_admin($admin);
    foreach (array(
        'language'                  => 'en_US',
        'admin_language'            => 'en_US',
        'admin_theme'               => 'modern',
        'currency'                  => 'EUR',
        'pageTitle'                 => 'Demo shop',
        'contactEmail'              => 'shop@example.test',
        'enableField#images@items'  => '1',
        'enableField#f_price@items' => '1',
        'numImages@items'           => '10',
        'title_character_length'    => '100',
        'maxSizeKb'                 => '2048',
        'allowedExt'                => 'gif,jpg,png,webp',
    ) as $name => $value) {
        osc_set_preference($name, $value);
    }

    return $admin;
}

/** The markup of one screen, drawn by tests/lib/editor-screen-child.php from that database. */
function editor_screen(string $database, string $screen): string
{
    $cmd = implode(' ', array_map('escapeshellarg', array(PHP_BINARY, __DIR__ . '/editor-screen-child.php', $database, $screen)));
    $out = (string) shell_exec($cmd . ' 2>&1');
    if (strpos($out, '<form') === false) {
        fwrite(STDERR, "rendering $screen produced no form:\n$out\n");
        exit(2);
    }

    return $out;
}

/**
 * The summary PageBlocks::summary() hands the page form, for one builder screen.
 *
 * @param string $screen One of page-builder, page-builder-draft, page-builder-empty
 *
 * @return array
 */
function builder_summary(string $screen): array
{
    $url = 'http://localhost/oc-admin/index.php?page=pages&action=blocks&id=9';
    if ($screen === 'page-builder-empty') {
        return array('count' => 0, 'blocks' => array(), 'draft' => false, 'edit_url' => $url);
    }

    return array(
        'count'    => 2,
        'blocks'   => array(
            array('name' => 'Intro <b>one</b>', 'type' => 'Heading', 'icon' => 'type-h1', 'hidden' => false),
            array('name' => 'Quiet', 'type' => 'Rich text', 'icon' => 'text-left', 'hidden' => true),
        ),
        'draft'    => $screen === 'page-builder-draft',
        'edit_url' => $url,
    );
}

/**
 * Draw one of the four screens, the way its controller draws it.
 *
 * @param string $screen One of item-add, item-edit, page-add, page-edit, email-edit, category-edit, or one of those with -off
 *
 * @return string
 */
function render_screen(string $screen): string
{
    $view = View::getInstance();
    $shop = str_contains($screen, '-shop');
    Preference::getInstance()->set('site_mode', $shop ? 'shop' : 'classifieds');

    // A shipping plugin on the typed event instead of the filter name.
    if (str_ends_with($screen, '-typedship')) {
        mindstellar\boot\CoreServices::dispatcher()->listen(mindstellar\billing\event\CartShipping::class, static function (): void {
        }, 10);
        $screen = substr($screen, 0, -10);
    }
    // A plugin that only says the cart ships nothing, as Digital Goods does.
    if (str_ends_with($screen, '-noship')) {
        osc_add_filter('cart_needs_shipping', static fn ($needs) => $needs, 10);
        $screen = substr($screen, 0, -7);
    }
    // A shipping plugin beside core's Standard delivery, so the Shipping section is drawn.
    if (str_ends_with($screen, '-shipping')) {
        osc_add_filter('cart_shipping_methods', static fn ($methods) => $methods, 10);
        $screen = substr($screen, 0, -9);
    }
    // A product with a weight and a shipping class saved.
    if (str_ends_with($screen, '-weighed')) {
        $GLOBALS['fixtureWeighed'] = true;
        $screen                    = substr($screen, 0, -8);
    }
    // A refused save: one seller field and one title error, as the controller exports them.
    if (str_ends_with($screen, '-err')) {
        $view->_exportVariableToView('editorErrors', array('contactEmail' => 'Write a full address.', 'title' => 'Add a title.'));
        $screen = substr($screen, 0, -4);
    }
    // A refused save as the listing service words it: one line per fault, each naming its
    // field by pointer, and the title per locale.
    if (str_ends_with($screen, '-refused')) {
        $view->_exportVariableToView('editorErrors', array(
            'Description too short (English).', 'Description too short (Hindi).', 'Category invalid.', 'City too short.',
            'title' => array('en_US' => 'English: this listing needs a title', 'summary' => 'Add a title in at least one language.'),
        ));
        $view->_exportVariableToView('editorErrorFields', array('/description', '/description', '/category_id', '/city'));
        $screen = substr($screen, 0, -8);
    }
    if (str_ends_with($screen, '-variants')) {
        $GLOBALS['fixtureVariants'] = true;
        $screen                     = substr($screen, 0, -9);
    }
    if (str_ends_with($screen, '-shop')) {
        $screen = substr($screen, 0, -5);
    }

    // Text written while English (US) was on; the Spanish row is there but empty.
    if ($screen === 'item-edit-off') {
        $GLOBALS['fixtureItem']['locale'] = array(
            'en_US' => array('s_title' => 'A red bicycle', 's_description' => '<p>Barely used.</p>'),
            'es_ES' => array('s_title' => '', 's_description' => ''),
        );
        $screen = 'item-edit';
    }
    if ($screen === 'email-edit-off' || $screen === 'email-edit') {
        $view->_exportVariableToView('email', array(
            'pk_i_id'         => 5,
            's_internal_name' => 'email_alert_validation',
            'locale'          => array(
                'en_US' => array('s_title' => 'Your alert', 's_text' => '<p>Confirm it.</p>'),
                'es_ES' => array('s_title' => '', 's_text' => ''),
            ),
        ));

        return html_of(static fn () => osc_current_admin_theme_path('emails/frm.php'));
    }
    if ($screen === 'category-edit-off' || $screen === 'category-edit') {
        return html_of(static function (): void {
            echo '<form>';
            CategoryForm::multilanguage_name_description(osc_get_locales(), array(
                'pk_i_id' => 12,
                'locale'  => array(
                    'en_US' => array('s_name' => 'Bikes', 's_slug' => 'bikes', 's_description' => 'Two wheels.'),
                    'es_ES' => array('s_name' => '', 's_slug' => '', 's_description' => ''),
                ),
            ));
            echo '</form>';
        });
    }

    if ($screen === 'item-add' || $screen === 'item-edit') {
        $isNew = ($screen === 'item-add');
        $view->_exportVariableToView('new_item', $isNew);
        $view->_exportVariableToView('actions', array());
        if (!$isNew) {
            $view->_exportVariableToView('item', $GLOBALS['fixtureItem']);
            $view->_exportVariableToView('resources', $GLOBALS['fixtureResources']);
        } else {
            $view->_exportVariableToView('resources', array());
            if ($shop) {
                $product = mindstellar\listing\ListingInput::productForm(0);
                if (!empty($GLOBALS['fixtureVariants'])) {
                    $product = array('hasOptions' => true, 'options' => array(array('name' => 'Size', 'values' => array('S'))), 'variants' => array(array(
                        'values' => array('S'), 'photoId' => '', 'sku' => 'T-S', 'price' => '', 'compareAt' => '', 'stock' => '', 'weight' => '', 'shippingClass' => 'bulky',
                    ))) + $product;
                }
                if (!empty($GLOBALS['fixtureWeighed'])) {
                    $product = array('weight' => '250', 'shippingClass' => 'bulky') + $product;
                }
                $view->_exportVariableToView('itemProduct', $product);
            }
        }

        return html_of(static fn () => osc_current_admin_theme_path('items/frm.php'));
    }

    // A plugin field on the page editor, so where the page_meta output lands is pinned
    // against the same rule as a core field.
    osc_add_hook('page_meta', static function () {
        echo '<input type="text" name="plugin_meta_probe" value="from-a-plugin"/>';
    });

    $page = $screen === 'page-edit' ? $GLOBALS['fixturePage'] : array();
    // Text written while English (US) was on; the Spanish row is there but empty.
    if ($screen === 'page-edit-off') {
        $page = array('locale' => array(
            'en_US' => array('s_title' => 'About us', 's_text' => '<p>Who we are.</p>'),
            'es_ES' => array('s_title' => '', 's_text' => '<p> </p>'),
        )) + $GLOBALS['fixturePage'];
    }
    if (str_starts_with($screen, 'page-builder')) {
        osc_register_page_template('builder', array('builder' => true, 'label' => 'Page builder', 'render' => static function () {}));
        $isNew = ($screen === 'page-builder-new');
        $page  = $isNew ? array() : array('s_meta' => '{"template":"builder"}') + $GLOBALS['fixturePage'];
        $view->_exportVariableToView('pageBlocks', $isNew ? null : builder_summary($screen));
    }

    $view->_exportVariableToView('templates', array('landing'));
    $view->_exportVariableToView('registeredTemplates', str_starts_with($screen, 'page-builder')
        ? array('builder' => array('builder' => true, 'label' => 'Page builder')) : array());
    $view->_exportVariableToView('page', $page);

    return html_of(static fn () => osc_current_admin_theme_path('pages/frm.php'));
}
