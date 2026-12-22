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

use mindstellar\admin\dashboard\event\DashboardWidgetsCollecting;
use mindstellar\admin\ModeratorAccess;
use mindstellar\admin\stats\StatCatalogue;
use mindstellar\admin\stats\StatRange;
use mindstellar\admin\ThemeParts;
use mindstellar\boot\CoreServices;
use mindstellar\database\DbException;

/**
 * The dashboard for one admin: the widgets they may see, in their saved order, each with its markup or
 * the state the theme should show instead. Core and plugin widgets go through the same checks.
 */
final class Dashboard
{
    private DashboardLayout $layout;
    private StatCatalogue $stats;

    /** @var array<string,CoreWidgets> */
    private array $core = [];

    /** @var array<int,array<string,DashboardWidget>> */
    private array $lists = [];

    public function __construct(?DashboardLayout $layout = null, ?StatCatalogue $stats = null)
    {
        $this->layout = $layout ?? new DashboardLayout();
        $this->stats  = $stats ?? new StatCatalogue();
    }

    /**
     * What the theme prints. Hidden and async widgets are not drawn here; their state is `later`.
     * A widget that fails gives `error` and the others carry on.
     *
     * @return array{widgets:list<array{id:string,title:string,sign:string,size:string,hidden:bool,pinned:bool,state:string,html:string}>,sizes:list<string>,save_url:string,widget_url:string}
     * @throws \mindstellar\database\DbException
     */
    public function board(int $admin, bool $moderator): array
    {
        $core    = $this->core($admin, $moderator);
        $widgets = $this->widgets($core, $moderator);
        $out     = [];
        foreach ($this->arranged($admin, $widgets) as $row) {
            $widget = $widgets[$row['id']];
            $state  = 'later';
            $html   = '';
            if (!$row['hidden'] && !$widget->async) {
                try {
                    $html  = $this->draw($widget, $row['size'], $core);
                    $state = 'ready';
                } catch (\Throwable $e) {
                    error_log('Dashboard: the widget "' . $widget->id . '" failed: ' . $e->getMessage());
                    $state = 'error';
                }
            }
            $out[] = [
                'id'     => $widget->id,
                'title'  => $widget->title,
                'sign'   => $widget->sign,
                'size'   => $row['size'],
                'hidden' => $row['hidden'],
                'pinned' => $row['id'] === DashboardLayout::PINNED,
                'state'  => $state,
                'html'   => $html,
            ];
        }
        $base = osc_admin_base_url(true);

        return [
            'widgets'    => $out,
            'sizes'      => DashboardWidget::SIZES,
            'save_url'   => $base . '?page=ajax&action=dashboard_save',
            'widget_url' => $base . '?page=ajax&action=dashboard_widget',
        ];
    }

    /**
     * The view variables the dashboard had before the board, which other admin themes read. They share
     * their queries with board().
     *
     * @return array<string,mixed>
     */
    public function viewVars(int $admin, bool $moderator): array
    {
        return $this->core($admin, $moderator)->viewVars();
    }

    /**
     * One widget's body, whether it is hidden or async. Null when there is no such widget or this admin may
     * not see it; both look the same.
     *
     * @throws \Throwable when the widget's own code fails; the open buffers are closed first
     * @throws \mindstellar\database\DbException
     */
    public function render(string $id, int $admin, bool $moderator): ?string
    {
        $core    = $this->core($admin, $moderator);
        $widgets = $this->widgets($core, $moderator);
        if (!isset($widgets[$id])) {
            return null;
        }
        $size = $widgets[$id]->size;
        foreach ($this->arranged($admin, $widgets) as $row) {
            if ($row['id'] === $id) {
                $size = $row['size'];
            }
        }

        return $this->draw($widgets[$id], $size, $core);
    }

    /**
     * Widget id => default size for what this viewer may see; the ids a saved layout may use.
     *
     * @return array<string,string>
     */
    public function available(int $admin, bool $moderator): array
    {
        return $this->sizes($this->widgets($this->core($admin, $moderator), $moderator));
    }

    /**
     * Save the posted order, sizes and hidden flags.
     *
     * @param array<mixed> $rows
     *
     * @return list<array{id:string,size:string,hidden:bool}> the arranged list after the save
     * @throws \mindstellar\database\DbException
     */
    public function saveLayout(int $admin, bool $moderator, array $rows): array
    {
        return $this->layout->save($admin, $rows, $this->available($admin, $moderator));
    }

    /**
     * Drop the saved order and sizes; the chart choice stays.
     *
     * @return list<array{id:string,size:string,hidden:bool}> the default list
     * @throws \mindstellar\database\DbException
     */
    public function reset(int $admin, bool $moderator): array
    {
        $this->layout->reset($admin);

        return $this->layout->arrange($admin, $this->available($admin, $moderator));
    }

