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
 * Shared set-up for the customiser and widget tests and the preview child: the real helpers and a
 * theme that declares a customiser. Load boot.php first, and define OC_ADMIN before it.
 */

namespace mindstellar\settings {

    // CLI has no real uploads; SettingsImage calls this unqualified, so the namespaced stub wins.
    function is_uploaded_file($file): bool
    {
        return is_string($file) && is_file($file);
    }
}

namespace {

    // A theme folder for Aisle in the temporary site, and the theme declares its widgets and settings as Aisle does.
    if (!is_dir(osc_themes_path() . 'aisle')) {
        mkdir(osc_themes_path() . 'aisle');
        file_put_contents(osc_themes_path() . 'aisle/index.php', "<?php\n/*\nTheme Name: aisle\n*/\n");
        test_instance(WebThemes::class, null);
    }
    osc_add_filter('page_cache_purge_enabled', static fn () => false);
    osc_add_theme_support('widget_locations', array('home' => 'Home page', 'footer' => 'Footer'));
    osc_register_widget('aisle.hero', array(
        'label'  => 'Hero',
        'fields' => array(
            array('name' => 'title', 'label' => 'Title', 'type' => 'text'),
            array('name' => 'layout', 'label' => 'Layout', 'type' => 'select', 'default' => 'grid', 'options' => array('grid' => 'Grid', 'rail' => 'Rail')),
            array('name' => 'image', 'label' => 'Image', 'type' => 'image'),
        ),
        'render' => static function ($config, $row) {
            echo '<hero ' . ($row['s_key'] ?? $row['pk_i_id']) . '>' . osc_esc_html($config['title'] ?? '') . '</hero>';
        },
    ));
    osc_register_widget('aisle.promise', array(
        'label'  => 'Promise',
        'fields' => array(array('name' => 'text', 'label' => 'Text', 'type' => 'text')),
        'render' => static function ($config) {
            echo '<promise>' . osc_esc_html($config['text'] ?? '') . '</promise>';
        },
    ));
    osc_register_widget('aisle.banner', array(
        'label'  => 'Banner',
        'fields' => array(
            array('name' => 'heading', 'label' => 'Heading', 'type' => 'text', 'translate' => true, 'default' => 'Sale'),
            array('name' => 'text', 'label' => 'Text', 'type' => 'richtext', 'translate' => true),
            array('name' => 'button_url', 'label' => 'Link', 'type' => 'text'),
            array('name' => 'count', 'label' => 'Count', 'type' => 'number', 'translate' => true),
        ),
        'render' => static function ($config) {
            echo '<banner>' . osc_esc_html($config['heading'] ?? '') . '|' . ($config['text'] ?? '') . '</banner>';
        },
    ));
    osc_register_widget('other.thing', array('label' => 'Other', 'render' => static function () {
        echo '<other>';
    }));
    osc_register_settings_page('aisle', array(
        'title'  => 'Aisle',
        'menu'   => '',
        'fields' => array(
            array('name' => 'brand', 'label' => 'Brand colour', 'type' => 'select', 'default' => 'raspberry',
                  'options' => array('raspberry' => 'Raspberry', 'ocean' => 'Ocean')),
            array('name' => 'footer_note', 'label' => 'Footer note', 'type' => 'text', 'maxlength' => 20),
            array('name' => 'logo', 'label' => 'Logo', 'type' => 'image'),
            array('name' => 'api_key', 'label' => 'Key', 'type' => 'secret', 'write_only' => true),
            array('name' => 'hero_title', 'label' => 'Old headline', 'type' => 'text'),
            array('name' => 'announcement', 'label' => 'Announcement', 'type' => 'text', 'translate' => true, 'maxlength' => 20),
        ),
    ));

    /** The declaration Aisle makes, with a few things the spec must drop. */
    function customiser_kit_declare(array $overrides = array()): void
    {
        osc_add_theme_support('customiser', array_replace(array(
            'locations' => array(
                'home'    => array('label' => 'Home page', 'types' => array('aisle.hero', 'aisle.promise', 'no.such.type'), 'preview' => WEB_PATH),
                'nowhere' => array('label' => 'Not declared', 'types' => array('aisle.hero')),
            ),
            'settings'  => array('page' => 'aisle', 'fields' => array('brand', 'footer_note', 'logo', 'api_key', 'missing')),
            'swatches'  => array('brand' => array('raspberry' => '#C81F5E', 'ocean' => 'red;background:url(x)')),
            'live'      => array('brand' => 'data-brand', 'footer_note' => 'onclick'),
        ), $overrides));
    }
}
