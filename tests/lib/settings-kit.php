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
 * For tests of declared settings pages: send a request, read what a section holds, empty the
 * pages' sections, and draw a page. Load it after boot.php; drawing also needs admin-shell.php.
 */

use mindstellar\settings\SettingsPageRegistry;

/**
 * Make $params the request.
 *
 * @param array<string,mixed> $params
 */
function settings_request(array $params): void
{
    $_GET  = array();
    $_POST = $_REQUEST = $params;
    Params::init();
}

/**
 * What is stored in a section.
 *
 * @return array<string,string> name => value
 */
function settings_stored(string $section): array
{
    return array_column(Preference::getInstance()->findBySection($section) ?: array(), 's_value', 's_name');
}

/**
 * Empty the section of every registered page, but not the site's own settings, as the next
 * request sees it: in the same one a deleted setting is still read.
 */
function settings_clear(): void
{
    $read   = new ReflectionProperty(Preference::class, 'pref');
    $values = $read->getValue(Preference::getInstance());
    foreach (array_unique(array_column(SettingsPageRegistry::getInstance()->all(), 'section')) as $section) {
        if ($section !== 'osclass') {
            Preference::getInstance()->delete(array('s_section' => $section));
            unset($values[$section]);
        }
    }
    $read->setValue(Preference::getInstance(), $values);
}

/**
 * The page as core draws it, with the stored values or with these.
 *
 * @param array<string,mixed>|null $values
 */
function settings_page_html(string $pageId, ?array $values = null): string
{
    View::getInstance()->_exportVariableToView('settings_page', osc_settings_page($pageId));
    View::getInstance()->_exportVariableToView('settings_values', $values ?? osc_settings_values($pageId));
    ob_start();
    require ABS_PATH . 'oc-includes/osclass/gui/admin/settings-page.php';

    return (string) ob_get_clean();
}

/* file end: ./tests/lib/settings-kit.php */
