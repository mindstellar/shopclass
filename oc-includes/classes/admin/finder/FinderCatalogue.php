<?php

declare(strict_types=1);

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\admin\finder;

use mindstellar\utility\ProjectLinks;

/**
 * What the admin finder lists besides menu pages and settings: "new" forms and docs topics,
 * with the default order of each group. Labels are translated when asked for.
 */
final class FinderCatalogue
{
    public const GROUP_PAGES    = 'pages';
    public const GROUP_SETTINGS = 'settings';
    public const GROUP_ACTIONS  = 'actions';
    public const GROUP_HELP     = 'help';

    private function __construct()
    {
    }

    /**
     * Actions that open a form or a confirm screen. Each belongs to a menu entry and shows
     * only when that entry does.
     *
     * @return list<array{id: string, entry: string, label: string, query: string, aliases: string}>
     */
    public static function actions(): array
    {
        return [
            ['id' => 'new_item', 'entry' => 'items_manage', 'label' => osc_mode_text(__('New listing'), __('New product')), 'query' => 'items&action=post', 'aliases' => __('add create post sell')],
            ['id' => 'new_user', 'entry' => 'users_manage', 'label' => __('New user'), 'query' => 'users&action=create', 'aliases' => __('add create member account')],
            ['id' => 'new_admin', 'entry' => 'users_administrators_manage', 'label' => __('New administrator'), 'query' => 'admins&action=add', 'aliases' => __('add create admin moderator')],
            ['id' => 'new_ban_rule', 'entry' => 'users_ban', 'label' => __('New ban rule'), 'query' => 'users&action=create_ban_rule', 'aliases' => __('add create block ip email')],
            ['id' => 'new_page', 'entry' => 'pages', 'label' => __('New page'), 'query' => 'pages&action=add', 'aliases' => __('add create static')],
            ['id' => 'new_currency', 'entry' => 'settings_currencies', 'label' => __('New currency'), 'query' => 'settings&action=currencies&type=add', 'aliases' => __('add create money')],
            ['id' => 'new_package', 'entry' => 'billing_packages', 'label' => __('New package'), 'query' => 'billing&action=package', 'aliases' => __('add create credits')],
            ['id' => 'upload_plugin', 'entry' => 'plugins_manage', 'label' => __('Upload a plugin'), 'query' => 'plugins&action=add', 'aliases' => __('install add zip')],
            ['id' => 'upload_theme', 'entry' => 'appearance_manage', 'label' => __('Upload a theme'), 'query' => 'appearance&action=add', 'aliases' => __('install add zip')],
            ['id' => 'add_language', 'entry' => 'settings_language', 'label' => __('Add a language'), 'query' => 'languages&action=add', 'aliases' => __('install upload translation zip')],
            ['id' => 'add_blocked_words', 'entry' => 'settings_keyword_block', 'label' => __('Add blocked words'), 'query' => 'settings&action=keyword_block_add', 'aliases' => __('spam keyword filter')],
            ['id' => 'make_backup', 'entry' => 'tools_backup', 'label' => __('Make a backup'), 'query' => 'tools&action=backup', 'aliases' => __('export database files')],
            ['id' => 'maintenance_mode', 'entry' => 'tools_maintenance', 'label' => __('Maintenance mode'), 'query' => 'tools&action=maintenance', 'aliases' => __('offline closed banner')],
        ];
    }

    /**
     * Docs topics for the current site mode. The URL is absolute and may end in #anchor.
     *
     * @return list<array{id: string, label: string, url: string, aliases: string, section: string}>
     */
    public static function help(): array
    {
        $shop = osc_is_shop_mode();
        $out  = [];
        foreach (self::topics() as [$id, $label, $path, $aliases, $mode, $section]) {
            if (($mode === 'shop' && !$shop) || ($mode === 'classifieds' && $shop)) {
                continue;
            }
            $out[] = [
                'id'      => $id,
                'label'   => $label,
                'url'     => ProjectLinks::DOCS . $path,
                'aliases' => $aliases,
                'section' => $section,
            ];
        }

        return $out;
    }

