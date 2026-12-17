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

namespace mindstellar\language;

use mindstellar\seo\Hreflang;

/**
 * The current page's address in each language, for the language switch. A controller whose URL
 * differs per language (a listing, a page) registers it; every other page is the same path with
 * the other prefix.
 */
final class LanguageAlternates
{
    /** @var array<string, string|callable(): string> */
    private static array $urls = [];

    /** @var string[]|null the languages this page announces as hreflang; null on a page that announces none */
    private static ?array $announced = null;

    /** @var array<string,string> URLs already built, by language code */
    private static array $built = [];

    /**
     * Registers this page's address per language code. A callable is asked only when that
     * language is looked up, so a page that prints no switcher builds nothing.
     *
     * @param array<string, string|callable(): string> $urls
     */
    public static function set(array $urls): void
    {
        self::$urls  = $urls;
        self::$built = [];
    }

    /**
     * Registers a listing's address in every enabled language, each with the title it has in
     * that language.
     *
     * @param array<string,mixed> $item the listing row with its texts under `locale`
     */
    public static function forItem(array $item): void
    {
        $urls = [];
        self::announce(Hreflang::withText((array) ($item['locale'] ?? [])));
        foreach (LanguagePrefixes::enabled() as $code) {
            $urls[$code] = static function () use ($item, $code): string {
                $title = (string) ($item['locale'][$code]['s_title'] ?? '');
                if ($title !== '') {
                    $item['s_title'] = $title;
                }

                return (string) osc_item_url_from_item($item, $code);
            };
        }
        self::set($urls);
    }

    /**
     * Registers a page's address in every enabled language, each with the title it has in that
     * language.
     *
     * @param array<string,mixed> $page the page row with its texts under `locale`
     */
    public static function forPage(array $page): void
    {
        $urls = [];
        self::announce(Hreflang::withText((array) ($page['locale'] ?? [])));
        foreach (LanguagePrefixes::enabled() as $code) {
            $urls[$code] = static fn (): string => self::pageUrl($page, $code);
        }
        self::set($urls);
    }

    /**
     * A page's address in $code, with its title in that language, else its first title.
     *
     * @param array<string,mixed> $page the page row with its texts under `locale`
     */
    public static function pageUrl(array $page, string $code): string
    {
        $title = (string) ($page['locale'][$code]['s_title'] ?? '');
        if ($title === '') {
            $title = (string) (current(array_filter(array_column((array) ($page['locale'] ?? []), 's_title'))) ?: '');
        }

        return \mindstellar\pages\PageQuery::siteUrl((int) $page['pk_i_id'], (string) $page['s_internal_name'], $title, $code);
    }

    /**
     * Registers a category's address in every enabled language, each with the slug it has in
     * that language, and announces all of them.
     *
     * @param array<string,mixed> $row the category row with its texts under `locale`
     */
    public static function forCategory(array $row): void
    {
        $urls = [];
        foreach (LanguagePrefixes::enabled() as $code) {
            $urls[$code] = static fn (): string => self::categoryUrl($row, $code);
        }
        self::set($urls);
        self::announceAll();
    }

    /**
     * A category's address in $code, with its slug in that language, else its own slug. With
     * friendly URLs off it is the id, as every other category link has it.
     *
     * @param array<string,mixed> $row the category row with its texts under `locale`
     */
    public static function categoryUrl(array $row, string $code): string
    {
        $slug = (string) ($row['locale'][$code]['s_slug'] ?? '');
        $slug = $slug !== '' ? $slug : (string) ($row['s_slug'] ?? '');
        if (!osc_rewrite_enabled() && isset($row['pk_i_id'])) {
            $slug = (string) $row['pk_i_id'];
        }

        return RequestLocale::run($code, static fn (): string => (string) osc_search_url(['sCategory' => $slug]));
    }

    /**
     * Says which languages this page announces as hreflang. A page that never calls it, such as
     * search, account or login, announces none.
     *
     * @param string[] $codes
     */
    private static function announce(array $codes): void
    {
        self::$announced = array_values($codes);
    }

    /** Announces every enabled language: the front page and pages with no per-language text. */
    public static function announceAll(): void
    {
        self::$announced = LanguagePrefixes::enabled();
    }

    /**
     * The page's hreflang entries: one per announced language, then `x-default` for the default
     * language. Empty when fewer than two languages are announced.
     *
     * @return array<int,array{locale:string,url:string}>
     */
    public static function hreflang(): array
    {
        if (self::$announced === null) {
            return [];
        }
        return Hreflang::entries(
            array_values(array_intersect(LanguagePrefixes::enabled(), self::$announced)),
            LanguagePrefixes::shared()->defaultCode(),
            static fn (string $code): string => self::urlFor($code)
        );
    }

    /**
     * The page's canonical address: its URL in the current language, or in a language it has
     * text in when it has none here (the default language first).
     */
    public static function canonicalUrl(): string
    {
        $current = (string) osc_current_user_locale();
        $code    = $current;
        if (self::$announced !== null && self::$announced !== [] && !in_array($current, self::$announced, true)) {
            $default = LanguagePrefixes::shared()->defaultCode();
            $code    = in_array($default, self::$announced, true) ? $default : self::$announced[0];
        }

        return self::urlFor($code);
    }

    /**
     * The absolute URL of this page in language $code, or '' when $code is not an enabled language.
     */
    public static function urlFor(string $code): string
    {
        if (!in_array($code, LanguagePrefixes::enabled(), true)) {
            return '';
        }
        if (isset(self::$built[$code])) {
            return self::$built[$code];
        }
        if (isset(self::$urls[$code])) {
            $url = self::$urls[$code];

            return self::$built[$code] = is_callable($url) ? (string) $url() : $url;
        }

        $base   = defined('REL_WEB_URL') ? (string) REL_WEB_URL : '/';
        $uri    = RequestLocale::originalUri() ?? (is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : $base);
        $target = RequestLocale::languageUri($uri, $base, $code, LanguagePrefixes::shared(), LanguagePrefixes::inPath()) ?? $base;

        return osc_base_url() . substr($target, strlen($base));
    }

    /**
     * The front page in $code ('' for the current language): the base URL, plus the prefix or
     * `?lang=` when the language has one.
     */
    public static function homeUrl(string $code = ''): string
    {
        return LanguagePrefixes::shared()->root($code !== '' ? $code : null);
    }

    /** Forgets the page's addresses; the next request or test starts here. */
    public static function reset(): void
    {
        self::$urls      = [];
        self::$built     = [];
        self::$announced = null;
    }
}
