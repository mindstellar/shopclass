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

namespace mindstellar\seo\event;

use mindstellar\event\Bridged;
use mindstellar\event\Event;
use mindstellar\seo\ListingFacts;
use mindstellar\seo\ListingTypes;

/**
 * Plugins add what a listing can be for search engines (a job, a course), once per request. A
 * listener or an old `seo_listing_types` callback calls add() on the event it is given.
 */
final class ListingTypesCollecting extends Event implements Bridged
{
    /** @var array<string,array{label:string,build:callable(ListingFacts):?array<string,mixed>,claims?:callable(ListingFacts):bool}> */
    private array $types = [];

    /**
     * Add a type. A bad id, a core id or one already added is refused and logged. A plugin that
     * owns a listing passes `$claims`: when it returns true the type beats the category type and
     * the site default. If two types claim a listing, the one added first wins.
     *
     * @param callable(ListingFacts):?array<string,mixed> $build  one schema.org node without `@context`, or null to print nothing
     * @param ?callable(ListingFacts):bool                $claims true when this plugin owns the listing
     */
    public function add(string $id, string $label, callable $build, ?callable $claims = null): void
    {
        if (!ListingTypes::isFreeId($id) || isset($this->types[$id])) {
            error_log('The listing type "' . $id . '" cannot be added; it is not a free id.');

            return;
        }
        $label = trim($label);
        $this->types[$id] = ['label' => $label !== '' ? $label : $id, 'build' => $build];
        if ($claims !== null) {
            $this->types[$id]['claims'] = $claims;
        }
    }

    /**
     * @return array<string,array{label:string,build:callable(ListingFacts):?array<string,mixed>,claims?:callable(ListingFacts):bool}>
     */
    public function types(): array
    {
        return $this->types;
    }

    public static function legacyNames(): array
    {
        return ['seo_listing_types'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        $fn($this);
    }
}
