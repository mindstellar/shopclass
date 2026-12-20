<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin;

use AdminThemes;

/**
 * Finds the sign-in screens: the site's default admin theme if it has all five
 * files under login/, otherwise Modern's whole set. A per-admin theme choice never changes it.
 *
 * Each file runs in its own scope and reads one array, $login. Values are raw: the
 * theme escapes what it prints.
 */
final class LoginParts
{
    public const FRAME        = 'login/frame.php';
    public const SIGN_IN      = 'login/sign-in.php';
    public const FORGOT       = 'login/forgot.php';
    public const NEW_PASSWORD = 'login/new-password.php';
    public const TWO_FACTOR   = 'login/two-factor.php';

    /** Screen name => form file. */
    private const FORMS = array(
        'sign-in'      => self::SIGN_IN,
        'forgot'       => self::FORGOT,
        'new-password' => self::NEW_PASSWORD,
        'two-factor'   => self::TWO_FACTOR,
    );

    /** The theme folder (with trailing slash) whose set is used. */
    public static function dir(): string
    {
        $themes = osc_admin_base_path() . 'themes/';
        $dir    = $themes . AdminThemes::themeOrModern((string) osc_admin_theme()) . '/';
        foreach (array_merge(array(self::FRAME), array_values(self::FORMS)) as $file) {
            if (!is_file($dir . $file)) {
                return $themes . AdminThemes::FALLBACK_THEME . '/';
            }
        }

        return $dir;
    }

    /**
     * Print one screen inside the frame.
     *
     * @param string               $screen sign-in, forgot, new-password or two-factor
     * @param array<string,mixed>  $vars   extra keys for the screen; title, url and image skip their filter when given
     */
    public static function render(string $screen, array $vars = array()): void
    {
        if (!isset(self::FORMS[$screen])) {
            throw new \InvalidArgumentException('Unknown login screen: ' . $screen);
        }
        $dir   = self::dir();
        $vars['title'] ??= osc_apply_filter('login_admin_title', 'Shopclass');
        $vars['url']   ??= osc_apply_filter('login_admin_url', \mindstellar\utility\ProjectLinks::REPOSITORY);
        $vars['image'] ??= osc_apply_filter('login_admin_image', osc_admin_base_url() . 'images/shopclass-logo.svg');
        $login = array(
            'screen'       => $screen,
            'form'         => $dir . self::FORMS[$screen],
            'screen_title' => self::screenTitle($screen),
            'theme_url'    => osc_admin_base_url() . 'themes/' . basename(rtrim($dir, '/')) . '/',
            'action'       => osc_admin_base_url(true),
            'sign_in_url'  => osc_admin_base_url(true) . '?page=login',
            'recover_url'  => osc_admin_base_url(true) . '?page=login&action=recover',
            'site_url'     => osc_base_url(),
            'site_name'    => osc_page_title(),
        ) + $vars;

        (static function (string $frame, array $login): void {
            require $frame;
        })($dir . self::FRAME, $login);
    }

    private static function screenTitle(string $screen): string
    {
        return match ($screen) {
            'forgot'       => __('Lost your password'),
            'new-password' => __('Change your password'),
            'two-factor'   => __('Two-step sign-in'),
            default        => __('Log in'),
        };
    }
}
