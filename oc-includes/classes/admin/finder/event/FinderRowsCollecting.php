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

namespace mindstellar\admin\finder\event;

use mindstellar\event\Bridged;
use mindstellar\event\Event;
use mindstellar\utility\Sanitize;

/**
 * Plugins add action and help rows to the admin finder. A listener or an old `admin_finder_rows`
 * callback calls addAction() and addHelp() on the event it is given.
 */
final class FinderRowsCollecting extends Event implements Bridged
{
    /** @var list<array{label:string,url:string,path:string,aliases:string,priority:?int,moderator:bool}> */
    private array $actions = [];

    /** @var list<array{label:string,url:string,path:string,aliases:string,priority:?int}> */
    private array $help = [];

    /**
     * Add a "new" form or a confirm screen; it must not change data on GET. The URL must be on the
     * admin base. A bad row is refused and logged.
     */
    public function addAction(string $label, string $url, string $path = '', string $aliases = '', ?int $priority = null, bool $moderator = false): void
    {
        $label = self::plain($label);
        if ($label === '' || !self::onAdminBase($url) || !self::validPriority($priority)) {
            error_log('The finder action "' . $label . '" cannot be added.');

            return;
        }
        $this->actions[] = [
            'label'     => $label,
            'url'       => $url,
            'path'      => self::plain($path),
            'aliases'   => self::plain($aliases),
            'priority'  => $priority,
            'moderator' => $moderator,
        ];
    }

    /**
     * Add a help link. The URL must be https://; core shows the path under "Help". A bad row is
     * refused and logged.
     */
    public function addHelp(string $label, string $url, string $aliases = '', ?int $priority = null, string $path = ''): void
    {
        $label = self::plain($label);
        if ($label === '' || !self::isHttps($url) || !self::validPriority($priority)) {
            error_log('The finder help link "' . $label . '" cannot be added.');

            return;
        }
        $this->help[] = [
            'label'    => $label,
            'url'      => $url,
            'path'     => self::plain($path),
            'aliases'  => self::plain($aliases),
            'priority' => $priority,
        ];
    }

    /**
     * @return list<array{label:string,url:string,path:string,aliases:string,priority:?int,moderator:bool}>
     */
    public function actions(): array
    {
        return $this->actions;
    }

    /**
     * @return list<array{label:string,url:string,path:string,aliases:string,priority:?int}>
     */
    public function help(): array
    {
        return $this->help;
    }

    public static function legacyNames(): array
    {
        return ['admin_finder_rows'];
    }

    public function applyLegacy(string $name, callable $fn): void
    {
        $fn($this);
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Sanitize::stripTags($text)));
    }

    private static function validPriority(?int $priority): bool
    {
        return $priority === null || $priority >= 1;
    }

    private static function clean(string $url): bool
    {
        return $url !== '' && !preg_match('/[\x00-\x20\x7f]/', $url);
    }

    private static function onAdminBase(string $url): bool
    {
        return self::clean($url) && str_starts_with($url, osc_admin_base_url());
    }

    private static function isHttps(string $url): bool
    {
        return self::clean($url) && str_starts_with($url, 'https://') && strlen($url) > 8;
    }
}