    /**
     * Save the Statistics widget's chart choice.
     *
     * @param array<mixed> $in `series`, `range`, `from`, `to`, `compare`
     *
     * @return array{problem:array{status:int,field:string,error:string}|null,widgets:list<array{id:string,size:string,hidden:bool}>}
     * @throws \mindstellar\database\DbException
     */
    public function saveChart(int $admin, bool $moderator, array $in): array
    {
        $available = $this->available($admin, $moderator);
        $fail      = static fn (int $status, string $field, string $error): array => ['problem' => ['status' => $status, 'field' => $field, 'error' => $error], 'widgets' => []];
        if (!isset($available['activity'])) {
            return $fail(404, '', '');
        }
        $problem = ($in['range'] ?? null) !== 'custom' ? null : StatRange::problem(
            is_string($in['from'] ?? null) ? $in['from'] : '',
            is_string($in['to'] ?? null) ? $in['to'] : ''
        );
        if ($problem !== null) {
            return $fail(400, $problem['field'], $problem['error']);
        }
        $checked = DashboardLayout::checkChart($in);
        if ($checked['chart'] === null || $this->stats->find($checked['chart']['series'], $moderator) === null) {
            return $fail(400, $checked['field'] !== '' ? $checked['field'] : 'series', $checked['error'] !== '' ? $checked['error'] : __('Choose a series from the list.'));
        }
        $this->layout->saveChart($admin, $checked['chart']);

        return ['problem' => null, 'widgets' => $this->layout->arrange($admin, $available)];
    }

    /**
     * Forget the saved dashboards of admins that were deleted. A failure is logged, not thrown.
     *
     * @param array<mixed> $ids
     */
    public static function forgetAdmins(array $ids): void
    {
        try {
            $layout = new DashboardLayout();
            foreach ($ids as $id) {
                $layout->forget((int) $id);
            }
        } catch (\Throwable $e) {
            error_log('Dashboard: saved dashboards were not removed: ' . $e->getMessage());
        }
    }

    /**
     * The saved layout, or the default order with nothing hidden when it cannot be read.
     *
     * @param array<string,DashboardWidget> $widgets
     *
     * @return list<array{id:string,size:string,hidden:bool}>
     */
    private function arranged(int $admin, array $widgets): array
    {
        try {
            return $this->layout->arrange($admin, $this->sizes($widgets));
        } catch (DbException $e) {
            error_log('Dashboard: the saved layout could not be read: ' . $e->getMessage());

            return array_values(array_map(
                static fn (DashboardWidget $w): array => ['id' => $w->id, 'size' => $w->size, 'hidden' => false],
                $widgets
            ));
        }
    }

    private function core(int $admin, bool $moderator): CoreWidgets
    {
        return $this->core[$admin . ($moderator ? 'm' : 'a')] ??= new CoreWidgets($admin, $moderator, $this->stats, $this->layout);
    }

    /**
     * @param array<string,DashboardWidget> $widgets
     *
     * @return array<string,string>
     */
    private function sizes(array $widgets): array
    {
        return array_map(static fn (DashboardWidget $w): string => $w->size, $widgets);
    }

    /**
     * Core widgets, then plugin ones, that this viewer may see, in default order and by id.
     *
     * @return array<string,DashboardWidget>
     */
    private function widgets(CoreWidgets $core, bool $moderator): array
    {
        $key = spl_object_id($core);
        if (isset($this->lists[$key])) {
            return $this->lists[$key];
        }
        $all = [];
        foreach (array_merge($core->widgets(), $this->plugins()) as $widget) {
            if (!isset($all[$widget->id]) && ModeratorAccess::may($widget->capability, $widget->page, $moderator)) {
                $all[$widget->id] = $widget;
            }
        }

        return $this->lists[$key] = $all;
    }

    /**
     * @return list<DashboardWidget> the plugin widgets that are fit to show
     */
    private function plugins(): array
    {
        $event = new DashboardWidgetsCollecting();
        try {
            CoreServices::dispatcher()->dispatch($event);
        } catch (\Throwable $e) {
            error_log('Dashboard: admin_dashboard_widgets failed: ' . $e->getMessage());
        }
        $out = [];
        foreach ($event->widgets() as $widget) {
            $problem = $widget->pluginProblem();
            if ($problem === null && isset($out[$widget->id])) {
                $problem = 'the id is already used';
            }
            if ($problem !== null) {
                error_log('Dashboard: the widget "' . $widget->id . '" was left out: ' . $problem . '.');
                continue;
            }
            $out[$widget->id] = $widget;
        }

        return array_values($out);
    }

    private function draw(DashboardWidget $widget, string $size, CoreWidgets $core): string
    {
        if (in_array($widget->id, DashboardWidget::CORE_IDS, true)) {
            return $core->html($widget->id, $widget->title, $widget->sign, $size);
        }

        return ThemeParts::capture($widget->render);
    }
}
