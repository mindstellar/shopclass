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

namespace mindstellar\cache;

use mindstellar\language\LanguagePrefixes;
use mindstellar\language\RequestLocale;
use mindstellar\pages\PageQuery;
use mindstellar\routing\ReservedSlugs;

/**
 * The public URLs a change makes stale, in every enabled language, for page-cache purge plugins.
 * Each URL is built by core's own helpers in that language, so it matches the cache key exactly:
 * a path prefix with friendly URLs on, `lang=` in the query with them off.
 */
final class PurgeUrls
{
    /** Whether a language goes in the path, as the page links build it; read once per each() run. */
    private static ?bool $friendly = null;

    private static ?LanguagePrefixes $prefixes = null;

    /**
     * The enabled web languages, the default first.
     *
     * @return list<string>
     */
    public static function languages(): array
    {
        $default = (string) osc_language();
        $codes   = [$default];
        foreach (osc_get_locales() as $locale) {
            $code = (string) ($locale['pk_c_code'] ?? '');
            if ($code !== '' && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }

        return $codes;
    }

    /**
     * The front page in every language.
     *
     * @return list<string>
     */
    public static function home(): array
    {
        return self::each(static fn (): array => [self::root()]);
    }

    /**
     * A listing in every language, each with its title in that language, plus the front page,
     * its category and its seller's profile.
     *
     * @param array<string,mixed> $item the listing row; its texts under `locale` when loaded
     *
     * @return list<string>
     */
    public static function item(array $item): array
    {
        $id       = (int) ($item['pk_i_id'] ?? 0);
        $category = (int) ($item['fk_i_category_id'] ?? 0);
        $user     = (int) ($item['fk_i_user_id'] ?? 0);

        return self::each(static function (string $code) use ($item, $id, $category, $user): array {
            $urls = [self::root()];
            if ($category > 0) {
                $urls[] = (string) osc_search_url(['sCategory' => $category]);
            }
            if ($user > 0) {
                $urls[] = (string) osc_user_public_profile_url($user);
            }
            if ($id <= 0) {
                return $urls;
            }
            $titles = self::titles($item, $code);
            if ($titles === []) {
                $urls[] = (string) osc_item_url_ns($id, $code);
            }
            foreach ($titles as $title) {
                $urls[] = (string) osc_item_url_from_item(['s_title' => $title] + $item, $code);
            }

            return $urls;
        });
    }

    /**
     * The titles a listing's URL in $code can carry: its own text, else any text it has, since
     * which one stands in depends on the page that links it.
     *
     * @param array<string,mixed> $item
     *
     * @return list<string>
     */
    private static function titles(array $item, string $code): array
    {
        $texts = is_array($item['locale'] ?? null) ? $item['locale'] : [];
        $own   = $texts[$code]['s_title'] ?? null;
        if (is_string($own) && $own !== '') {
            return [$own];
        }
        $titles = array_column($texts, 's_title');
        if (is_string($item['s_title'] ?? null)) {
            $titles[] = $item['s_title'];
        }

        return array_values(array_unique(array_filter($titles, static fn ($t): bool => is_string($t) && $t !== '')));
    }

    /**
     * A static page in every language, each with its title in that language, plus the front page.
     *
     * @param array<string,mixed> $page the page row; its texts under `locale` when loaded
     *
     * @return list<string>
     */
    public static function page(array $page): array
    {
        $id = (int) ($page['pk_i_id'] ?? 0);
        if ($id <= 0) {
            return [];
        }
        $texts    = is_array($page['locale'] ?? null) ? $page['locale'] : [];
        $fallback = is_string($page['s_title'] ?? null) && $page['s_title'] !== ''
            ? $page['s_title']
            : (string) (current(array_filter(array_column($texts, 's_title'))) ?: '');
        $slug     = (string) ($page['s_internal_name'] ?? '');

        return self::each(static function (string $code) use ($id, $texts, $fallback, $slug): array {
            $title = (string) ($texts[$code]['s_title'] ?? '');

            return [self::root(), PageQuery::siteUrl($id, $slug, $title !== '' ? $title : $fallback, $code)];
        });
    }

    /**
     * A category's search page in every language, plus the front page.
     *
     * @return list<string>
     */
    public static function category(int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        return self::each(static fn (): array => [self::root(), (string) osc_search_url(['sCategory' => $id])]);
    }

    /** The front page in the current language. */
    private static function root(): string
    {
        return (self::$prefixes ?? LanguagePrefixes::load())->root(null, null, self::$friendly);
    }

    /**
     * $build run in each language, its URLs joined without repeats.
     *
     * @param callable(string): list<string> $build
     *
     * @return list<string>
     */
    private static function each(callable $build): array
    {
        $urls           = [];
        self::$friendly = osc_rewrite_enabled() && ReservedSlugs::pathPrefixesSafe();
        self::$prefixes = LanguagePrefixes::load();
        foreach (self::languages() as $code) {
            foreach (RequestLocale::run($code, static fn (): array => $build($code)) as $url) {
                if ($url !== '') {
                    $urls[$url] = true;
                }
            }
        }

        return array_keys($urls);
    }
}
