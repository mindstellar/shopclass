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

use mindstellar\category\CategoryModes;
use mindstellar\category\CategoryTree;

/**
 * What a listing is for search engines: a site default and a type per category, which a
 * subcategory inherits. Stored as the `listing_type_default` preference and the `listing_types`
 * preference (`{"<categoryId>": "<typeId>"}`, overrides only).
 */
final class ListingTypeMap
{
    public const DEFAULT_PREFERENCE = 'listing_type_default';

    public const MAP_PREFERENCE = 'listing_types';

    /** What an unset site default means. */
    public const FALLBACK = 'product';

    /** The type that prints no listing node. */
    public const NONE = 'none';

    /** @var array{0: string, 1: array<int,string>} the last stored value and its decoded map */
    private static array $decoded = ['', []];

    private static int $decodes = 0;

    /**
     * @param array<int,string> $map      category id => type id, overrides only
     * @param string            $fallback the site default type id, '' when unset
     */
    public function __construct(private readonly array $map, private readonly string $fallback = '')
    {
    }

    /** The saved map and default. The stored JSON is decoded once per value. */
    public static function load(): self
    {
        $raw = (string) osc_get_preference(self::MAP_PREFERENCE);
        if ($raw !== self::$decoded[0]) {
            self::$decodes++;
            $map = CategoryModes::parse($raw);
            unset($map[0]);
            self::$decoded = [$raw, array_filter($map, static fn (string $t): bool => $t !== CategoryModes::OFF)];
        }

        return new self(self::$decoded[1], trim((string) osc_get_preference(self::DEFAULT_PREFERENCE)));
    }

    /** How many times a stored value has been decoded in this process. */
    public static function decodes(): int
    {
        return self::$decodes;
    }

    /**
     * The type of a category: its own, else the nearest parent's, else the site default. A type
     * that is no longer registered takes the site default; a default no longer registered gives
     * "none". No query: the tree is in memory.
     *
     * @param array<string,string> $known registered type id => label
     */
    public function typeFor(int $categoryId, CategoryTree $tree, array $known): string
    {
        foreach (array_merge([$categoryId], $tree->ancestors($categoryId)) as $id) {
            if (isset($this->map[$id])) {
                return isset($known[$this->map[$id]]) ? $this->map[$id] : $this->siteDefault($known);
            }
        }

        return $this->siteDefault($known);
    }

    /**
     * The site default type id.
     *
     * @param array<string,string> $known
     */
    public function siteDefault(array $known): string
    {
        $id = $this->fallback === '' ? self::FALLBACK : $this->fallback;

        return isset($known[$id]) ? $id : self::NONE;
    }

    /**
     * The overrides, category id => type id.
     *
     * @return array<int,string>
     */
    public function overrides(): array
    {
        return $this->map;
    }

    /**
     * Saves $overrides, dropping categories not in the tree and types not in $known. Set the
     * default with saveDefault().
     *
     * @param array<mixed>         $overrides
     * @param array<string,string> $known
     */
    public static function save(array $overrides, CategoryTree $tree, array $known): bool
    {
        $map = [];
        foreach (CategoryModes::parse($overrides, $known) as $id => $type) {
            if ($type !== CategoryModes::OFF && $tree->exists($id)) {
                $map[$id] = $type;
            }
        }

        return (bool) osc_set_preference(
            self::MAP_PREFERENCE,
            (string) json_encode($map === [] ? new \stdClass() : $map, JSON_UNESCAPED_SLASHES)
        );
    }

    /**
     * Saves the site default; '' goes back to "product".
     *
     * @param array<string,string> $known
     */
    public static function saveDefault(string $type, array $known): bool
    {
        if ($type !== '' && !isset($known[$type])) {
            return false;
        }

        return (bool) osc_set_preference(self::DEFAULT_PREFERENCE, $type);
    }
}

/* file end: ./oc-includes/classes/content/seo/ListingTypeMap.php */
