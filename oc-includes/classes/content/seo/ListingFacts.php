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
 * What a listing page shows publicly, read once by the page. Prices are in minor units; a
 * builder never queries for core data.
 */
final readonly class ListingFacts
{
    /**
     * @param list<string>                                           $photos       normal-size photo URLs, at most 6
     * @param ?array{count:int,lowMinor:?int,highMinor:?int,sku:?string,inStock:bool} $variants shop variants summary
     * @param ?array{value:float,count:int}                          $rating       comment rating summary
     * @param ?\Closure():list<array{type:string,from:?int,to:?int}> $customDates  filled DATE / DATEINTERVAL custom fields as timestamps, in field order
     */
    public function __construct(
        public int $id,
        public int $categoryId,
        public string $title,
        public string $description,
        public string $url,
        public array $photos = [],
        public ?int $priceMinor = null,
        public string $currency = '',
        public int $decimals = 2,
        public string $categoryName = '',
        public string $sellerName = '',
        public bool $sellerIsCompany = false,
        public string $street = '',
        public string $city = '',
        public string $region = '',
        public string $zip = '',
        public string $country = '',
        public ?float $lat = null,
        public ?float $lng = null,
        public string $telephone = '',
        public string $published = '',
        public string $expires = '',
        public string $status = 'active',
        public ?array $variants = null,
        public ?array $rating = null,
        public ?\Closure $customDates = null,
    ) {
    }

    /**
     * @return list<array{type:string,from:?int,to:?int}>
     */
    public function dates(): array
    {
        return $this->customDates === null ? [] : ($this->customDates)();
    }
}
