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

namespace mindstellar\image;

use mindstellar\admin\AdminNotices;
use mindstellar\listing\PhotoRebuild;
use mindstellar\theme\ThemeFunctions;
use mindstellar\theme\ThemeSupports;

/**
 * The photo sizes a theme suggests with osc_add_theme_support('image-sizes', ['preview' => '960x720', ...]).
 * Core changes the site's sizes only when the admin adopts them, or on a site with no listing photos yet.
 */
final class ImageSizes
{
    /** The theme support feature name. */
    public const FEATURE = 'image-sizes';

    /** Set after a theme switch whose suggestion differs from the site's sizes. */
    public const NOTE = 'image_sizes_note';

    /** The admin check's id in the bell. */
    public const CHECK_ID = 'media:image_sizes';

    /** Each size a theme may suggest => the preference that holds it. */
    public const PREFERENCES = array(
        'thumbnail' => 'dimThumbnail',
        'preview'   => 'dimPreview',
        'normal'    => 'dimNormal',
    );

    /**
     * What the active theme suggests, the child's value per size over its parent's. Empty on API
     * requests, which never load the theme.
     *
     * @return array<string,string> size name => 'WxH'
     */
    public static function suggested(): array
    {
        $supports = ThemeSupports::getInstance();

        return self::ordered(self::valid($supports->get(self::FEATURE)) + self::valid($supports->inherited(self::FEATURE)));
    }

    /**
     * The well-formed sizes in a declaration: known names only, values as WIDTHxHEIGHT.
     *
     * @param mixed $declared
     *
     * @return array<string,string>
     */
    public static function valid($declared): array
    {
        if (!is_array($declared)) {
            return array();
        }
        $sizes = array();
        foreach (self::PREFERENCES as $name => $preference) {
            $value = $declared[$name] ?? null;
            if (!is_string($value)) {
                continue;
            }
            try {
                [$width, $height] = Processor::parseSize($value);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            $sizes[$name] = $width . 'x' . $height;
        }

        return $sizes;
    }

    /**
     * The site's sizes now.
     *
     * @return array<string,string>
     */
    public static function current(): array
    {
        $sizes = array();
        foreach (self::PREFERENCES as $name => $preference) {
            $sizes[$name] = strtolower(trim((string) \osc_get_preference($preference)));
        }

        return $sizes;
    }

    /**
     * The suggested sizes the site does not use yet.
     *
     * @param array<string,string>|null $suggested null reads the active theme
     *
     * @return array<string,string>
     */
    public static function differing(?array $suggested = null): array
    {
        $current = self::current();

        return array_filter(
            $suggested ?? self::suggested(),
            static fn (string $size, string $name): bool => ($current[$name] ?? '') !== $size,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Write the suggested sizes as the site's and clear the switch note. Photos keep their files
     * until Regenerate.
     *
     * @param array<string,string>|null $sizes null takes the active theme's suggestion
     *
     * @return bool whether any size changed
     */
    public static function apply(?array $sizes = null): bool
    {
        $changed = self::differing(self::valid($sizes ?? self::suggested()));
        foreach ($changed as $name => $size) {
            \osc_set_preference(self::PREFERENCES[$name], $size);
        }
        self::clearNote();

        return $changed !== array();
    }

    /**
     * A theme switch: a site with no listing photos, or one being installed, takes the new
     * theme's sizes at once and rebuilds any photos it has. Any other site gets a note and keeps its sizes.
     *
     * @param mixed $theme
     */
    public static function activated($theme): void
    {
        $theme = (string) $theme;
        $paths = array();
        foreach (array($theme, $theme === '' ? '' : \WebThemes::getInstance()->parentOf($theme)) as $slug) {
            if ($slug !== '') {
                $paths[] = \osc_themes_path() . $slug . '/functions.php';
            }
        }
        $suggested = self::readFrom($paths);
        $photos = $suggested !== array() && self::hasPhotos();
        if ($suggested !== array() && (defined('OSC_INSTALLING') || !$photos)) {
            $before = PhotoRebuild::settings();
            self::apply($suggested);
            if ($photos) {
                PhotoRebuild::afterSizeChange($before);
            }

            return;
        }
        // A declaration this cannot read still sets the note; noteShown() checks the running theme.
        if ($suggested !== array() && self::differing($suggested) === array()) {
            self::clearNote();
        } elseif (\osc_get_preference(self::NOTE) !== '1') {
            \osc_set_preference(self::NOTE, '1');
        }
    }

    /**
     * The sizes these functions.php files declare as literals, without running them. The first
     * file wins per size, so list the child before its parent.
     *
     * @param string[] $paths
     *
     * @return array<string,string>
     */
    public static function readFrom(array $paths): array
    {
        $sizes = array();
        foreach ($paths as $path) {
            $sizes += self::valid(ThemeFunctions::arraySupport($path, self::FEATURE));
        }

        return self::ordered($sizes);
    }

    /**
     * Whether the bell shows "Your new theme suggests other photo sizes".
     */
    public static function noteShown(): bool
    {
        return \osc_get_preference(self::NOTE) === '1' && self::differing() !== array();
    }

    /**
     * Forget the switch note once the site uses every suggested size.
     */
    public static function clearNoteIfAdopted(): void
    {
        if (self::differing() === array()) {
            self::clearNote();
        }
    }

    /**
     * Forget the switch note.
     */
    public static function clearNote(): void
    {
        if ((string) \osc_get_preference(self::NOTE) !== '') {
            \osc_set_preference(self::NOTE, '');
        }
    }

    /**
     * Add the switch note to the admin bell, for administrators only.
     */
    public static function register(?AdminNotices $notices = null): void
    {
        ($notices ?? AdminNotices::getInstance())->addCheck(
            array(
                'id'         => self::CHECK_ID,
                'type'       => 'info',
                'text'       => static fn (): string => __('Your new theme suggests other photo sizes.'),
                'link'       => \osc_admin_base_url(true) . '?page=settings&action=media',
                'link_label' => static fn (): string => __('Media settings'),
                'menu'       => 'media',
                'submenu'    => 'media_settings',
            ),
            static fn (): bool => self::noteShown()
        );
    }

    private static function hasPhotos(): bool
    {
        return (int) \ItemResource::getInstance()->countResources() > 0;
    }

    /**
     * @param array<string,string> $sizes
     *
     * @return array<string,string> in thumbnail, preview, normal order
     */
    private static function ordered(array $sizes): array
    {
        return array_intersect_key(array_merge(self::PREFERENCES, $sizes), $sizes);
    }
}
