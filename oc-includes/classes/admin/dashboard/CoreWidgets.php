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

namespace mindstellar\admin\dashboard;

use mindstellar\admin\ModeratorAccess;
use mindstellar\admin\review\ReviewQueue;
use mindstellar\admin\stats\StatCatalogue;
use mindstellar\admin\ThemeParts;
use mindstellar\billing\OrderStore;

/**
 * The six dashboard widgets core ships. Each one prints its `dashboard/` theme part; the numbers are
 * read only when the part is drawn, so a hidden or later widget costs no queries on page load.
 */
final class CoreWidgets
{
    private const PARTS = [
        'attention'  => 'dashboard/attention.php',
        'totals'     => 'dashboard/totals.php',
        'to_ship'    => 'dashboard/to-ship.php',
        'activity'   => 'dashboard/activity.php',
        'categories' => 'dashboard/categories.php',
        'system'     => 'dashboard/system.php',
    ];

    private const LAST_WEEK = ['range' => '7', 'from' => '', 'to' => '', 'compare' => true];

    /** @var array<string,int>|null */
    private ?array $counts = null;

    /** @var array<string,mixed> what was read already, so a widget and viewVars() share one query */
    private array $facts = [];

    public function __construct(
        private readonly int $admin,
        private readonly bool $moderator,
        private readonly StatCatalogue $stats,
        private readonly DashboardLayout $layout
    ) {
    }

    /**
     * The widgets that fit this site and viewer, in default order. Access is left to the caller, which
     * checks each widget's capability and page.
     *
     * @return list<DashboardWidget>
     */
    public function widgets(): array
    {
        $out = [
            $this->widget('attention', __('Needs attention'), 'bi-bell', 'wide', 'moderator'),
        ];
        if ($this->totalRows() !== []) {
            $out[] = $this->widget('totals', __('Totals'), 'bi-speedometer2', 'wide', 'moderator');
        }
        if (osc_is_shop_mode() && osc_billing_enabled()) {
            $out[] = $this->widget('to_ship', __('To ship'), 'bi-truck', 'medium');
        }
        if ($this->stats->allowed($this->moderator) !== []) {
            $out[] = $this->widget('activity', __('Statistics'), 'bi-graph-up', 'medium', 'moderator', 'stats');
        }
        $out[] = $this->widget('categories', osc_mode_text(__('Listings by category'), __('Products by category')), 'bi-diagram-3', 'medium', 'moderator', 'items');
        $out[] = $this->widget('system', __('System status'), 'bi-cpu', 'small');

        return $out;
    }

    /**
     * The widget's body at the size the admin chose.
     */
    public function html(string $id, string $title, string $sign, string $size): string
    {
        return ThemeParts::render(self::PARTS[$id], [
            'widget' => ['id' => $id, 'title' => $title, 'sign' => $sign, 'size' => $size, 'data' => $this->data($id)],
        ]);
    }

    /**
     * The fixed view variables of the dashboard, for admin themes that draw it on their own.
     *
     * @return array<string,mixed>
     */
    public function viewVars(): array
    {
        $vars = [
            'numItemsPerCategory' => $this->tree(),
            'numUsers'            => $this->users(),
            'numItems'            => $this->listings(),
            'numPendingComments'  => $this->counts()['comment.pending'] ?? 0,
            'numReportedItems'    => ReviewQueue::reportedListings($this->counts()),
            'attention'           => osc_admin_notices()->attention(),
            'item_stats'          => $this->elevenDays('listings'),
            'user_stats'          => $this->elevenDays('users'),
        ];
        if (osc_is_shop_mode() && osc_billing_enabled() && !$this->moderator) {
            $toShip         = $this->toShip();
            $vars['toShip'] = ['count' => $toShip['count'], 'orders' => $toShip['orders']];
        }

        return $vars;
    }

    /**
     * Today and the 10 days before, from the same 14 days the totals read.
     *
     * @return array<string,int>
     */
    private function elevenDays(string $series): array
    {
        $allowed = $this->stats->allowed($this->moderator);
        if (!isset($allowed[$series])) {
            return [];
        }
        $report = $this->stats->report($allowed[$series], self::LAST_WEEK);
        $days   = ($report->previous->days ?? []) + $report->days;

        return array_map(static fn (?int $n): int => $n ?? 0, array_slice($days, -11, null, true));
    }

    /**
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return T
     */
    private function once(string $key, \Closure $read): mixed
    {
        if (!array_key_exists($key, $this->facts)) {
            $this->facts[$key] = $read();
        }

        return $this->facts[$key];
    }

    private function listings(): int
    {
        return $this->once('listings', static fn (): int => (int) \Item::getInstance()->count());
    }

    private function users(): int
    {
        return $this->once('users', static fn (): int => (int) \User::getInstance()->count());
    }

    /**
     * @return array<mixed>
     */
    private function tree(): array
    {
        return $this->once('tree', static fn (): array => osc_get_non_empty_categories());
    }

    private function widget(string $id, string $title, string $sign, string $size, string $capability = 'administrator', string $page = ''): DashboardWidget
    {
        return new DashboardWidget(
            $id,
            $title,
            function () use ($id, $title, $sign, $size): void {
                echo $this->html($id, $title, $sign, $size);
            },
            $sign,
            $size,
            $capability,
            $page
        );
    }

