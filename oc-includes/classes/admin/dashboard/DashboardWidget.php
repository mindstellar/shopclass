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

/**
 * One panel on the admin dashboard. Plugins add theirs on `admin_dashboard_widgets`; see the event for the call.
 */
final readonly class DashboardWidget
{
    public const ID_PATTERN = '/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/';

    /** The ids core uses; a plugin's widget may not take one. */
    public const CORE_IDS = ['attention', 'totals', 'to_ship', 'activity', 'categories', 'system'];

    public const SIZES        = ['small', 'medium', 'wide'];
    public const CAPABILITIES = ['administrator', 'moderator'];

    /**
     * @param string        $id         `plugin.thing` for a plugin; core uses single words
     * @param string        $title      plain text, already translated
     * @param \Closure():void $render   prints the body only, no frame and no title; the plugin escapes its own HTML
     * @param string        $sign       an icon class such as `bi-grid`
     * @param string        $capability `administrator`, or `moderator` to let moderators see it
     * @param string        $page       with `moderator`: the admin page the moderator must also be allowed to open
     * @param bool          $async      true: the page prints the frame and the body loads later
     */
    public function __construct(
        public string $id,
        public string $title,
        public \Closure $render,
        public string $sign = 'bi-grid',
        public string $size = 'medium',
        public string $capability = 'administrator',
        public string $page = '',
        public bool $async = false
    ) {
    }

    /**
     * What is wrong with this widget as a plugin's, or null when it is fit to show.
     */
    public function pluginProblem(): ?string
    {
        if (strlen($this->id) > 64 || preg_match(self::ID_PATTERN, $this->id) !== 1) {
            return 'the id must look like plugin.thing, at most 64 characters';
        }
        if (in_array($this->id, self::CORE_IDS, true)) {
            return 'the id is one core uses';
        }

        return $this->shapeProblem();
    }

    /**
     * What is wrong with the title, size, capability or icon, or null.
     */
    public function shapeProblem(): ?string
    {
        if (trim($this->title) === '') {
            return 'the title is empty';
        }
        if (!in_array($this->size, self::SIZES, true)) {
            return 'the size must be small, medium or wide';
        }
        if (!in_array($this->capability, self::CAPABILITIES, true)) {
            return 'the capability must be administrator or moderator';
        }
        if (preg_match('/^bi-[a-z0-9-]+$/', $this->sign) !== 1) {
            return 'the sign must be a bi- icon class';
        }

        return null;
    }
}
