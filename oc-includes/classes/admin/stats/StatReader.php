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

namespace mindstellar\admin\stats;

use mindstellar\cache\CacheGroup;
use Throwable;

/**
 * Reads a series over a range, and over the range before it in the same provider call. Answers are
 * kept for 5 minutes; a null answer is not kept. Who may read a series is checked before this.
 */
final class StatReader
{
    public const GROUP = 'admin_stats';
    public const TTL   = 300;

    public function read(StatSeries $series, StatRange $range, bool $compare): StatReport
    {
        $previous = $compare ? $range->previous() : null;
        $from     = $previous->from ?? $range->from;
        $all      = $this->days($series, $from, $range->to);

        $report = fn (StatRange $r, ?StatReport $prev): StatReport => new StatReport(
            $r->from,
            $r->to,
            array_intersect_key($all, array_flip($r->days())),
            $series->unit,
            $series->currency,
            $prev
        );

        return $report($range, $previous === null ? null : $report($previous, null));
    }

    /**
     * @return array<string,?int> every date from $from to $to
     */
    private function days(StatSeries $series, string $from, string $to): array
    {
        $key = implode('|', [$series->id, $from, $to, $series->unit, $series->currency]);

        return CacheGroup::remember(self::GROUP, $key, fn (): ?array => $this->load($series, $from, $to), self::TTL)
            ?? $this->none($from, $to);
    }

    /**
     * @return array<string,?int>|null null when the provider gave no usable answer
     */
    private function load(StatSeries $series, string $from, string $to): ?array
    {
        try {
            $raw = ($series->daily)($from, $to);
        } catch (Throwable $e) {
            error_log('The stat series "' . $series->id . '" failed: ' . $e->getMessage());

            return null;
        }
        if (!is_array($raw)) {
            return null;
        }
        $days = [];
        foreach (array_keys($this->none($from, $to)) as $date) {
            $days[$date] = array_key_exists($date, $raw) ? $this->whole($raw[$date]) : 0;
        }

        return $days;
    }

    /**
     * @return array<string,null>
     */
    private function none(string $from, string $to): array
    {
        $days = [];
        for ($d = StatRange::date($from); $d !== null && $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $days[$d->format('Y-m-d')] = null;
        }

        return $days;
    }

    private function whole(mixed $value): ?int
    {
        if (is_string($value) && preg_match('/^\d{1,18}$/', $value)) {
            return (int) $value;
        }
        if (is_float($value) && is_finite($value) && floor($value) === $value && $value >= 0 && $value < 9.0e18) {
            return (int) $value;
        }

        return is_int($value) && $value >= 0 ? $value : null;
    }
}
