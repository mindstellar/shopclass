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

namespace mindstellar\admin\stats\event;

use mindstellar\admin\stats\StatSeries;
use mindstellar\event\Bridged;
use mindstellar\event\Event;

/**
 * Plugins add their own daily series. A callback on `admin_stat_series` gets this event and calls
 * add(); it returns nothing. A bad or repeated series is left out and logged.
 */
final class StatSeriesCollecting extends Event implements Bridged
{
    /** @var array<string,StatSeries> */
    private array $series = [];

    public function add(StatSeries $series): void
    {
        $problem = $series->problem();
        if ($problem === null && !str_contains($series->id, '.')) {
            $problem = 'a plugin id looks like plugin.thing';
        }
        if ($problem === null && isset($this->series[$series->id])) {
            $problem = 'the id is already used';
        }
        if ($problem !== null) {
            error_log('The stat series "' . $series->id . '" cannot be added: ' . $problem . '.');

            return;
        }
        $this->series[$series->id] = $series;
    }

    /**
     * @return list<StatSeries>
     */
    public function series(): array
    {
        return array_values($this->series);
    }

    public static function legacyNames(): array
    {
        return ['admin_stat_series'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        try {
            $fn($this);
        } catch (\Throwable $e) {
            error_log('admin_stat_series: a callback failed: ' . $e->getMessage());
        }
    }
}
