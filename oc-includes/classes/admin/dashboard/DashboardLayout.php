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

namespace mindstellar\admin\dashboard;

use mindstellar\model\KeyValue;

/**
 * Each admin's saved dashboard: the order, size and visibility of the widgets, and the chart choice. One
 * t_key_value row per admin. Rows for widgets that are gone or not allowed now stay in the row, so a plugin
 * turned back on returns as it was.
 */
final class DashboardLayout
{
    public const GROUP    = 'admin_dashboard';
    public const PINNED   = 'attention';
    public const MAX_ROWS = 100;

    private const ID_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)?$/';
    private const RANGES     = ['7', '30', '90', 'custom'];

    private KeyValue $kv;

    /** @var array<int,array{layout:list<array{id:string,size:string,hidden:bool}>,chart:array<string,mixed>}> */
    private array $rows = [];

    public function __construct(?KeyValue $kv = null)
    {
        $this->kv = $kv ?? new KeyValue();
    }

    /**
     * The widgets this admin sees, in their order. Saved rows come first (the ones not in $available are
     * skipped), then new widgets in default order. `attention` is always first, wide and visible.
     *
     * @param array<string,string> $available widget id => default size, in default order
     *
     * @return list<array{id:string,size:string,hidden:bool}>
     * @throws \mindstellar\database\DbException
     */
    public function arrange(int $admin, array $available): array
    {
        $out  = [];
        $done = [self::PINNED => true];
        if (isset($available[self::PINNED])) {
            $out[] = self::pinnedRow();
        }
        foreach ($this->row($admin)['layout'] as $row) {
            if (isset($available[$row['id']]) && !isset($done[$row['id']])) {
                $out[]            = $row;
                $done[$row['id']] = true;
            }
        }
        foreach ($available as $id => $size) {
            if (!isset($done[$id])) {
                $out[] = ['id' => (string) $id, 'size' => $size, 'hidden' => false];
            }
        }

        return $out;
    }

    /**
     * Save the posted layout, the full list in order. Unknown ids, bad sizes and repeats are dropped and at most
     * 100 rows are kept; saved rows the admin cannot see now follow the posted ones.
     *
     * @param array<mixed>         $posted    rows of `id`, `size`, `hidden`
     * @param array<string,string> $available widget id => default size
     *
     * @return list<array{id:string,size:string,hidden:bool}> the arranged list after the save
     * @throws \mindstellar\database\DbException
     */
    public function save(int $admin, array $posted, array $available): array
    {
        $old  = $this->row($admin);
        $rows = [self::pinnedRow()];
        $done = [self::PINNED => true];
        foreach ($posted as $row) {
            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
            $row = self::cleanRow($row);
            if ($row === null || isset($done[$row['id']]) || !isset($available[$row['id']])) {
                continue;
            }
            $rows[]           = $row;
            $done[$row['id']] = true;
        }
        foreach ($old['layout'] as $row) {
            if (count($rows) >= self::MAX_ROWS) {
                break;
            }
            if (!isset($available[$row['id']]) && !isset($done[$row['id']])) {
                $rows[]           = $row;
                $done[$row['id']] = true;
            }
        }
        $this->write($admin, ['layout' => $rows, 'chart' => $old['chart']]);

        return $this->arrange($admin, $available);
    }

    /**
     * Back to the default order, sizes and visibility. The chart choice stays.
     *
     * @throws \mindstellar\database\DbException
     */
    public function reset(int $admin): void
    {
        $this->write($admin, ['layout' => [], 'chart' => $this->row($admin)['chart']]);
    }

    /**
     * The saved chart choice, or the default for what is missing or broken.
     *
     * @return array{series:string,range:string,from:string,to:string,compare:bool}
     * @throws \mindstellar\database\DbException
     */
    public function chart(int $admin): array
    {
        return $this->row($admin)['chart'];
    }

    /**
     * Check a posted chart choice. A custom range needs real dates with from not after to; other ranges
     * ignore the dates. It does not check that the series exists or is allowed.
     *
     * @param array<mixed> $in `series`, `range`, `from`, `to`, `compare`
     *
     * @return array{chart:?array{series:string,range:string,from:string,to:string,compare:bool},field:string,error:string}
     */
    public static function checkChart(array $in): array
    {
        $fail = static fn (string $field, string $error): array => ['chart' => null, 'field' => $field, 'error' => $error];
        $series = $in['series'] ?? null;
        if (!is_string($series) || strlen($series) > 64 || preg_match(self::ID_PATTERN, $series) !== 1) {
            return $fail('series', __('Choose a series from the list.'));
        }
        $range = isset($in['range']) && (is_string($in['range']) || is_int($in['range'])) ? (string) $in['range'] : '';
        if (!in_array($range, self::RANGES, true)) {
            return $fail('range', __('Pick 7, 30 or 90 days, or a custom range.'));
        }
        $from = '';
        $to   = '';
        if ($range === 'custom') {
            $from = self::date($in['from'] ?? null);
            if ($from === '') {
                return $fail('from', __('Enter a valid start date.'));
            }
            $to = self::date($in['to'] ?? null);
            if ($to === '') {
                return $fail('to', __('Enter a valid end date.'));
            }
            if ($from > $to) {
                return $fail('from', __('The start date must not be after the end date.'));
            }
        }
        $compare = $in['compare'] ?? true;
        if (!is_bool($compare) && $compare !== 0 && $compare !== 1) {
            return $fail('compare', __('Choose whether to compare with the days before.'));
        }

        return ['chart' => ['series' => $series, 'range' => $range, 'from' => $from, 'to' => $to, 'compare' => (bool) $compare], 'field' => '', 'error' => ''];
    }

    /**
     * Save a chart choice that checkChart() passed. The layout stays.
     *
     * @param array{series:string,range:string,from:string,to:string,compare:bool} $chart
     *
     * @throws \mindstellar\database\DbException
     */
    public function saveChart(int $admin, array $chart): void
    {
        $this->write($admin, ['layout' => $this->row($admin)['layout'], 'chart' => $chart]);
    }

    /**
     * Delete one admin's saved row.
     *
     * @throws \mindstellar\database\DbException
     */
    public function forget(int $admin): void
    {
        $this->kv->delete(self::GROUP, (string) $admin);
        unset($this->rows[$admin]);
    }

    /**
     * @return array{id:string,size:string,hidden:bool}
     */
    private static function pinnedRow(): array
    {
        return ['id' => self::PINNED, 'size' => 'wide', 'hidden' => false];
    }

    /**
     * @return array{id:string,size:string,hidden:bool}|null
     */
    private static function cleanRow(mixed $row): ?array
    {
        if (!is_array($row) || !is_string($row['id'] ?? null) || !is_string($row['size'] ?? null)) {
            return null;
        }
        $hidden = $row['hidden'] ?? false;
        if (
            $row['id'] === self::PINNED || strlen($row['id']) > 64 || preg_match(self::ID_PATTERN, $row['id']) !== 1
            || !in_array($row['size'], DashboardWidget::SIZES, true) || (!is_bool($hidden) && $hidden !== 0 && $hidden !== 1)
        ) {
            return null;
        }

        return ['id' => $row['id'], 'size' => $row['size'], 'hidden' => (bool) $hidden];
    }

    private static function date(mixed $value): string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) !== 1) {
            return '';
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value ? $value : '';
    }

    /**
     * @return array{series:string,range:string,from:string,to:string,compare:bool}
     */
    private static function defaultChart(): array
    {
        return ['series' => osc_is_shop_mode() ? 'sales' : 'listings', 'range' => '7', 'from' => '', 'to' => '', 'compare' => true];
    }

    /**
     * @return array{layout:list<array{id:string,size:string,hidden:bool}>,chart:array{series:string,range:string,from:string,to:string,compare:bool}}
     * @throws \mindstellar\database\DbException
     */
    private function row(int $admin): array
    {
        if (isset($this->rows[$admin])) {
            return $this->rows[$admin];
        }
        $found = $this->kv->get(self::GROUP, (string) $admin);
        $data  = $found === null || $found['value'] === null ? null : json_decode($found['value'], true, 4);
        $layout = [];
        $chart  = self::defaultChart();
        if (is_array($data)) {
            $done = [];
            foreach (is_array($data['layout'] ?? null) ? $data['layout'] : [] as $row) {
                $row = self::cleanRow($row);
                if ($row !== null && !isset($done[$row['id']]) && count($layout) < self::MAX_ROWS) {
                    $layout[]         = $row;
                    $done[$row['id']] = true;
                }
            }
            if (is_array($data['chart'] ?? null)) {
                $checked = self::checkChart($data['chart']);
                $chart   = $checked['chart'] ?? $chart;
            }
        }

        return $this->rows[$admin] = ['layout' => $layout, 'chart' => $chart];
    }

    /**
     * @param array{layout:list<array{id:string,size:string,hidden:bool}>,chart:array<string,mixed>} $row
     *
     * @throws \mindstellar\database\DbException
     */
    private function write(int $admin, array $row): void
    {
        $this->kv->set(self::GROUP, (string) $admin, json_encode($row, JSON_THROW_ON_ERROR));
        unset($this->rows[$admin]);
    }
}
