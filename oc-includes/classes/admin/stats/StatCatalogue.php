<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\admin\stats;

use mindstellar\admin\ModeratorAccess;
use mindstellar\admin\stats\event\StatSeriesCollecting;
use mindstellar\billing\OrderQuery;
use mindstellar\boot\CoreServices;

/**
 * Every series this site offers: the core ones that fit the site mode, plus the ones plugins add on
 * `admin_stat_series`. It also turns a saved chart choice into a series, a range and a report.
 */
final class StatCatalogue
{
    private const FALLBACK_DAYS = 7;

    /** @var array<string,StatSeries>|null */
    private ?array $all = null;

    private StatReader $reader;

    public function __construct(?StatReader $reader = null)
    {
        $this->reader = $reader ?? new StatReader();
    }

    /**
     * @return array<string,StatSeries> id => series, whoever may see them
     */
    public function all(): array
    {
        if ($this->all !== null) {
            return $this->all;
        }
        $mode = osc_is_shop_mode() ? 'shop' : 'classifieds';
        $all  = [];
        foreach (array_merge($this->core(), $this->plugins()) as $series) {
            if (in_array($mode, $series->modes, true) && !isset($all[$series->id])) {
                $all[$series->id] = $series;
            }
        }
        // Plugins that are not loaded yet may still add series, so an early read is not kept.
        if (\Plugins::loaded()) {
            $this->all = $all;
        }

        return $all;
    }

    /**
     * @return array<string,StatSeries> the series this viewer may see
     */
    public function allowed(bool $moderator): array
    {
        return array_filter(
            $this->all(),
            static fn (StatSeries $s): bool => ModeratorAccess::may($s->capability, $s->page, $moderator)
        );
    }

    public function find(string $id, bool $moderator): ?StatSeries
    {
        return $this->allowed($moderator)[$id] ?? null;
    }

    /**
     * The saved choice with a series this viewer may see: the saved one, else the first allowed one.
     * Null when there is none.
     *
     * @param array{series:string,range:string,from:string,to:string,compare:bool} $saved
     *
     * @return array{series:string,range:string,from:string,to:string,compare:bool}|null
     */
    public function resolve(array $saved, bool $moderator): ?array
    {
        $allowed = $this->allowed($moderator);
        if ($allowed === []) {
            return null;
        }
        if (!isset($allowed[$saved['series']])) {
            $saved['series'] = (string) array_key_first($allowed);
        }

        return $saved;
    }

    /**
     * The days a choice covers. A custom range that is no longer valid, such as one that now ends
     * in the future, gives the last 7 days.
     *
     * @param array{range:string,from:string,to:string} $choice
     */
    public function range(array $choice): StatRange
    {
        if ($choice['range'] === 'custom' && StatRange::problem($choice['from'], $choice['to']) === null) {
            return StatRange::custom($choice['from'], $choice['to']);
        }
        $days = (int) $choice['range'];

        return StatRange::last(in_array($days, [7, 30, 90], true) ? $days : self::FALLBACK_DAYS);
    }

    /**
     * @param array{range:string,from:string,to:string,compare:bool} $choice
     */
    public function report(StatSeries $series, array $choice): StatReport
    {
        return $this->reader->read($series, $this->range($choice), $choice['compare']);
    }

    /**
     * @return list<StatSeries>
     */
    private function core(): array
    {
        $query = new \mindstellar\admin\StatsQuery();
        $out   = [
            new StatSeries(
                'listings',
                osc_mode_text(__('New listings'), __('New products')),
                static fn (string $from, string $to): ?array => $query->perDay('listings', $from, $to),
                page: 'stats',
                capability: 'moderator'
            ),
            new StatSeries(
                'users',
                __('New users'),
                static fn (string $from, string $to): ?array => $query->perDay('users', $from, $to),
                page: 'stats',
                capability: 'moderator'
            ),
        ];
        if (osc_is_shop_mode() && osc_billing_enabled()) {
            $currency = osc_billing_currency();
            $column   = static function (string $key) use ($currency): \Closure {
                return static function (string $from, string $to) use ($currency, $key): ?array {
                    $rows = OrderQuery::read($from, $to, $currency);

                    return $rows === null ? null : array_map(static fn (array $row): int => $row[$key], $rows);
                };
            };
            $out[] = new StatSeries('orders', __('Orders'), $column('orders'), page: 'billing', capability: 'moderator', modes: ['shop']);
            $out[] = new StatSeries('sales', __('Sales'), $column('sales'), 'money', $currency, 'moderator', 'billing', ['shop']);
        }

        return $out;
    }

    /**
     * @return list<StatSeries>
     */
    private function plugins(): array
    {
        $event = new StatSeriesCollecting();
        try {
            CoreServices::dispatcher()->dispatch($event);
        } catch (\Throwable $e) {
            error_log('StatCatalogue: admin_stat_series failed: ' . $e->getMessage());
        }

        return $event->series();
    }
}
