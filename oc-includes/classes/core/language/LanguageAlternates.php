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

use mindstellar\routing\ReservedSlugs;

/**
 * The current page's address in each language, for the language switch. A controller whose URL
 * differs per language (a listing, a page) registers it; every other page is the same path with
 * the other prefix.
 */
final class LanguageAlternates
{
    /** @var array<string, string|callable(): string> */
    private static array $urls = [];

    /** @var list<string>|null */
    private static ?array $enabled = null;

    private static ?bool $friendly = null;

    /**
     * Registers this page's address per language code. A callable is asked only when that
     * language is looked up, so a page that prints no switcher builds nothing.
     *
     * @param array<string, string|callable(): string> $urls
     */
    public static function set(array $urls): void
    {
        self::$urls = $urls;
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
        foreach (array_column(osc_get_locales(), 'pk_c_code') as $code) {
            $code        = (string) $code;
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
        foreach (array_column(osc_get_locales(), 'pk_c_code') as $code) {
            $code        = (string) $code;
            $urls[$code] = static function () use ($page, $code): string {
                $title = (string) ($page['locale'][$code]['s_title'] ?? '');
                if ($title === '') {
                    $title = (string) (current(array_filter(array_column((array) $page['locale'], 's_title'))) ?: '');
                }

                return \mindstellar\pages\PageQuery::siteUrl((int) $page['pk_i_id'], (string) $page['s_internal_name'], $title, $code);
            };
        }
        self::set($urls);
    }

    /**
     * The absolute URL of this page in language $code, or '' when $code is not an enabled language.
     */
    public static function urlFor(string $code): string
    {
        self::$enabled ??= array_values(array_map('strval', array_column(osc_get_locales(), 'pk_c_code')));
        if (!in_array($code, self::$enabled, true)) {
            return '';
        }
        if (isset(self::$urls[$code])) {
            $url = self::$urls[$code];

            return is_callable($url) ? (string) $url() : $url;
        }

        $base = defined('REL_WEB_URL') ? (string) REL_WEB_URL : '/';
        $uri  = RequestLocale::originalUri() ?? (is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : $base);
        self::$friendly ??= osc_rewrite_enabled() && ReservedSlugs::pathPrefixesSafe();
        $target = \Rewrite::languageUri($uri, $base, $code, LanguagePrefixes::load(), self::$enabled, self::$friendly) ?? $base;

        return osc_base_url() . substr($target, strlen($base));
    }

    /**
     * The front page in $code ('' for the current language): the base URL, plus the prefix or
     * `?lang=` when the language has one.
     */
    public static function homeUrl(string $code = ''): string
    {
        self::$friendly ??= osc_rewrite_enabled() && ReservedSlugs::pathPrefixesSafe();

        return LanguagePrefixes::load()->root($code !== '' ? $code : null, null, self::$friendly);
    }

    /** Forgets the page's addresses and what was read for them; the next request or test starts here. */
    public static function reset(): void
    {
        self::$urls     = [];
        self::$enabled  = null;
        self::$friendly = null;
    }
}
