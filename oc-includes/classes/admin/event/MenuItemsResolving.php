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

namespace mindstellar\admin\event;

use mindstellar\event\Bridged;
use mindstellar\event\Event;

/** Sidebar labels and icons. The menu ids and their owners stay fixed across listeners. */
final class MenuItemsResolving extends Event implements Bridged
{
    public function __construct(private array $items)
    {
    }

    public function items(): array
    {
        return $this->items;
    }

    public function setItems(array $items): void
    {
        foreach ($this->items as $id => $menu) {
            $next = $items[$id] ?? null;
            if (!is_array($next) || $next === $menu) {
                continue;
            }
            foreach (['title', 'icon', 'group'] as $field) {
                $value = $next[$field] ?? null;
                if (is_string($value) && ($field !== 'title' || trim($value) !== '')) {
                    $this->items[$id][$field] = $value;
                }
            }
            if (!is_array($next['sub'] ?? null)) {
                continue;
            }
            foreach ($menu['sub'] as $key => $entry) {
                $child = $next['sub'][$key] ?? null;
                if (is_array($child) && is_string($child['title'] ?? null) && trim($child['title']) !== '') {
                    $this->items[$id]['sub'][$key]['title'] = $child['title'];
                }
            }
        }
    }

    public static function legacyNames(): array
    {
        return ['admin_menu_items'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        $items = $fn($this->items);
        if (is_array($items)) {
            $this->setItems($items);
        }
    }
}
