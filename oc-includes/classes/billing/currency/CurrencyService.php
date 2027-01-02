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
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\cache\CacheGroup;
use mindstellar\database\Db;
use mindstellar\exception\ConflictException;
use mindstellar\exception\InvalidException;
use mindstellar\exception\NotFoundException;
use mindstellar\listing\ListingStore;
use mindstellar\model\KeyValue;

/**
 * Currency reads and writes for the currencies screen and the API: the currency that applies to
 * fees, the offered list, add one, rename it, switch it on or off for sellers, and delete one that
 * neither the site nor a listing uses. Each change purges the page cache.
 *
 * "Offered" is the `b_enabled` column plus the site currency, which is always offered.
 */
final class CurrencyService
{
    /** MySQL's ER_DUP_ENTRY. */
    private const DUPLICATE_KEY = 1062;

    /** @var \WeakMap<Currency,array{0:int,1:array<string,array<string,mixed>>}>|null each table's `currency` generation and rows */
    private static ?\WeakMap $rows = null;

    public function __construct(private Currency $currencies)
    {
    }

    public static function make(): self
    {
        return new self(Currency::getInstance());
    }

    /**
     * The currency fees and credits are charged in. A shop has one currency, the site's; a
     * classifieds site uses the stored fees currency, and the site's when none is stored.
     */
    public static function feesCode(): string
    {
        $site = self::siteCode() ?: 'USD';
        if (osc_is_shop_mode()) {
            return $site;
        }
        $stored = self::storedFeesCode();

        return $stored !== '' ? $stored : $site;
    }

    /**
     * The fees currency as stored, upper-case; empty means the site currency. A shop keeps it
     * for when it goes back to classifieds.
     */
    public static function storedFeesCode(): string
    {
        return strtoupper(trim((string) osc_get_preference('billing_currency', 'osclass')));
    }

