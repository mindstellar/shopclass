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

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A run of whole days in the site's timezone, both ends included. Days are stepped by calendar
 * date, so a clock change never drops or doubles one.
 */
final readonly class StatRange
{
    public const MAX_DAYS = 366;

    private const FLOOR = '1970-01-01';

    private function __construct(public string $from, public string $to)
    {
    }

    /**
     * The last $days days, ending today. $today ('Y-m-d') is for tests.
     */
    public static function last(int $days, ?string $today = null): self
    {
        if (!in_array($days, [7, 30, 90], true)) {
            throw new InvalidArgumentException('The range must be 7, 30 or 90 days.');
        }
        $end = self::date($today ?? date('Y-m-d')) ?? new DateTimeImmutable('today');

        return new self($end->modify('-' . ($days - 1) . ' days')->format('Y-m-d'), $end->format('Y-m-d'));
    }

    /**
     * Real dates, from <= to <= today, at most 366 days.
     *
     * @throws InvalidArgumentException
     */
    public static function custom(string $from, string $to, ?string $today = null): self
    {
        $problem = self::problem($from, $to, $today);
        if ($problem !== null) {
            throw new InvalidArgumentException($problem['error']);
        }

        return new self($from, $to);
    }

    /**
     * What is wrong with these dates, and which field it is, or null when they make a range.
     *
     * @return array{field:string,error:string}|null
     */
    public static function problem(string $from, string $to, ?string $today = null): ?array
    {
        $start = self::date($from);
        if ($start === null) {
            return ['field' => 'from', 'error' => __('Enter a valid start date.')];
        }
        if ($from < self::FLOOR) {
            return ['field' => 'from', 'error' => __('The start date is too early.')];
        }
        $end = self::date($to);
        if ($end === null) {
            return ['field' => 'to', 'error' => __('Enter a valid end date.')];
        }
        $now = self::date($today ?? date('Y-m-d'));
        if ($end > $now) {
            return ['field' => 'to', 'error' => __('The end date cannot be in the future.')];
        }
        if ($start > $end) {
            return ['field' => 'from', 'error' => __('The start date must not be after the end date.')];
        }
        if ($start->modify('+' . (self::MAX_DAYS - 1) . ' days') < $end) {
            return ['field' => 'from', 'error' => __('Pick at most 366 days.')];
        }

        return null;
    }

    /**
     * The same number of days, just before this range.
     */
    public function previous(): self
    {
        $n = $this->count();

        return new self(
            self::date($this->from)->modify('-' . $n . ' days')->format('Y-m-d'),
            self::date($this->from)->modify('-1 day')->format('Y-m-d')
        );
    }

    /**
     * @return list<string> every date, oldest first
     */
    public function days(): array
    {
        $days = [];
        for ($d = self::date($this->from); $d->format('Y-m-d') <= $this->to; $d = $d->modify('+1 day')) {
            $days[] = $d->format('Y-m-d');
        }

        return $days;
    }

    public function count(): int
    {
        return count($this->days());
    }

    /**
     * A strict 'Y-m-d' date at midnight, or null.
     */
    public static function date(string $text): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $text);

        return $d !== false && $d->format('Y-m-d') === $text ? $d : null;
    }
}
