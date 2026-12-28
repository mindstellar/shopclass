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

    private bool $inherits = false;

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

    /** Extra class names for an existing class attribute, including the separating space; '' for a part this version does not know. */
    public function classFor(string $part): string
    {
        return $this->classes[$part] ?? '';
    }

    /** False for a feature this version does not know. */
    public function supports(string $feature): bool
    {
        return in_array($feature, $this->features, true);
    }

    /** The theme name if its folder exists and its theme.json, when it has one, is valid; otherwise Modern. */
    public static function themeOrModern(string $theme): string
    {
        $dir = osc_admin_base_path() . 'themes/' . $theme . '/';

        return self::isSlug($theme) && is_dir($dir) && (!is_file($dir . 'theme.json') || self::manifest($theme) !== null)
            ? $theme : self::FALLBACK_THEME;
    }

    /**
     * The name and version in theme.json, or null without a valid one.
     *
     * @param string|null $theme a theme folder; null for the theme in use
     * @return array{name:string,version:string}|null
     */
    public static function themeInfo(?string $theme = null): ?array
    {
        $manifest = self::manifest($theme ?? basename((string) self::getInstance()->getCurrentThemePath()));

        return $manifest === null ? null : ['name' => $manifest['name'], 'version' => $manifest['version']];
    }

    /**
     * The themes an admin can choose besides Modern. Empty when the site uses a theme without theme.json.
     *
     * @return array<string,array{name:string,version:string}> keyed by theme folder
     */
    public static function choices(): array
    {
        $themes = [];
        foreach (scandir(osc_admin_base_path() . 'themes') ?: [] as $theme) {
            $info = $theme === self::FALLBACK_THEME ? null : self::themeInfo($theme);
            if ($info !== null) {
                $themes[$theme] = $info;
            }
        }
        $site = self::themeOrModern((string) osc_admin_theme());

        return $site === self::FALLBACK_THEME || isset($themes[$site]) ? $themes : [];
    }

    /**
     * The first theme to offer the signed-in admin on Modern's dashboard.
     *
     * @return array{theme:string,name:string,version:string}|null
     */
    public static function offer(): ?array
    {
        if (self::getInstance()->getCurrentThemePath() !== self::fallbackPath()) {
            return null;
        }
        foreach (self::choices() as $theme => $info) {
            if (osc_get_preference(osc_logged_admin_id() . ':' . $theme, 'admin_layout_later') !== $info['version']) {
                return ['theme' => (string) $theme] + $info;
            }
        }

        return null;
    }

    private static function isSlug(string $theme): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $theme) === 1;
    }

    /** @return array{name:string,version:string,parent:?string}|null */
    private static function manifest(string $theme): ?array
    {
        $dir = osc_admin_base_path() . 'themes/' . $theme . '/';
        if (!self::isSlug($theme) || !is_file($dir . 'theme.json')) {
            return null;
        }
        $data = json_decode((string) file_get_contents($dir . 'theme.json'), true);
        if (!is_array($data)) {
            return null;
        }
        $name     = is_string($data['name'] ?? null) ? trim($data['name']) : '';
        $version  = is_string($data['version'] ?? null) ? trim($data['version']) : '';
        $parent   = $data['parent'] ?? null;
        $requires = $data['requires'] ?? [];
        if ($name === '' || $version === '' || !in_array($parent, [null, self::FALLBACK_THEME], true) || !is_array($requires)) {
            return null;
        }
        foreach ($requires as $file) {
            if (!is_string($file) || !self::isInside($file) || !is_file($dir . $file)) {
                return null;
            }
        }

        return ['name' => $name, 'version' => $version, 'parent' => $parent];
    }

    private static function isInside(string $file): bool
    {
        return $file !== '' && !str_contains($file, '..') && !str_starts_with($file, '/');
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
        if (!self::isInside($file)) {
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
     * Selects the signed-in admin's own theme, else the site's. The page to change it always uses Modern.
     */
    public function __construct()
    {
        parent::__construct();
        $theme = osc_admin_theme();
        if (defined('OC_ADMIN') && OC_ADMIN && Params::getParamString('page') !== 'login') {
            $themes = self::choices();
            if ($themes !== [] && osc_is_admin_user_logged_in()) {
                $own = Params::getParamString('action') === 'admin_layout'
                    ? self::FALLBACK_THEME : (string) osc_get_preference((string) osc_logged_admin_id(), 'admin_layout');
                if ($own === self::FALLBACK_THEME || isset($themes[$own])) {
                    $theme = $own;
                }
            }
        }
        $this->setCurrentTheme($theme);
    }

    /** The path of a theme file. A theme with Modern as its parent gets Modern's file for one it does not have. */
    public function filePath(string $file): string
    {
        return ($this->isInherited($file) ? self::fallbackPath() : $this->theme_path) . $file;
    }

    /** The URL of a theme file, found like filePath(). */
    public function fileUrl(string $file): string
    {
        return ($this->isInherited($file) ? osc_admin_base_url() . 'themes/' . self::FALLBACK_THEME . '/' : $this->theme_url) . $file;
    }

    /** A folder counts as missing: plugins add the name of one of Modern's files to it. */
    private function isInherited(string $file): bool
    {
        return $this->inherits && !is_file($this->theme_path . $file);
    }

    /** @return string */
    public function getCurrentThemeStyles()
    {
        return $this->fileUrl('css/');
    }

    /** @return string */
    public function getCurrentThemeJs()
    {
        return $this->fileUrl('js/');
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
        $this->inherits     = (self::manifest($name)['parent'] ?? null) === self::FALLBACK_THEME;
    }
}

/* file end: ./oc-includes/osclass/AdminThemes.php */