    public static function siteCode(): string
    {
        return strtoupper(trim((string) osc_currency()));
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
        $row = $this->rowsByCode()[strtoupper($code)] ?? null;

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
     * The rows of some currencies by upper-cased code, switched off or not. The table is cached,
     * so a page of prices costs no query.
     *
     * @param string[] $codes
     *
     * @return array<string,array<string,mixed>>
     */
    public function findMany(array $codes): array
    {
        $known = $this->rowsByCode();
        $found = [];
        foreach ($codes as $code) {
            $key = strtoupper($code);
            if (isset($known[$key])) {
                $found[$key] = $known[$key];
            }
        }

        return $found;
    }

    /**
     * Same as offered(), under the name it had before the switch existed.
     *
     * @return array<int,array<string,mixed>>
     */
    public function enabled(): array
    {
        return $this->offered();
    }

    /**
     * The currencies a listing may be priced in, in code order: those switched on, the site
     * currency, and $keep, the listing's own, even when it is switched off.
     *
     * @return array<int,array<string,mixed>>
     */
    public function offered(?string $keep = null): array
    {
        return array_values($this->offeredByCode($keep));
    }

    public function isOffered(string $code): bool
    {
        return isset($this->offeredByCode()[strtoupper($code)]);
    }

    /**
     * The currencies a listing whose own currency is $own may be priced in, by code: what the form
     * lists and what a save takes. A shop has one currency, so there it is the site currency and $own.
     *
     * @return array<string,array<string,mixed>>
     */
    public function offeredFor(?string $own): array
    {
        if (osc_is_shop_mode()) {
            return $this->findMany(array_filter(array(self::feesCode(), (string) $own)));
        }

        return $this->offeredByCode($own);
    }

    /**
     * Switch a currency on or off for sellers. Listings already priced in it keep it.
     *
     * @return bool whether anything changed
     * @throws NotFoundException
     * @throws ConflictException when switching off the site currency
     */
    public function setOffered(string $code, bool $on): bool
    {
        $row  = $this->find($code) ?? throw new NotFoundException(_m('No such currency.'));
        $code = strtoupper((string) $row['pk_c_code']);
        self::refuseSiteOff($code, $on);
        $changed = (int) $this->currencies->update(['b_enabled' => $on ? 1 : 0], ['pk_c_code' => $code]) > 0;
        if ($changed) {
            CacheGroup::invalidate('currency');
            osc_purge_page_cache('currency');
        }

        return $changed;
    }

    /**
     * How many listings are priced in each currency, by code; 0 for a currency none uses.
     *
     * @return array<string,int>
     * @throws \mindstellar\database\DbException
     */
    public function usage(): array
    {
        return ListingStore::countByCurrency() + array_fill_keys(array_keys($this->rowsByCode()), 0);
    }

    /**
     * The payment methods set up for a currency, or for any currency when $code is null. Online
     * ones charge through a provider; the rest (bank transfer, cash on delivery) take any currency by hand.
     *
     * @return array{online:array<string,\mindstellar\billing\PaymentGateway>,manual:array<string,\mindstellar\billing\PaymentGateway>}
     */
    public static function paymentMethods(?string $code = null): array
    {
        $methods = PaymentGatewayRegistry::getInstance()->available($code);
        $online  = array_filter($methods, static fn ($gateway): bool => !PaymentGatewayRegistry::anyCurrency($gateway));

        return array('online' => $online, 'manual' => array_diff_key($methods, $online));
    }

    /**
     * What the money screens warn about. `unpaid` is the currency that applies when billing is on
     * and no online method takes it, `manual` whether a by-hand method does, and `outside` the
     * listings per currency other than the site's, in a shop only.
     *
     * @return array{unpaid:?string,manual:bool,outside:array<string,int>}
     * @throws \mindstellar\database\DbException
     */
    public function moneyGaps(): array
    {
        $gaps = array('unpaid' => null, 'manual' => false, 'outside' => array());
        if (osc_billing_enabled()) {
            $code    = self::feesCode();
            $methods = self::paymentMethods($code);
            if ($methods['online'] === array()) {
                $gaps['unpaid'] = $code;
                $gaps['manual'] = $methods['manual'] !== array();
            }
        }
        if (osc_is_shop_mode()) {
            $site            = self::siteCode();
            $gaps['outside'] = array_filter($this->usage(), static fn (int $count, string $code): bool => $count > 0 && $code !== $site, ARRAY_FILTER_USE_BOTH);
        }

        return $gaps;
    }

    /**
     * The old billing currency of a shop that had its own before shop mode used the site
     * currency, until an admin has read the note about it; else null.
     */
    public function oneCurrencyNote(): ?string
    {
        $stored = self::storedFeesCode();
        if (!osc_is_shop_mode() || $stored === '' || $stored === self::siteCode()) {
            return null;
        }
        $seen = (new KeyValue())->get('currency', 'one_currency_note');

        return ($seen['value'] ?? null) === $stored ? null : $stored;
    }

    /**
     * Stop showing the note for the stored billing currency it names.
     */
    public function dismissOneCurrencyNote(): void
    {
        (new KeyValue())->set('currency', 'one_currency_note', self::storedFeesCode());
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    private function offeredByCode(?string $keep = null): array
    {
        $site = self::siteCode();
        $keep = strtoupper((string) $keep);

        return array_filter(
            $this->rowsByCode(),
            static fn (array $row, string $code): bool => (int) ($row['b_enabled'] ?? 0) === 1 || $code === $site || $code === $keep,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * @throws ConflictException when switching off the site currency
     */
    private static function refuseSiteOff(string $code, bool $on): void
    {
        if (!$on && strtoupper($code) === self::siteCode()) {
            throw new ConflictException(_m('The site currency is always offered.'));
        }
    }

    /**
     * Every row by upper-cased code, in code order, from the cached currency table the page
     * already reads. Kept for the request until the `currency` group changes.
     *
     * @return array<string,array<string,mixed>>
     */
    private function rowsByCode(): array
    {
        self::$rows ??= new \WeakMap();
        $generation = CacheGroup::generation('currency');
        $known      = self::$rows[$this->currencies] ?? null;
        if ($known === null || $known[0] !== $generation) {
            $rows = [];
            foreach ($this->currencies->listAll() as $row) {
                $rows[strtoupper((string) $row['pk_c_code'])] = $row;
            }
            ksort($rows);
            $known = self::$rows[$this->currencies] = [$generation, $rows];
        }

        return $known[1];
    }

    /**
     * @param string $code three letters, stored in capitals
     *
     * @return string the code as stored
     * @throws InvalidException for a code that is not three letters
     * @throws ConflictException when a currency with this code exists
     * @throws \RuntimeException when the row is not written
     */
    public function create(string $code, string $name, string $symbol, ?int $decimals = null): string
    {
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
     * Rename a currency, change its symbol or decimals, or switch it on or off for sellers, in
     * one write; null keeps the stored value.
     *
     * @return bool whether anything changed
     * @throws NotFoundException
     * @throws InvalidException for decimals outside 0 to 4
     * @throws ConflictException when switching off the site currency
     */
    public function update(string $code, ?string $name, ?string $symbol, ?int $decimals = null, ?bool $offered = null): bool
    {
        $decimals = $this->checkedDecimals($decimals);
        $row      = $this->find($code) ?? throw new NotFoundException(_m('No such currency.'));
        $set      = [
            's_name'        => AdminText::clean($name ?? $row['s_name']),
            's_description' => AdminText::clean($symbol ?? $row['s_description']),
            'i_decimals'    => $decimals ?? (int) ($row['i_decimals'] ?? CurrencyCode::decimals($code)),
        ];
        if ($offered !== null) {
            self::refuseSiteOff($code, $offered);
            $set['b_enabled'] = $offered ? 1 : 0;
        }
        $changed = (int) $this->currencies->update($set, ['pk_c_code' => $code]) > 0;
        if ($changed) {
            CacheGroup::invalidate('currency');
            osc_purge_page_cache('currency');
        }

        return $changed;
    }

    /**
     * @throws NotFoundException
     * @throws ConflictException for the site or fees currency, or one a listing is priced in
     */
    public function delete(string $code): void
    {
        if ($this->find($code) === null) {
            throw new NotFoundException(_m('No such currency.'));
        }
        if (strcasecmp($code, self::siteCode()) === 0) {
            throw new ConflictException(_m('This is the site\'s default currency.'));
        }
        if (strcasecmp($code, self::feesCode()) === 0) {
            throw new ConflictException(_m('Site fees are charged in this currency.'));
        }
        if (ListingStore::usesCurrency($code)) {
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
