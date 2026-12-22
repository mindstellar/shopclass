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

namespace mindstellar\admin\dashboard\event;

use mindstellar\admin\dashboard\DashboardWidget;
use mindstellar\event\Bridged;
use mindstellar\event\Event;

/**
 * Plugins add dashboard widgets. A callback on `admin_dashboard_widgets` gets this event and calls add(); it
 * returns nothing.
 */
final class DashboardWidgetsCollecting extends Event implements Bridged
{
    /** @var list<DashboardWidget> */
    private array $widgets = [];

    public function add(DashboardWidget $widget): void
    {
        $this->widgets[] = $widget;
    }

    /**
     * @return list<DashboardWidget>
     */
    public function widgets(): array
    {
        return $this->widgets;
    }

    public static function legacyNames(): array
    {
        return ['admin_dashboard_widgets'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        try {
            $fn($this);
        } catch (\Throwable $e) {
            error_log('admin_dashboard_widgets: a callback failed: ' . $e->getMessage());
        }
    }
}
