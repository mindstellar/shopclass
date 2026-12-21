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

namespace mindstellar\admin\finder;

use AdminMenu;
use mindstellar\admin\finder\event\FinderRowsCollecting;
use mindstellar\admin\ModeratorAccess;
use mindstellar\admin\SettingsSearch;
use mindstellar\boot\CoreServices;
use Plugins;

/**
 * The list behind the admin's "Search admin" box: the pages, settings, actions and help this
 * admin may open, each as [type, label, path, url, aliases, priority]. Only pages the admin
 * can open are listed.
 */
final class AdminFinder
{
    public const TYPE_PAGE    = SettingsSearch::TYPE_PAGE;
    public const TYPE_SECTION = SettingsSearch::TYPE_SECTION;
    public const TYPE_FIELD   = SettingsSearch::TYPE_FIELD;
    public const TYPE_ACTION  = 3;
    public const TYPE_HELP    = 4;

    private function __construct()
    {
    }

    /**
     * Where the theme fetches the list, or null when this admin may not use the finder.
     */
    public static function url(): ?string
    {
        if (!osc_is_admin_user_logged_in() || osc_is_moderator()) {
            return null;
        }

        return osc_admin_base_url(true) . '?page=ajax&action=admin_index&v=' . self::version();
    }

    /**
     * Every row for the signed-in admin: menu pages, the settings rows as the settings search
     * gives them, then actions and help, core first. A settings screen comes once, from the
     * settings search, and no page shares a link with another page.
     *
     * @return array<int,array{0:int,1:string,2:string,3:string,4:string,5:int|null}>
     */
    public static function rows(): array
    {
        $moderator = (bool) osc_is_moderator();
        $pages     = ModeratorAccess::pages();
        $settings  = array();
        $screens   = array();
        if (!$moderator) {
            foreach (SettingsSearch::build() as $row) {
                if (!self::check($row[3], 'administrator', false, $pages)) {
                    continue;
                }
                $settings[] = $row;
                if ($row[0] === self::TYPE_PAGE) {
                    $screens[$row[3]] = true;
                }
            }
        }

        $entries = self::entries($moderator, $pages);
        $subUrls = array();
        $byId    = array();
        foreach ($entries as $entry) {
            if ($entry[2] !== array()) {
                $subUrls[$entry[3]] = true;
            }
            $byId[$entry[0]] ??= $entry;
        }

        // Each item is a row with its group, its key in the default order, and whether core added it.
        $items = array();
        $seen  = $screens;
        foreach ($entries as [$id, $title, $path, $url]) {
            // A section that opens the same screen as one of its entries is listed by that entry.
            if ($title === '' || isset($seen[$url]) || ($path === array() && isset($subUrls[$url]))) {
                continue;
            }
            $seen[$url] = true;
            $items[]    = array(array(self::TYPE_PAGE, $title, implode(' › ', $path), $url, '', null), FinderCatalogue::GROUP_PAGES, $id, true);
        }
        foreach ($settings as $row) {
            $fragment = (string) parse_url($row[3], PHP_URL_FRAGMENT);
            $items[]  = array(
                array($row[0], $row[1], $row[2], $row[3], $row[4], null),
                $row[0] === self::TYPE_PAGE ? FinderCatalogue::GROUP_PAGES : FinderCatalogue::GROUP_SETTINGS,
                str_starts_with($fragment, 'field-') ? substr($fragment, 6) : '',
                true,
            );
        }

        $event = self::collect();
        foreach (FinderCatalogue::actions() as ['id' => $id, 'entry' => $entryId, 'label' => $label, 'query' => $query, 'aliases' => $aliases]) {
            $entry = $byId[$entryId] ?? null;
            $url   = osc_admin_base_url(true) . '?page=' . $query;
            if ($entry === null || !self::check($url, $entry[4], $moderator, $pages)) {
                continue;
            }
            $path    = $entry[2] === array() ? $entry[1] : implode(' › ', $entry[2]);
            $items[] = array(array(self::TYPE_ACTION, $label, $path, $url, $aliases, null), FinderCatalogue::GROUP_ACTIONS, $id, true);
        }
        foreach ($event->actions() as $action) {
            if (self::check($action['url'], $action['moderator'] ? 'moderator' : 'administrator', $moderator, $pages)) {
                $items[] = array(array(self::TYPE_ACTION, $action['label'], $action['path'], $action['url'], $action['aliases'], $action['priority']), FinderCatalogue::GROUP_ACTIONS, '', false);
            }
        }

        $help = __('Help');
        foreach (FinderCatalogue::help() as $topic) {
            $items[] = array(array(self::TYPE_HELP, $topic['label'], $help . ' › ' . $topic['section'], $topic['url'], $topic['aliases'], null), FinderCatalogue::GROUP_HELP, $topic['id'], true);
        }
        foreach ($event->help() as $topic) {
            $path    = $topic['path'] === '' ? $help : $help . ' › ' . $topic['path'];
            $items[] = array(array(self::TYPE_HELP, $topic['label'], $path, $topic['url'], $topic['aliases'], $topic['priority']), FinderCatalogue::GROUP_HELP, '', false);
        }

        return self::prioritise($items);
    }

