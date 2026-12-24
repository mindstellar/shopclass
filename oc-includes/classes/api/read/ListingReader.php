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

namespace mindstellar\api\read;

use mindstellar\api\auth\MemoisedRows;
use mindstellar\api\serializer\ListingSerializer;
use mindstellar\api\serializer\ViewContext;
use mindstellar\comment\CommentQuery;
use mindstellar\currency\CurrencyService;
use mindstellar\database\Db;
use mindstellar\fields\FieldQuery;
use mindstellar\listing\ListingOffReasons;
use mindstellar\listing\ListingQuery;
use mindstellar\listing\VariantStore;
use mindstellar\user\UserQuery;
use mindstellar\user\UserStore;

/**
 * Listings as the API answers with them, serialized in the caller's view. A page costs a fixed
 * number of queries whatever its size, and a database error reaches the kernel as a 500.
 */
final class ListingReader
{
    private ListingQuery $listings;

    private ListingRows $rows;

    private CommentQuery $comments;

    private ?CurrencyService $currencies = null;

    /**
     * @param MemoisedRows|null $known users the request has read already, as the signed-in user; a seller among them is not read again
     */
    public function __construct(private CategoryCatalog $categories, private ListingSerializer $serializer, private ?MemoisedRows $known = null)
    {
        $this->listings = new ListingQuery();
        $this->rows     = new ListingRows($this->listings);
        $this->comments = new CommentQuery();
    }

    /**
     * One listing in the context's view, or null when there is no such listing. Hidden
     * listings are answered too; plugins use ApiKit::listing(), which checks who may see it.
     *
     * @return array<string,mixed>|null
     */
    public function one(int $id, ViewContext $context): ?array
    {
        $item = $this->row($id, null, $context->locale());

        return $item === null ? null : $this->view($item, $context);
    }

    /**
     * The listing's row with its texts in every language, its counters and its location, or null.
     *
     * @param (callable(array<string,mixed>): ?array<string,mixed>)|null $keep checks the bare row first; null drops it before its texts are read
     *
     * @param string|null $locale the language of the place names and texts; null is the current site locale
     *
     * @return array<string,mixed>|null
     */
    public function row(int $id, ?callable $keep = null, ?string $locale = null): ?array
    {
        return $this->rows->find($id, $locale ?? osc_current_ui_locale(), $keep);
    }

    /**
     * Listing rows made ready for many(). Only the context's language is read, unless the
     * response carries `translations`. A response with no description, snippet or
     * translations keeps no description text, so its cached page stays small.
     *
     * @param array<int,array<string,mixed>> $items t_item rows
     *
     * @return array<int,array<string,mixed>>
     */
    public function extend(array $items, ViewContext $context): array
    {
        $rows = $this->rows->extend($items, $context->locale(), self::translations($context));
        if (self::descriptions($context)) {
            return $rows;
        }
        foreach ($rows as $i => $row) {
            unset($rows[$i]['s_description']);
            foreach (array_keys((array) ($row['locale'] ?? [])) as $code) {
                unset($rows[$i]['locale'][$code]['s_description']);
            }
        }

        return $rows;
    }

    /**
     * What extend() makes in this context, as a cache key part.
     */
    public function extendKey(ViewContext $context): string
    {
        return 'api|' . $context->locale() . '|' . (int) self::translations($context) . (int) self::descriptions($context);
    }

    private static function translations(ViewContext $context): bool
    {
        return $context->includes('translations') && $context->wants('translations');
    }

    private static function descriptions(ViewContext $context): bool
    {
        return $context->wants('description') || $context->wants('snippet') || self::translations($context);
    }

    /**
     * @param array<string,mixed> $item an extended listing row
     *
     * @return array<string,mixed>
     */
    public function view(array $item, ViewContext $context): array
    {
        return $this->serializer->one($item, $this->load([$item], ListingSerializer::lookups($context), true), $context);
    }

    /**
     * Listing rows from extend(), each in the context's view.
     *
     * @param array<int,array<string,mixed>> $items extended listing rows
     *
     * @return array<int,array<string,mixed>>
     */
    public function many(array $items, ViewContext $context): array
    {
        return $this->serializer->many($items, $this->load($items, ListingSerializer::lookups($context)), $context);
    }