    /**
     * The topic list: id, label, docs path, aliases, site mode (all, classifieds, shop), section.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    public static function topics(): array
    {
        $use    = __('Using ShopClass');
        $config = __('Configure');
        $deploy = __('Deploy');
        $setup  = __('Install and update');

        return [
            ['getting-started', __('Getting started'), 'use/first-steps/', __('setup first steps begin'), 'all', $use],
            ['listings', __('Listings and moderation'), 'use/listings-and-moderation/', __('approve reports comments users ban'), 'classifieds', $use],
            ['shop', __('Selling products'), 'use/shop/', __('orders checkout cart store'), 'shop', $use],
            ['categories', __('Categories'), 'use/categories/', '', 'all', $use],
            ['pages', __('Pages'), 'use/pages/', __('static about terms'), 'all', $use],
            ['forms', __('Forms and custom fields'), 'use/forms-and-custom-fields/', '', 'all', $use],
            ['plugins', __('Plugins'), 'use/plugins/', '', 'all', $use],
            ['themes', __('Themes and widgets'), 'use/themes-and-widgets/', __('appearance customise'), 'all', $use],
            ['languages', __('Languages'), 'use/languages/', __('translation locale'), 'all', $use],
            ['permalinks', __('Permalinks and SEO'), 'use/permalinks-and-seo/', __('friendly urls sitemap'), 'all', $use],
            ['media', __('Media and storage'), 'use/media-and-storage/', __('images photos s3 bucket'), 'all', $use],
            ['emails', __('Emails and alerts'), 'use/emails-and-alerts/', __('templates notifications'), 'all', $use],
            ['spam', __('Spam and abuse'), 'use/spam-and-abuse/', __('captcha block bots'), 'all', $use],
            ['privacy', __('Privacy and data'), 'use/privacy-and-data/', __('gdpr export delete'), 'all', $use],
            ['currencies', __('Currencies and paid listings'), 'use/currencies-and-paid-listings/', __('money payment'), 'all', $use],
            ['backups', __('Backups and maintenance'), 'use/backups-and-maintenance/', __('restore offline'), 'all', $use],
            ['notices', __('Admin notices'), 'use/notices/', __('alerts bell'), 'all', $use],
            ['cron', __('Cron'), 'configure/cron/', __('scheduled jobs'), 'all', $config],
            ['mail-server', __('Mail server'), 'configure/mail-server/', __('smtp email'), 'all', $config],
            ['cache', __('Cache'), 'configure/cache/', __('redis valkey speed'), 'all', $config],
            ['api', __('API'), 'configure/api/', __('rest keys'), 'all', $config],
            ['security', __('Security'), 'deploy/security/', __('hardening https'), 'all', $deploy],
            ['security-proxy', __('Behind a proxy or Cloudflare'), 'deploy/security/#behind-a-proxy-or-cloudflare', __('client ip'), 'all', $deploy],
            ['security-backups', __('The backups folder'), 'deploy/security/#the-backups-folder', '', 'all', $deploy],
            ['install', __('Installing'), 'install/', __('requirements setup'), 'all', $setup],
            ['updating', __('Updating ShopClass'), 'updating/', __('upgrade version'), 'all', $setup],
        ];
    }

    /**
     * Default empty-query order for a group: ids, first suggested first. Settings ids are
     * field names. The finder keeps only the ones that exist for this admin.
     *
     * @return list<string>
     */
    public static function order(string $group): array
    {
        return match ($group) {
            self::GROUP_PAGES    => array_merge(
                osc_is_shop_mode() ? ['billing_orders'] : [],
                ['items_manage', 'items_reported', 'users_manage']
            ),
            self::GROUP_SETTINGS => ['pageTitle', 'dimThumbnail', 'mailserver_host'],
            self::GROUP_ACTIONS  => ['new_item', 'new_page', 'new_user'],
            self::GROUP_HELP     => ['getting-started', osc_is_shop_mode() ? 'shop' : 'listings', 'updating'],
            default              => [],
        };
    }
}
