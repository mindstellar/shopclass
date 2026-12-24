<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Class AdminThemes
 */
class AdminThemes extends Themes
{
    use \mindstellar\base\SharedInstance;

    public const FALLBACK_THEME = 'modern';

    /**
     * Features change markup independently of the theme's CSS classes.
     * - folded-columns copies secondary values into the row title at narrow widths.
     * - full-titles keeps complete listing names. listing-tabs supplies the status views.
     * - listing-editor lets the theme arrange the listing form and its actions.
     * - record-rows groups the user email and username and page slug with the title,
     *   renders order buttons, sortable headings and date controls for folded columns.
     * - order-stages draws the fulfilment steps. menu-groups draws section labels.
     * - header-actions supplies the Messages settings
     *   and Forms add controls in the header in place of their inline copies.
     * - builder-links, profile-sections and language-sections use grouped controls.
     * - empty-headings uses heading elements. empty-actions offers the comments settings link.
     * - single-page-counts keeps the range on short lists. footer-page-size moves
     *   the toolbar selector to the next pager. filter-tabs uses current-page links.
     * - mode-chart-labels uses the site's listing name for the statistics series.
     */
    private const FEATURES = [
        'folded-columns', 'full-titles', 'listing-tabs', 'listing-editor', 'order-stages',
        'record-rows', 'menu-groups', 'header-actions', 'empty-actions', 'mode-chart-labels', 'builder-links', 'profile-sections',
        'language-sections', 'empty-headings', 'single-page-counts', 'footer-page-size', 'filter-tabs',
    ];

    private const PARTS = [
        'panel', 'field', 'error', 'hint', 'input', 'table', 'title', 'toolbar', 'dialog',
        'save', 'status', 'button', 'switch', 'editor', 'comment-editor', 'messages', 'empty', 'link', 'pager', 'page-number',
        'views', 'view', 'current-view', 'record', 'record-title', 'record-meta', 'sort-links', 'progress',
    ];

    /** @var array<string,string> */
    private array $classes = [];

    /** @var list<string> */
    private array $features = [];

    /** @param array{features?:list<string>,classes?:array<string,string>} $options */
    public function declare(array $options): void
    {
        // A newer theme may declare features this version cannot use.
        $this->features = array_values(array_intersect(self::FEATURES, $options['features'] ?? []));
        $this->classes = [];
        foreach (self::PARTS as $part) {
            $class = trim($options['classes'][$part] ?? '');
            if ($class !== '' && preg_match('/^[a-zA-Z0-9_ -]+$/D', $class)) {
                $this->classes[$part] = ' ' . $class;
            }
        }
    }

    /** Extra class names for an existing class attribute, including the separating space. */
    public function classFor(string $part): string
    {
        if (!in_array($part, self::PARTS, true)) {
            throw new InvalidArgumentException('Unknown admin theme part ' . $part);
        }

        return $this->classes[$part] ?? '';
    }

    public function supports(string $feature): bool
    {
        if (!in_array($feature, self::FEATURES, true)) {
            throw new InvalidArgumentException('Unknown admin theme feature ' . $feature);
        }

        return in_array($feature, $this->features, true);
    }

    /** The theme name if its folder exists, otherwise Modern. */
    public static function themeOrModern(string $theme): string
    {
        return preg_match('/^[A-Za-z0-9_-]+$/', $theme) === 1 && is_dir(osc_admin_base_path() . 'themes/' . $theme . '/') ? $theme : self::FALLBACK_THEME;
    }

    /** Modern's folder, with a trailing slash. */
    public static function fallbackPath(): string
    {
        return osc_admin_base_path() . 'themes/' . self::FALLBACK_THEME . '/';
    }

    /**
     * The path of a theme file in the current theme, else in Modern, else null.
     */
    public static function partPath(string $file): ?string
    {
        if ($file === '' || str_contains($file, '..') || str_starts_with($file, '/')) {
            return null;
        }
        foreach (array(self::getInstance()->getCurrentThemePath(), self::fallbackPath()) as $dir) {
            $path = is_string($dir) && $dir !== '' ? rtrim($dir, '/') . '/' . $file : '';
            if ($path !== '' && is_file($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Selects the admin theme configured in preferences.
     */
    public function __construct()
    {
        parent::__construct();
        $this->setCurrentTheme(osc_admin_theme());
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance()
    {
        return self::getInstance();
    }

    /**
     * Point theme_url at the admin theme directory, or at Modern when the theme is missing.
     *
     * @return void
     */
    public function setCurrentThemeUrl()
    {
        $this->theme_url = osc_admin_base_url() . 'themes/' . self::themeOrModern((string) $this->theme) . '/';
    }

    /**
     * Point theme_path at the admin theme directory, or at Modern when the theme is missing.
     *
     * @return void
     */
    public function setCurrentThemePath()
    {
        $name               = self::themeOrModern((string) $this->theme);
        $this->theme_exists = $name === $this->theme;
        $this->theme_path   = osc_admin_base_path() . 'themes/' . $name . '/';
    }
}

/* file end: ./oc-includes/osclass/AdminThemes.php */