    /**
     * A listing's photos, oldest first. It reads no category, and does not check who may see
     * the listing, so it is not plugin API: ApiKit::listing() answers with the photos.
     *
     * @return array<int,array<string,mixed>>
     */
    public function photos(int $id): array
    {
        return $this->serializer->photos($this->photoRows([$id])[$id] ?? []);
    }

    /**
     * The site's categories, as listing filters read them.
     */
    public function categories(): CategoryCatalog
    {
        return $this->categories;
    }

    /**
     * @param array<int,array<string,mixed>> $items   extended listing rows
     * @param array<string,bool>             $lookups which of seller, photos, fields, product, rating, off_reasons to load
     * @param bool                           $single  one listing: its rating also comes with the count of each star
     */
    private function load(array $items, array $lookups, bool $single = false): ListingRelations
    {
        $ids     = [];
        $userIds = [];
        $codes   = [];
        foreach ($items as $item) {
            $ids[] = (int) $item['pk_i_id'];
            if (!empty($item['fk_i_user_id'])) {
                $userIds[] = (int) $item['fk_i_user_id'];
            }
            if (!empty($item['fk_c_currency_code'])) {
                $codes[strtoupper((string) $item['fk_c_currency_code'])] = true;
            }
        }
        if ($ids === []) {
            return new ListingRelations($this->categories);
        }
        $currencies = [];
        if ($codes !== []) {
            $this->currencies ??= CurrencyService::make();
            $currencies         = $this->currencies->findMany(array_keys($codes));
        }

        $rating  = $lookups['rating'] ?? false;
        $ratings = [];
        $stars   = [];
        if ($rating && $single) {
            // One listing: its summary comes from the same counts as its stars.
            $counts  = $this->comments->ratingCounts($ids[0]);
            $ratings = [$ids[0] => CommentQuery::summaryOf($counts)];
            $stars   = [$ids[0] => $this->comments->distribution($ids[0], $counts)];
        } elseif ($rating) {
            $ratings = $this->comments->summary($ids);
        }

        return new ListingRelations(
            $this->categories,
            ($lookups['photos'] ?? false) ? $this->photoRows($ids) : [],
            ($lookups['seller'] ?? false) ? $this->users(array_values(array_unique($userIds))) : [],
            ($lookups['fields'] ?? false) ? $this->fieldValues($ids) : [],
            $currencies,
            ($lookups['product'] ?? false) ? VariantStore::ofItems($ids) : [],
            $ratings,
            $stars,
            ($lookups['off_reasons'] ?? false) ? ListingOffReasons::among($items) : []
        );
    }

    /**
     * Every listing's photos, in upload order.
     *
     * @param int[] $ids
     *
     * @return array<int,array<int,array<string,mixed>>> item id => listing photo rows
     */
    private function photoRows(array $ids): array
    {
        return $this->rows->photos($ids);
    }

    /**
     * Enabled, active users by id: the sellers a page links to.
     *
     * @param int[] $ids
     *
     * @return array<int,array<string,mixed>>
     */
    private function users(array $ids): array
    {
        $columns = ['pk_i_id', 's_name', 's_username'];
        $users   = [];
        $rest    = [];
        foreach ($ids as $id) {
            $row = $this->known?->held($id);
            if ($row === null) {
                $rest[] = $id;
            } elseif (UserStore::isLive($row)) {
                $users[$id] = array_combine($columns, array_map(static fn (string $column): mixed => $row[$column] ?? null, $columns));
            }
        }

        return $users + (new UserQuery())->byIds($rest, $columns, true);
    }

    /**
     * Custom field values of every listing, joined to their field, in form order.
     *
     * @param int[] $ids
     *
     * @return array<int,array<int,array<string,mixed>>> item id => rows
     */
    private function fieldValues(array $ids): array
    {
        return self::byItem(Db::stringifyRows(FieldQuery::valuesOf($ids)));
    }

    /**
     * @param array<int,array<string,mixed>> $rows rows with fk_i_item_id
     *
     * @return array<int,array<int,array<string,mixed>>> item id => its rows, in order
     */
    private static function byItem(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row['fk_i_item_id']][] = $row;
        }

        return $out;
    }
}
