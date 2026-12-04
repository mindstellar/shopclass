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

namespace mindstellar\currency;

use Currency;
use mindstellar\admin\AdminText;
use mindstellar\cache\CacheGroup;
use mindstellar\database\Db;
use mindstellar\exception\ConflictException;
use mindstellar\exception\ForbiddenException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\security\Demo;

/**
 * Currency reads and writes for the currencies screen and the API: the enabled list, add one,
 * rename it or change its symbol, and delete one that neither the site nor a listing uses.
 * Each change purges the page cache, and a demo site refuses them all.
 */
final class CurrencyService
{
    /** MySQL's ER_DUP_ENTRY. */
    private const DUPLICATE_KEY = 1062;

    /** @var \WeakMap<Currency,array{0:int,1:array<string,array<string,mixed>>}>|null each table's `currency` generation and enabled rows */
    private static ?\WeakMap $enabled = null;

    public function __construct(private Currency $currencies)
    {
    }

    public static function make(): self
    {
        return new self(Currency::getInstance());
    }

    /**
     * The currency's row, or null.
     *
     * @return array<string,mixed>|null
     */
    public function find(string $code): ?array
    {
        $row = CurrencyStore::find($code);

        return $row === null ? null : Db::stringifyRow($row);
    }

    /**
     * The symbol the shop shows for a currency, e.g. "₹"; the code when it has none.
     */
    public function symbol(string $code): string
    {
        $code   = strtoupper($code);
        $symbol = trim(html_entity_decode((string) ($this->findMany(array($code))[$code]['s_description'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $symbol !== '' ? $symbol : $code;
    }

    /**
     * The decimals a currency shows: its row, or the ISO default before the column exists.
     */
    public function decimals(string $code): int
    {
        $row = $this->enabledByCode()[strtoupper($code)] ?? $this->find($code);

        return isset($row['i_decimals']) ? (int) $row['i_decimals'] : CurrencyCode::decimals($code);
    }

    /**
     * An order amount as the shop shows it, e.g. "₹448" or "−₹150". Only a zero delivery
     * charge reads "Free"; $fixed keeps the decimals on whole amounts, as receipts and invoices do.
     */
    public function money(int $micros, string $code, bool $delivery = false, bool $fixed = false): string
    {
        return $delivery && $micros === 0 ? __('Free') : Money::display($micros, $this->symbol($code), $this->decimals($code), $fixed);
    }

    /**
     * The rows of some currencies by upper-cased code. The enabled list is cached, so a page
     * of listings in enabled currencies costs no query.
     *
     * @param string[] $codes
     *
     * @return array<string,array<string,mixed>>
     */
    public function findMany(array $codes): array
    {
        $known = $this->enabledByCode();
        $found = [];
        foreach ($codes as $code) {
            $key = strtoupper($code);
            $row = $known[$key] ?? $this->find($code);
            if ($row !== null) {
                $found[$key] = $row;
            }
        }

        return $found;
    }

    /**
     * The enabled currencies in code order.
     *
     * @return array<int,array<string,mixed>>
     */
    public function enabled(): array
    {
        return array_values($this->enabledByCode());
    }

    /**
     * The enabled rows by upper-cased code, from the cached currency table the page already reads.
     * Kept for the request until the `currency` group changes.
     *
     * @return array<string,array<string,mixed>>
     */
    private function enabledByCode(): array
    {
        self::$enabled ??= new \WeakMap();
        $generation = CacheGroup::generation('currency');
        $known      = self::$enabled[$this->currencies] ?? null;
        if ($known === null || $known[0] !== $generation) {
            $rows = [];
            foreach ($this->currencies->listAll() as $row) {
                if ((int) ($row['b_enabled'] ?? 0) === 1) {
                    $rows[strtoupper((string) $row['pk_c_code'])] = $row;
                }
            }
            ksort($rows);
            $known = self::$enabled[$this->currencies] = [$generation, $rows];
        }

        return $known[1];
    }

    /**
     * @param string $code three letters, stored in capitals
     *
     * @return string the code as stored
     * @throws ForbiddenException on a demo site
     * @throws InvalidException for a code that is not three letters
     * @throws ConflictException when a currency with this code exists
     * @throws \RuntimeException when the row is not written
     */
    public function create(string $code, string $name, string $symbol, ?int $decimals = null): string
    {
        Demo::refuse();
        $code = CurrencyCode::normalize($code);
        if ($code === null) {
            throw new InvalidException('/code', 'pattern', _m('The currency code is not in the correct format'));
        }
        $decimals = $this->checkedDecimals($decimals) ?? CurrencyCode::decimals($code);
        if ($this->find($code) !== null) {
            throw new ConflictException(_m('A currency with this code already exists.'));
        }
        $saved = $this->currencies->insert([
            'pk_c_code'     => $code,
            's_name'        => AdminText::clean($name),
            's_description' => AdminText::clean($symbol),
            'i_decimals'    => $decimals,
        ]);
        if (!$saved) {
            // Another request added the same code between the check and this insert.
            throw (int) $this->currencies->getErrorLevel() === self::DUPLICATE_KEY
                ? new ConflictException(_m('A currency with this code already exists.'))
                : new \RuntimeException('The currency could not be saved.');
        }
        CacheGroup::invalidate('currency');
        osc_purge_page_cache('currency');

        return $code;
    }

    /**
     * Rename a currency or change its symbol; null keeps the stored value.
     *
     * @return bool whether anything changed
     * @throws ForbiddenException on a demo site
     * @throws NotFoundException
     * @throws InvalidException for decimals outside 0 to 4
     */
    public function update(string $code, ?string $name, ?string $symbol, ?int $decimals = null): bool
    {
        Demo::refuse();
        $decimals = $this->checkedDecimals($decimals);
        $row      = $this->find($code) ?? throw new NotFoundException(_m('No such currency.'));
        $changed  = (int) $this->currencies->update([
            's_name'        => AdminText::clean($name ?? $row['s_name']),
            's_description' => AdminText::clean($symbol ?? $row['s_description']),
            'i_decimals'    => $decimals ?? (int) ($row['i_decimals'] ?? CurrencyCode::decimals($code)),
        ], ['pk_c_code' => $code]) > 0;
        if ($changed) {
            CacheGroup::invalidate('currency');
            osc_purge_page_cache('currency');
        }

        return $changed;
    }

    /**
     * @throws ForbiddenException on a demo site
     * @throws NotFoundException
     * @throws ConflictException for the site's default currency, or one a listing is priced in
     */
    public function delete(string $code): void
    {
        Demo::refuse();
        if ($this->find($code) === null) {
            throw new NotFoundException(_m('No such currency.'));
        }
        if (strcasecmp($code, (string) osc_currency()) === 0) {
            throw new ConflictException(_m('This is the site\'s default currency.'));
        }
        if (\mindstellar\listing\ListingStore::usesCurrency($code)) {
            throw new ConflictException(_m('Listings are priced in this currency.'));
        }
        if ((int) $this->currencies->delete(['pk_c_code' => $code]) <= 0) {
            throw new \RuntimeException('The currency could not be deleted.');
        }
        CacheGroup::invalidate('currency');
        osc_purge_page_cache('currency');
    }

    /**
     * @throws InvalidException when $decimals is set and outside 0 to 4
     */
    private function checkedDecimals(?int $decimals): ?int
    {
        if ($decimals !== null && ($decimals < 0 || $decimals > 4)) {
            throw new InvalidException('/decimals', 'range', _m('Decimals must be between 0 and 4.'));
        }

        return $decimals;
    }
}