    /**
     * Number the suggested rows of each group 1, 2, 3...: core rows in the default order, plugin
     * rows by the priority they asked for, core first on a tie.
     *
     * @param list<array{0:array{0:int,1:string,2:string,3:string,4:string,5:int|null},1:string,2:string,3:bool}> $items
     *
     * @return array<int,array{0:int,1:string,2:string,3:string,4:string,5:int|null}>
     */
    private static function prioritise(array $items): array
    {
        $rows   = array_column($items, 0);
        $ranked = array();
        $orders = array();
        $taken  = array();
        foreach ($items as $i => [$row, $group, $key, $core]) {
            $orders[$group] ??= array_flip(FinderCatalogue::order($group));
            if ($core && isset($orders[$group][$key]) && !isset($taken[$group][$key])) {
                $taken[$group][$key] = true;
                $ranked[$group][]    = array($orders[$group][$key] + 1, 0, $i);
            } elseif (!$core && $row[5] !== null) {
                $ranked[$group][] = array($row[5], 1, $i);
            }
        }
        foreach ($ranked as $list) {
            sort($list);
            foreach ($list as $n => [, , $i]) {
                $rows[$i][5] = $n + 1;
            }
        }

        return $rows;
    }

    /** The plugin rows, from one dispatch of the finder event. */
    private static function collect(): FinderRowsCollecting
    {
        $event = new FinderRowsCollecting();
        try {
            CoreServices::dispatcher()->dispatch($event);
        } catch (\Throwable $e) {
            error_log('AdminFinder: admin_finder_rows failed: ' . $e->getMessage());
        }

        return $event;
    }

    /**
     * The key on the list's URL. It changes when anything the list depends on changes, so
     * the browser fetches the list again.
     */
    public static function version(): string
    {
        $moderator = (bool) osc_is_moderator();
        $menu      = array();
        foreach (self::entries($moderator, ModeratorAccess::pages()) as [$id, $title, , $url, $cap]) {
            $menu[] = $id . "\t" . $title . "\t" . $cap . "\t" . $url;
        }
        $plugins = array();
        foreach (Plugins::listEnabled() as $path) {
            $file      = osc_plugins_path() . $path;
            $plugins[] = $path . ':' . (is_file($file) ? (int) filemtime($file) : 0);
        }

        // SettingsSearch::version() already covers the core version, locale, mode, billing and plugin list.
        return substr(md5(implode("\n", array(
            SettingsSearch::version(),
            $moderator ? 'm' : 'a',
            osc_billing_credits_enabled() ? 'c' : '',
            implode("\n", $menu),
            implode(',', ModeratorAccess::pages()),
            implode(',', $plugins),
        ))), 0, 12);
    }

    /**
     * The menu entries this admin may open.
     *
     * @param string[] $pages
     *
     * @return array<int,array{0:string,1:string,2:string[],3:string,4:string}>
     */
    private static function entries(bool $moderator, array $pages): array
    {
        return array_values(array_filter(
            AdminMenu::getInstance()->finderEntries($moderator),
            static fn (array $entry): bool => self::check($entry[3], $entry[4], $moderator, $pages)
        ));
    }

    /**
     * @param string[] $pages the pages a moderator may open
     */
    private static function check(string $url, string $capability, bool $moderator, array $pages): bool
    {
        $base = osc_admin_base_url();
        if ($base === '' || strpos($url, $base) !== 0 || preg_match('/[\x00-\x20\\\\]/', $url)) {
            return false;
        }
        // Only the admin's own front file: no other path on or above the admin folder.
        $file = preg_split('/[?#]/', substr($url, strlen($base)), 2)[0] ?? '';
        if ($file !== '' && $file !== 'index.php') {
            return false;
        }
        if (!$moderator) {
            return true;
        }
        if ($capability !== 'moderator') {
            return false;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $page = $query['page'] ?? '';

        return is_string($page) && in_array($page, $pages, true);
    }
}