    /**
     * @return array<string,mixed>
     */
    private function data(string $id): array
    {
        return match ($id) {
            'attention'  => $this->attention(),
            'totals'     => ['rows' => $this->totals()],
            'to_ship'    => $this->toShip(),
            'activity'   => $this->activity(),
            'categories' => ['tree' => $this->tree()],
            default      => ['rows' => $this->system()],
        };
    }

    /**
     * @return array<string,int>
     */
    private function counts(): array
    {
        return $this->counts ??= ReviewQueue::getInstance()->counts();
    }

    /**
     * @return array{review:list<array{id:string,count:int,text:string,url:string}>,notices:array<mixed>}
     */
    private function attention(): array
    {
        $counts = $this->counts();
        $review = [];
        foreach (ReviewQueue::getInstance()->visible($this->moderator) as $kind) {
            $n = $counts[$kind->id] ?? 0;
            if ($n > 0) {
                $review[] = ['id' => $kind->id, 'count' => $n, 'text' => $kind->text($n), 'url' => osc_admin_base_url(true) . $kind->link];
            }
        }

        return ['review' => $review, 'notices' => osc_admin_notices()->attention()];
    }

    /**
     * What each totals row needs, for the rows this viewer may open. No queries.
     *
     * @return list<array{id:string,label:string,url:string,page:string,series:string}>
     */
    private function totalRows(): array
    {
        $base = osc_admin_base_url(true);
        $rows = [
            ['listings', osc_mode_text(__('Listings'), __('Products')), $base . '?page=items', 'items', 'listings'],
            ['users', __('Users'), $base . '?page=users', 'users', 'users'],
            ['comments', __('Comments to moderate'), $base . '?page=comments', 'comments', ''],
            ['reported', osc_mode_text(__('Reported listings'), __('Reported products')), $base . '?page=items&action=items_reported&sort=spam', 'items', ''],
        ];
        if (osc_is_shop_mode() && osc_billing_enabled()) {
            $rows[] = ['orders', __('Orders'), $base . '?page=billing', 'billing', 'orders'];
            $rows[] = ['sales', __('Sales'), $base . '?page=billing', 'billing', 'sales'];
        }
        $out = [];
        foreach ($rows as [$id, $label, $url, $page, $series]) {
            if (ModeratorAccess::may('moderator', $page, $this->moderator)) {
                $out[] = ['id' => $id, 'label' => $label, 'url' => $url, 'page' => $page, 'series' => $series];
            }
        }

        return $out;
    }

    /**
     * @return list<array{id:string,label:string,url:string,all:?int,report:?\mindstellar\admin\stats\StatReport,flag:bool}>
     */
    private function totals(): array
    {
        $out = [];
        foreach ($this->totalRows() as $row) {
            $all = match ($row['id']) {
                'listings' => $this->listings(),
                'users'    => $this->users(),
                'comments' => $this->counts()['comment.pending'] ?? 0,
                'reported' => ReviewQueue::reportedListings($this->counts()),
                default    => null,
            };
            $series = $row['series'] === '' ? null : $this->stats->find($row['series'], $this->moderator);
            $out[]  = [
                'id'     => $row['id'],
                'label'  => $row['label'],
                'url'    => $row['url'],
                'all'    => $all === null ? null : (int) $all,
                'report' => $series === null ? null : $this->stats->report($series, self::LAST_WEEK),
                'flag'   => in_array($row['id'], ['comments', 'reported'], true) && (int) $all > 0,
            ];
        }

        return $out;
    }

    /**
     * @return array{count:int,orders:list<array<string,mixed>>,url:string}
     */
    private function toShip(): array
    {
        return [
            'count'  => $this->counts()['order.to_ship'] ?? 0,
            'orders' => $this->once('to_ship', static fn (): array => OrderStore::oldestToShip(5)),
            'url'    => osc_admin_base_url(true) . '?page=billing&toShip=1',
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function activity(): array
    {
        $choice  = $this->stats->resolve($this->layout->chart($this->admin), $this->moderator);
        $allowed = $this->stats->allowed($this->moderator);
        $series  = [];
        foreach ($allowed as $s) {
            $series[] = ['id' => $s->id, 'label' => $s->label];
        }
        $base = osc_admin_base_url(true);

        return [
            'series' => $series,
            'choice' => $choice,
            'report' => $choice === null ? null : $this->stats->report($allowed[$choice['series']], $choice),
            'links'  => [
                ['label' => osc_mode_text(__('Listing statistics'), __('Product statistics')), 'url' => $base . '?page=stats&action=items'],
                ['label' => __('User statistics'), 'url' => $base . '?page=stats&action=users'],
            ],
        ];
    }

    /**
     * @return list<array{label:string,value:string}>
     */
    private function system(): array
    {
        $free = function_exists('disk_free_space') ? @disk_free_space(osc_uploads_path()) : false;

        return [
            ['label' => __('ShopClass version'), 'value' => OSCLASS_VERSION],
            ['label' => __('PHP version'), 'value' => PHP_VERSION],
            ['label' => __('Free disk space'), 'value' => is_numeric($free) && $free > 0 ? \mindstellar\utility\Formatting::bytes((int) $free) : '—'],
            ['label' => __('Max upload size'), 'value' => ini_get('upload_max_filesize') ?: '—'],
            ['label' => __('Memory limit'), 'value' => ini_get('memory_limit') ?: '—'],
        ];
    }
}
