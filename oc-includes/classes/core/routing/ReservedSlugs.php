<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\routing;

use mindstellar\language\LanguagePrefixes;

/**
 * URL prefixes core owns ahead of every admin-editable route, so no static page or category
 * may take one as its slug: the REST API answers `/api` and everything under it. A language's
 * URL prefix, live or kept for redirects, is held the same way, and a new prefix is checked
 * against routes, root categories and pages.
 */
final class ReservedSlugs
{
    public const PREFIXES = ['api'];

    /** First path segments no language prefix may take. */
    public const FIXED = ['api', 'sitemap', 'oc-admin', 'oc-content', 'oc-includes', 'index.php', 'robots.txt'];

    private function __construct()
    {
    }

    /**
     * Whether $slug is a reserved prefix, or starts with one and a slash.
     */
    public static function taken(string $slug): bool
    {
        $slug = strtolower(trim($slug, " \t\n\r\0\x0B/"));
        foreach (array_merge(self::PREFIXES, self::languagePrefixes()) as $prefix) {
            if ($slug === $prefix || str_starts_with($slug, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * $base, or $base with $separator and 1, 2... added while $taken says the slug is in use or
     * it is reserved.
     *
     * @param string   $base
     * @param callable $taken (string $slug): bool
     * @param string   $separator
     *
     * @return string
     */
    public static function unique(string $base, callable $taken, string $separator = '_'): string
    {
        $slug = $base;
        for ($n = 1; self::taken($slug) || $taken($slug); $n++) {
            $slug = $base . $separator . $n;
        }

        return $slug;
    }

    /**
     * Every language prefix in use: the live ones and the old ones kept for redirects.
     *
     * @return string[] lowercase
     */
    public static function languagePrefixes(): array
    {
        if (!function_exists('osc_get_preference')) {
            return [];
        }

        return LanguagePrefixes::inUse();
    }

    /**
     * What a new language prefix would collide with, or null when it is free.
     *
     * @return string|null 'fixed', 'route', 'category' or 'page'
     * @throws \mindstellar\database\DbException
     */
    public static function prefixClash(string $prefix): ?string
    {
        $prefix = strtolower(trim($prefix));
        if (in_array($prefix, self::FIXED, true)) {
            return 'fixed';
        }
        if (in_array($prefix, CoreRoutes::firstSegments(), true)) {
            return 'route';
        }
        if (\mindstellar\category\CategoryStore::rootSlugExists($prefix)) {
            return 'category';
        }
        if (in_array(CoreRoutes::firstSegment('page'), ['{PAGE_SLUG}', '{PAGE_TITLE}'], true)
            && in_array($prefix, array_map('strtolower', \mindstellar\pages\PageQuery::internalNamesStartingWith($prefix)), true)) {
            return 'page';
        }

        return null;
    }

    /**
     * Whether a URL prefix can be read from the path on this site. It cannot when a permalink
     * structure starts with a placeholder the clash check does not cover, such as {ITEM_CITY}.
     */
    public static function pathPrefixesSafe(): bool
    {
        foreach (['item', 'page', 'category'] as $name) {
            $first = CoreRoutes::firstSegment($name);
            if (preg_match('/^\{[A-Z_]+\}$/D', $first) && !in_array($first, ['{CATEGORIES}', '{PAGE_SLUG}'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The message a form shows for a language prefix that clashes with something.
     *
     * @param string $clash A value prefixClash() returned
     */
    public static function prefixMessage(string $prefix, string $clash): string
    {
        $message = match ($clash) {
            'route'    => __('"%s" is already a page address the site answers. Choose another prefix.'),
            'category' => __('"%s" is already a category. Choose another prefix.'),
            'page'     => __('"%s" is already a static page. Choose another prefix.'),
            default    => __('"%s" is a name the site keeps for itself. Choose another prefix.'),
        };

        return sprintf($message, $prefix);
    }

    /**
     * The message a form shows for a reserved slug. Pass the slug to name a language prefix.
     */
    public static function message(string $slug = ''): string
    {
        $slug = strtolower(trim($slug, " \t\n\r\0\x0B/"));
        $head = explode('/', $slug)[0];
        if ($head !== '' && in_array($head, self::languagePrefixes(), true)) {
            return sprintf(__('"%s" is used as a language prefix. Choose another address.'), $head);
        }

        return __('A slug of "api", or one starting with "api/", is reserved for the site\'s API. Choose another.');
    }

    /**
     * Static pages and categories whose slug is reserved, for System info and doctor: they
     * were saved before the prefix was reserved and their pages are not reachable. `prefixes`
     * lists language prefixes that now clash with something, and pages or categories that took
     * one before it was reserved.
     *
     * @return array{pages: string[], categories: string[], prefixes: string[]}
     */
    public static function conflicts(): array
    {
        // The query narrows to names starting with the prefix; taken() decides.
        $pages      = array_filter(\mindstellar\pages\PageQuery::internalNamesStartingWith('api'), [self::class, 'taken']);
        $categories = array_filter(\mindstellar\category\CategoryStore::slugsStartingWith('api'), [self::class, 'taken']);

        $prefixes = [];
        foreach (self::languagePrefixes() as $prefix) {
            $clash = self::prefixClash($prefix);
            if ($clash !== null) {
                $prefixes[] = $prefix . ' (' . $clash . ')';
            }
            foreach (\mindstellar\pages\PageQuery::internalNamesStartingWith($prefix) as $name) {
                if (self::taken($name)) {
                    $prefixes[] = $name . ' (page)';
                }
            }
            foreach (\mindstellar\category\CategoryStore::slugsStartingWith($prefix) as $slug) {
                if (self::taken($slug)) {
                    $prefixes[] = $slug . ' (category)';
                }
            }
        }

        return [
            'pages'      => array_values(array_unique($pages)),
            'categories' => array_values(array_unique($categories)),
            'prefixes'   => array_values(array_unique($prefixes)),
        ];
    }
}
