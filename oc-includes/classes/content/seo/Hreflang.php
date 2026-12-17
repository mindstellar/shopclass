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

namespace mindstellar\seo;

/**
 * The one builder of a page's hreflang list, used by the head and the REST seo route.
 */
final class Hreflang
{
    /**
     * One entry per language code (`en_US` becomes `en-US`), then `x-default` pointing to the
     * default language, or the first code when the default is not listed. Empty under two codes.
     *
     * @param string[]                $codes   the languages the page may announce
     * @param \Closure(string):string $url     the page's URL in a language code
     *
     * @return array<int,array{locale:string,url:string}>
     */
    public static function entries(array $codes, string $default, \Closure $url): array
    {
        $codes = array_values(array_unique($codes));
        if (count($codes) < 2) {
            return [];
        }
        $out = [];
        foreach ($codes as $code) {
            $out[] = ['locale' => str_replace('_', '-', $code), 'url' => $url($code)];
        }
        $out[] = ['locale' => 'x-default', 'url' => $url(in_array($default, $codes, true) ? $default : $codes[0])];

        return $out;
    }

    /**
     * The language codes whose text has a title: the languages a listing or page exists in.
     *
     * @param array<string,mixed> $texts texts by language code
     *
     * @return string[]
     */
    public static function withText(array $texts): array
    {
        return array_map('strval', array_keys(array_filter($texts, static fn ($t): bool => is_array($t) && ($t['s_title'] ?? '') !== '')));
    }
}
