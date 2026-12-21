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
