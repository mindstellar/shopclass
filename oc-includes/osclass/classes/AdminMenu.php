<?php

/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\admin\event\MenuItemsResolving;
use mindstellar\boot\CoreServices;
use mindstellar\event\Dispatcher;

/**
 * AdminMenu class
 *
 * @since      3.0
 * @package    Shopclass
 * @subpackage classes
 * @author     Shopclass
 */
class AdminMenu
{
    use \mindstellar\base\SharedInstance;

    /**
     * Menu ids that open a new band in the sidebar, drawn with a hairline above.
     *
     * The rail is read top to bottom as four groups: where am I (Dashboard), the work
     * (listings through statistics), how the site is built (appearance, plugins), and how
     * it is kept running (settings, tools). Sections added later — by plugins — append to
     * the last band, which is where a plugin's own screens belong anyway.
     */
    /** The entry that closes each section that has settings of its own. */
    private const SETTINGS_ENTRY = array(
        'items'   => 'items_settings',
        'users'   => 'users_settings',
        'media'   => 'media_settings',
        'billing' => 'billing_settings',
    );

    private const BAND_STARTS = array('items', 'appearance', 'settings');

    /** Query keys a menu link carries only while something waits, such as the Orders "to ship" filter. */
    private const VOLATILE_QUERY = array('toShip');

    /** The Settings › Security tab each of its saves belongs to, for a refused save drawn from a POST. */
    private const SECURITY_POSTS = array(
        'login_throttle_post'      => '&action=spamNbots&tab=signin',
        'recaptcha_post'           => '&action=spamNbots&tab=captcha',
        'akismet_post'             => '&action=keyword_block',
        'limits_post'              => '&action=spamNbots&tab=limits',
        'alerts_post'              => '&action=spamNbots&tab=limits',
    );

    private $aMenu;

    /** Submenu keys per section as core left them, before anyone else registered. */
    private $aCoreSubmenus = array();

    /** Core labels still in use. Replacing an entry keeps its position but gives it a new owner. */
    private array $coreItems = [];

    /** @var array<string,array<string,int>> weight a plugin gave each entry it added, per section */
    private $aWeight = array();

    /** Submenu keys a plugin placed inside a group heading, per section. */
    private $aPlaced = array();

    /** @var array<string,array<string,string>> plugin folder that added each entry, per section */
    private $aOwner = array();

    /** @var array<string,string>|null active plugin folder => name, for entries that move into Plugins */
    private $activeNames = null;

    /** @var array<string,\mindstellar\admin\review\ReviewKind> the review kinds this admin may open, by id */
    private array $reviewKinds = array();

    /** @var array<string,array<string,int>> Visible counts by parent and queue. */
    private array $reviewBadges = [];

    /**
     * Start with an empty menu tree.
     */
    public function __construct()
    {
        $this->aMenu = array();
    }

    /**
     *  Initialize menu representation.
     *
     * @return void
     */
    public function init()
    {
        $this->add_menu(__('Dashboard'), osc_admin_base_url(), 'dash', 'moderator', 'bi bi-speedometer');

        $this->add_menu(osc_mode_text(__('Listings'), __('Products')), osc_admin_base_url(true) . '?page=items', 'items', 'moderator', 'bi bi-list-ul');
        $this->add_submenu(
            'items',
            osc_mode_text(__('Manage listings'), __('Manage products')),
            osc_admin_base_url(true) . '?page=items',
            'items_manage',
            'moderator'
        );
        $this->add_submenu(
            'items',
            osc_mode_text(__('Reported listings'), __('Reported products')),
            osc_admin_base_url(true) . '?page=items&action=items_reported',
            'items_reported',
            'moderator'
        );
        $this->add_submenu(
            'items',
            __('Comments'),
            osc_admin_base_url(true) . '?page=comments',
            'items_comments',
            'moderator'
        );
        $this->add_submenu(
            'items',
            __('Messages'),
            osc_admin_base_url(true) . '?page=messages',
            'items_messages',
            'moderator'
        );
        $this->add_submenu(
            'items',
            __('Categories'),
            osc_admin_base_url(true) . '?page=categories',
            'settings_categories',
            'administrator'
        );
        $this->add_submenu(
            'items',
            __('Locations'),
            osc_admin_base_url(true) . '?page=settings&action=locations',
            'settings_locations',
            'administrator'
        );
        $this->add_submenu(
            'items',
            __('Currencies'),
            osc_admin_base_url(true) . '?page=settings&action=currencies',
            'settings_currencies',
            'administrator'
        );
        $this->add_submenu(
            'items',
            __('Settings'),
            osc_admin_base_url(true) . '?page=items&action=settings',
            'items_settings',
            'administrator'
        );

        // Administrator-only, unlike the sections above it: every screen in here is user
        // administration and a moderator is refused all of them, so showing the section
        // to one only offered a row that bounced them back to the dashboard. Their own
        // profile is not user administration either — it lives in the account menu.
        $this->add_menu(__('Users'), osc_admin_base_url(true) . '?page=users', 'users', 'administrator', 'bi bi-people');
        $this->add_submenu(
            'users',
            __('Manage users'),
            osc_admin_base_url(true) . '?page=users',
            'users_manage',
            'administrator'
        );
        $this->add_submenu(
            'users',
            __('Alerts'),
            osc_admin_base_url(true) . '?page=users&action=alerts',
            'users_alerts',
            'administrator'
        );
        $this->add_submenu(
            'users',
            __('Administrators'),
            osc_admin_base_url(true) . '?page=admins',
            'users_administrators_manage',
            'administrator'
        );
        $this->add_submenu(
            'users',
            __('Ban rules'),
            osc_admin_base_url(true) . '?page=users&action=ban',
            'users_ban',
            'administrator',
            null,
            null,
            array(
                osc_admin_base_url(true) . '?page=users&action=create_ban_rule',
                osc_admin_base_url(true) . '?page=users&action=edit_ban_rule',
            )
        );
        $this->add_submenu(
            'users',
            __('Settings'),
            osc_admin_base_url(true) . '?page=users&action=settings',
            'users_settings',
            'administrator'
        );

        $this->add_menu(__('Media'), osc_admin_base_url(true) . '?page=media', 'media', 'moderator', 'bi bi-images');
        $this->add_submenu(
            'media',
            __('Library'),
            osc_admin_base_url(true) . '?page=media',
            'media_library',
            'moderator'
        );
        $this->add_submenu(
            'media',
            __('Settings'),
            osc_admin_base_url(true) . '?page=settings&action=media',
            'media_settings',
            'administrator'
        );

        $this->add_menu(
            __('Pages'),
            osc_admin_base_url(true) . '?page=pages',
            'pages',
            'administrator',
            'bi bi-file-earmark-text'
        );

        // Forms: the field/form builder and the entries its placeable forms collect.
        // Its own section rather than a listings sub-item — a form is no longer only a
        // listing's custom-field section, it can also be a standalone placeable form.
        $this->add_menu(__('Forms'), osc_admin_base_url(true) . '?page=cfields', 'forms', 'administrator', 'bi bi-ui-checks-grid');
        $this->add_submenu(
            'forms',
            __('Manage forms'),
            osc_admin_base_url(true) . '?page=cfields',
            'items_cfields',
            'administrator'
        );
        // Hidden until a form is a Page builder block or a submission exists; the page
        // itself stays reachable by its URL.
        if (\mindstellar\model\FormSubmission::menuVisible()) {
            $this->add_submenu(
                'forms',
                __('Submissions'),
                osc_admin_base_url(true) . '?page=cfields&action=submissions',
                'items_form_submissions',
                'administrator'
            );
        }

        // Billing appears only once an admin has switched it on. Most sites never sell
        // anything, and a permanent menu entry for a feature they will not use is the
        // clutter that makes an admin panel feel like someone else's product. While it is
        // off the switch lives under Settings instead (see below), so this is reversible.
        if (osc_billing_enabled()) {
            // Orders waiting to ship show as a badge; Orders then opens on the To ship list.
            $toShip = $this->reviewCounts()['order.to_ship'] ?? 0;
            $this->add_menu(
                __('Billing'),
                osc_admin_base_url(true) . '?page=billing',
                'billing',
                'administrator',
                'bi bi-receipt'
            );
            $this->add_submenu(
                'billing',
                __('Orders'),
                osc_admin_base_url(true) . '?page=billing' . ($toShip > 0 ? '&toShip=1' : ''),
                'billing_orders',
                'administrator',
                null,
                null,
                array(osc_admin_base_url(true) . '?page=billing')
            );
            if (osc_billing_credits_enabled()) {
                $this->add_submenu(
                    'billing',
                    __('Packages'),
                    osc_admin_base_url(true) . '?page=billing&action=packages',
                    'billing_packages',
                    'administrator'
                );
                $this->add_submenu(
                    'billing',
                    __('Credits'),
                    osc_admin_base_url(true) . '?page=billing&action=credits',
                    'billing_credits',
                    'administrator'
                );
            }
            // Plugin pages that belong to selling (Shipping, Tax, ...) land before this entry.
            $this->add_submenu(
                'billing',
                __('Settings'),
                osc_admin_base_url(true) . '?page=settings&action=billing',
                'billing_settings',
                'administrator'
            );
        }

        $this->add_menu(
            __('Statistics'),
            osc_admin_base_url(true) . '?page=stats&action=items',
            'stats',
            'moderator',
            'bi bi-bar-chart'
        );
        $this->add_submenu(
            'stats',
            osc_mode_text(__('Listings'), __('Products')),
            osc_admin_base_url(true) . '?page=stats&action=items',
            'stats_items',
            'moderator'
        );
        $this->add_submenu(
            'stats',
            __('Reports'),
            osc_admin_base_url(true) . '?page=stats&action=reports',
            'stats_reports',
            'moderator'
        );
        $this->add_submenu(
            'stats',
            __('Users'),
            osc_admin_base_url(true) . '?page=stats&action=users',
            'stats_users',
            'moderator'
        );
        $this->add_submenu(
            'stats',
            __('Comments'),
            osc_admin_base_url(true) . '?page=stats&action=comments',
            'stats_comments',
            'moderator'
        );

        $this->add_menu(
            __('Appearance'),
            osc_admin_base_url(true) . '?page=appearance',
            'appearance',
            'administrator',
            'bi bi-palette'
        );
        $this->add_submenu(
            'appearance',
            __('Manage themes'),
            osc_admin_base_url(true) . '?page=appearance',
            'appearance_manage',
            'administrator'
        );
        $this->add_submenu(
            'appearance',
            __('Manage widgets'),
            osc_admin_base_url(true) . '?page=appearance&action=widgets',
            'appearance_widgets',
            'administrator'
        );
        $this->add_submenu(
            'appearance',
            __('Menus'),
            osc_admin_base_url(true) . '?page=appearance&action=menus',
            'appearance_menus',
            'administrator'
        );
        // Shown only for a theme that declares a customiser, which it does on init.
        osc_add_hook('init_admin', function (): void {
            $spec = osc_customiser_spec();
            if ($spec !== null) {
                $this->addCustomise($spec);
            }
        });

        // "Manage plugins" points at the same page as the section row, which looks like
        // duplication until a plugin registers a screen of its own here — then it is the
        // way back to the list, and it has to stay first: the current-item fallback marks
        // the first child when a section matches by page alone, so without it the plugin
        // list highlights whichever plugin happens to be registered first.
        $this->add_menu(__('Plugins'), osc_admin_base_url(true) . '?page=plugins', 'plugins', 'administrator', 'bi bi-plugin');
        $this->add_submenu(
            'plugins',
            __('Manage plugins'),
            osc_admin_base_url(true) . '?page=plugins',
            'plugins_manage',
            'administrator'
        );

        // Settings holds what no section owns, under one heading per area. A section's own
        // settings (Listings, Users, Media, Billing) stay in that section. The headings are
        // plain subheads; the sidebar lists them and each screen draws its group's tabs.
        $b = osc_admin_base_url(true);
        $this->add_menu(__('Settings'), $b . '?page=settings', 'settings', 'administrator', 'bi bi-gear');
        $rows = array(
            'general'  => array(__('General'), array(
                array(__('General'), '?page=settings', 'settings_general'),
                array(__('Permalinks'), '?page=settings&action=permalinks', 'settings_permalinks'),
                array(__('Languages'), '?page=languages', 'settings_language'),
                array(__('Sitemap'), '?page=settings&action=sitemap', 'settings_sitemap'),
            )),
            'content'  => array(__('Content'), array(
                array(__('Comments'), '?page=settings&action=comments', 'settings_comments'),
                array(__('Latest searches'), '?page=settings&action=latestsearches', 'settings_searches'),
            )),
            'email'    => array(__('Email'), array(
                array(__('Email templates'), '?page=emails', 'settings_emails_manage'),
                array(__('Mail server'), '?page=settings&action=mailserver', 'settings_mailserver'),
            )),
            'security' => array(__('Security'), array(
                array(__('Sign-in'), '?page=settings&action=spamNbots', 'settings_spambots'),
                array(__('Captcha'), '?page=settings&action=spamNbots&tab=captcha', 'settings_captcha'),
                array(__('Spam filter'), '?page=settings&action=keyword_block', 'settings_keyword_block'),
                array(__('Limits'), '?page=settings&action=spamNbots&tab=limits', 'settings_limits'),
            )),
            'system'   => array(__('System'), array(
                array(__('Storage'), '?page=settings&action=storage', 'settings_storage'),
                // Only while billing is off: it is the switch that turns it on. Once on, the
                // Billing section carries its own Settings entry.
                array(__('Billing'), '?page=settings&action=billing', 'settings_billing'),
                array(__('API'), '?page=settings&action=api', 'settings_api'),
                array(__('Advanced'), '?page=settings&action=advanced', 'settings_advanced'),
            )),
        );
        foreach ($rows as $group => list($title, $entries)) {
            $this->add_submenu_divider('settings', $title, 'settings_group_' . $group, 'administrator');
            foreach ($entries as list($label, $path, $id)) {
                if ($id === 'settings_billing' && osc_billing_enabled()) {
                    continue;
                }
                $this->add_submenu('settings', $label, $b . $path, $id, 'administrator');
            }
        }
        // While billing is off, pages placed in Billing land under this heading in Settings.
        if (!osc_billing_enabled()) {
            $this->add_submenu_divider('settings', __('Billing'), 'settings_group_billing', 'administrator');
        }

        $this->add_menu(__('Tools'), osc_admin_base_url(true) . '?page=tools&action=system-info', 'tools', 'administrator', 'bi bi-tools');
        $this->add_submenu(
            'tools',
            __('System info'),
            osc_admin_base_url(true) . '?page=tools&action=system-info',
            'tools_system_info',
            'administrator'
        );
        $this->add_submenu(
            'tools',
            __('Backup and restore'),
            osc_admin_base_url(true) . '?page=tools&action=backup',
            'tools_backup',
            'administrator'
        );
        $this->add_submenu(
            'tools',
            __('Upgrade ShopClass'),
            osc_admin_base_url(true) . '?page=tools&action=upgrade',
            'tools_upgrade',
            'administrator'
        );
        $this->add_submenu(
            'tools',
            __('Cleanup'),
            osc_admin_base_url(true) . '?page=tools&action=cleanup',
            'tools_cleanup',
            'administrator'
        );
        $this->add_submenu(
            'tools',
            __('Maintenance mode'),
            osc_admin_base_url(true) . '?page=tools&action=maintenance',
            'tools_maintenance',
            'administrator'
        );
        $this->add_submenu(
            'tools',
            __('Activity log'),
            osc_admin_base_url(true) . '?page=tools&action=logs',
            'tools_logs',
            'administrator'
        );
        // Snapshot what core registered, so the renderer can tell a plugin's or a theme's
        // entries from ours. Both arrive after this line — plugins on the hook below, the
        // admin theme's functions.php once oc-load has finished here.
        foreach ($this->aMenu as $menuId => $value) {
            $this->aCoreSubmenus[$menuId] = array_keys($value['sub'] ?? []);
            $this->coreItems[$menuId] = array_fill_keys($this->aCoreSubmenus[$menuId], true);
        }

        osc_run_hook('admin_menu_init');
        // After the hook, so entries plugins add there get their counts too.
        $this->addReviewBadges();
    }

    /**
     * Put Customise right after Manage themes, with the active theme's name as its hint. The
     * settings page keeps its entry if it has fields outside the customiser.
     *
     * @param array{settings:array{page:string,fields:string[]}} $spec
     */
    private function addCustomise(array $spec): void
    {
        $this->add_submenu(
            'appearance',
            __('Customise'),
            osc_admin_base_url(true) . '?page=appearance&action=customise',
            'appearance_customise',
            'administrator'
        );
        $sub   = $this->aMenu['appearance']['sub'];
        $entry = $sub['appearance_customise'];
        unset($sub['appearance_customise']);
        $info          = WebThemes::getInstance()->loadThemeInfo(osc_theme());
        $entry['hint'] = is_array($info) && ($info['name'] ?? '') !== '' ? (string) $info['name'] : (string) osc_theme();
        $at            = array_search('appearance_manage', array_keys($sub), true);
        $at            = $at === false ? 0 : $at + 1;
        $this->aMenu['appearance']['sub'] = array_slice($sub, 0, $at, true) + array('appearance_customise' => $entry)
            + array_slice($sub, $at, null, true);
        $this->aCoreSubmenus['appearance'][] = 'appearance_customise';
        if (isset($this->coreItems['appearance'])) {
            $this->coreItems['appearance']['appearance_customise'] = true;
        }

        $page = $spec['settings']['page'];
        $menu = $page === '' ? '' : (string) (osc_settings_page($page)['menu'] ?? '');
        if ($menu !== '') {
            $fields = \mindstellar\settings\SettingsPageRegistry::getInstance()->fields($page);
            if (array_diff(array_keys($fields), $spec['settings']['fields']) === []) {
                $this->remove_submenu($menu, 'settings-page-' . $page);
            }
        }
    }

    /**
     * The count badge beside a menu title: nothing at zero. The admin theme's own
     * osc_admin_count() is used when it is loaded, else the core one.
     */
    private static function countBadge(int $count, string $title = ''): string
    {
        if ($count <= 0) {
            return '';
        }
        if (!function_exists('osc_admin_count')) {
            require_once ABS_PATH . 'oc-includes/osclass/helpers/hAdminUi.php';
        }

        return osc_admin_count($count, '', $title);
    }

    private function queueDescription(string $menu, ?string $submenu = null): string
    {
        $labels = [];
        foreach ($this->reviewBadges[$menu] ?? [] as $id => $count) {
            $kind = $this->reviewKinds[$id];
            if ($submenu === null || $kind->submenu === $submenu) {
                $labels[] = $kind->text($count);
            }
        }

        return implode(' ', $labels);
    }

    /**
     * Counts of what waits for review, on each menu and the sub-item that opens each kind.
     */
    private function addReviewBadges(): void
    {
        foreach ($this->reviewCounts() as $id => $n) {
            $kind = $this->reviewKinds[$id];
            if ($n <= 0 || !isset($this->aMenu[$kind->menu])) {
                continue;
            }
            $this->reviewBadges[$kind->menu][$id] = $n;
            $this->aMenu[$kind->menu]['count'] = ($this->aMenu[$kind->menu]['count'] ?? 0) + $n;
            if (isset($this->aMenu[$kind->menu]['sub'][$kind->submenu])) {
                $this->aMenu[$kind->menu]['sub'][$kind->submenu]['count'] = ($this->aMenu[$kind->menu]['sub'][$kind->submenu]['count'] ?? 0) + $n;
            }
        }
    }

    /**
     * The review counts of the kinds this admin may open; a moderator gets only those whose page
     * they can open. Empty outside the admin panel.
     *
     * @return array<string,int>
     */
    private function reviewCounts(): array
    {
        if (!defined('OC_ADMIN') || !OC_ADMIN) {
            return array();
        }
        $queue  = \mindstellar\admin\review\ReviewQueue::getInstance();
        $counts = $queue->counts();
        $out    = array();
        foreach ($queue->visible((bool) osc_is_moderator()) as $kind) {
            $this->reviewKinds[$kind->id] = $kind;
            $out[$kind->id]               = $counts[$kind->id] ?? 0;
        }

        return $out;
    }

    /**
     * Add menu entry
     *
     * @param string      $menu_title
     * @param string      $url
     * @param string      $menu_id
     * @param string|null $capability 'moderator' to keep the section visible to moderators
     * @param string|null $icon_url   Bootstrap icon class, or an http(s) url
     * @param int|null    $position   (unused)
     *
     * @return void
     */
    public function add_menu($menu_title, $url, $menu_id, $capability = null, $icon_url = null, $position = null)
    {
        $array                 = array(
            $menu_title,
            $url,
            $menu_id,
            $capability,
            $icon_url,
            $position
        );
        unset($this->coreItems[$menu_id]);
        $this->aMenu[$menu_id] = $array;
    }

    /**
     * Add submenu under menu id $menu_id
     *
     * @param string      $menu_id
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     * @param string|null $group     a group heading in this section: its short name such as
     *                               'content', or its full id 'settings_group_content'. The entry goes at the end of that
     *                               group. Unknown or null: it is appended to the section.
     * @param string[]    $match     further admin urls that mark this entry as the current one,
     *                               such as the other tabs of a screen
     * @param int         $weight    in Listings, Users, Media and Billing: where a plugin's list screen goes
     *                               among the plugin entries, lowest first
     *
     * @return void
     */
    public function add_submenu(
        $menu_id,
        $submenu_title,
        $url,
        $submenu_id,
        $capability = null,
        $icon_url = null,
        $group = null,
        $match = array(),
        $weight = 0
    ) {
        $array = array(
            $submenu_title,
            $url,
            $submenu_id,
            $menu_id,
            $capability,
            $icon_url
        );
        if ($match) {
            $array[6] = array_values((array)$match);
        }

        // Billing is only a menu while billing is on; a page placed there otherwise goes to Settings.
        if ($menu_id === 'billing' && !isset($this->aMenu['billing'])) {
            $menu_id  = 'settings';
            $group    = 'settings_group_billing';
            $array[3] = $menu_id;
        }
        // A public page never draws the admin menu, so it skips the owner bookkeeping and the notice.
        $drawn = (defined('OC_ADMIN') && OC_ADMIN) || !\mindstellar\utility\Utils::isWebRequest();
        // A menu never built (a CLI run, cron) has no sections at all, so a missing parent there is not a fault.
        if ($drawn && array_filter($this->aMenu, static fn ($m) => self::isSection($m)) !== array() && defined('OSC_DEBUG') && OSC_DEBUG && !self::isSection($this->aMenu[$menu_id] ?? null)) {
            error_log(sprintf('Admin menu: entry "%s" was not shown, its parent menu "%s" does not exist.', $submenu_id, $menu_id));
        }

        if ($drawn) {
            $this->setOwner($menu_id, $submenu_id, (string) $url);
        }
        $sub = $this->aMenu[$menu_id]['sub'] ?? array();
        unset($sub[$submenu_id], $this->coreItems[$menu_id][$submenu_id]);
        $at = null;
        if ($group !== null) {
            // The short name ('content') and the full heading id ('settings_group_content') mean the same group.
            $at = self::groupEnd($sub, 'divider_' . $group)
                ?? self::groupEnd($sub, 'divider_' . $menu_id . '_group_' . $group);
        }
        if ($at === null) {
            $sub[$submenu_id] = $array;
        } else {
            $sub = array_slice($sub, 0, $at, true) + array($submenu_id => $array) + array_slice($sub, $at, null, true);
            $this->aPlaced[$menu_id][] = $submenu_id;
        }
        $this->aMenu[$menu_id]['sub'] = $sub;
        $this->aWeight[$menu_id][$submenu_id] = (int)$weight;
        $this->arrange($menu_id);
    }

    /**
     * Order a section that closes with its own Settings entry: what core registered keeps its
     * place, then plugin list screens by weight (lowest first, then the order they were
     * added), then plugin settings pages, then the Settings entry. Load order alone decides
     * nothing a plugin can set.
     */
    private function arrange(string $menuId): void
    {
        $last = self::SETTINGS_ENTRY[$menuId] ?? null;
        $core = $this->aCoreSubmenus[$menuId] ?? null;
        if ($last === null || $core === null) {
            return;
        }
        $sub    = $this->aMenu[$menuId]['sub'];
        $kept   = array();
        $added  = array();
        $seq    = 0;
        foreach ($sub as $key => $entry) {
            if ($key === $last) {
                continue;
            }
            if (in_array($key, $core, true)) {
                $kept[$key] = $entry;
                continue;
            }
            $added[$key] = array(strpos($key, 'settings-page-') === 0 ? 1 : 0, $this->aWeight[$menuId][$key] ?? 0, $seq++);
        }
        uasort($added, static fn ($a, $b) => $a <=> $b);
        $out = $kept;
        foreach (array_keys($added) as $key) {
            $out[$key] = $sub[$key];
        }
        if (isset($sub[$last])) {
            $out[$last] = $sub[$last];
        }
        $this->aMenu[$menuId]['sub'] = $out;
    }

    /**
     * Position just after the last entry of the group headed by $dividerKey, or null when
     * there is no such heading.
     *
     * @param array<string,array<mixed>> $sub
     * @param string                     $dividerKey
     *
     * @return int|null
     */
    private static function groupEnd(array $sub, string $dividerKey): ?int
    {
        $at = null;
        $i  = 0;
        foreach ($sub as $key => $entry) {
            if ($at !== null && strpos($entry[1], 'divider_') === 0) {
                return $at;
            }
            $i++;
            if ($at !== null || $key === $dividerKey) {
                $at = $i;
            }
        }

        return $at;
    }

    /**
     * Render Admin Menu
     *
     * @return void
     */
    public function renderAdminMenu()
    {
        [$current_menu, $current_submenu] = $this->currentIds();
        $view = $this->sidebar();
        $group = '';
        $bands = !array_filter(array_column($view->aMenu, 'group'));

        $sMenu = '<div class="px-1 pt-2">' .
                  PHP_EOL;
        $sMenu .= '<ul id="dashboard-menu" class="oscmenu col-md-12 nav nav-pills flex-column">' .
                  PHP_EOL;

        foreach ($view->aMenu as $key => $value) {
            $row = $view->renderMenu($key, $value, $current_menu, $current_submenu, $bands);
            if ($row === '') {
                continue;
            }
            $heading = $value['group'] ?? '';
            if ($heading !== '' && $heading !== $group) {
                $sMenu .= '<li class="osc-nav-label">' . osc_esc_html($heading) . '</li>';
                $group = $heading;
            }
            $sMenu .= $row;
        }

        $sMenu .= '</ul></div>' . PHP_EOL;
        echo $sMenu;
    }

    /** Settings and Plugins read the whole tree while drawing their groups. Filter a copy only. */
    private function sidebar(): self
    {
        $view = clone $this;
        $view->aMenu = $this->get_array_menu();
        $dispatcher = CoreServices::dispatcher();
        if ($dispatcher instanceof Dispatcher && !$dispatcher->hasListeners(MenuItemsResolving::class)) {
            return $view;
        }

        $items = [];
        foreach ($view->aMenu as $id => $menu) {
            if (!self::isSection($menu)) {
                continue;
            }
            $sub = [];
            foreach ($menu['sub'] ?? [] as $key => $entry) {
                $sub[$key] = ['title' => $entry[0], 'core' => isset($this->coreItems[$id][$key])];
            }
            $items[$id] = [
                'title' => $menu[0], 'icon' => $menu[4] ?? '', 'core' => isset($this->coreItems[$id]),
                'group' => '', 'sub' => $sub,
            ];
        }

        $event = new MenuItemsResolving($items);
        $dispatcher->dispatch($event);
        foreach ($event->items() as $id => $item) {
            if ($item === $items[$id]) {
                continue;
            }
            $menu = $view->aMenu[$id];
            $menu['group'] = $item['group'];
            if ($item['icon'] !== $items[$id]['icon']) {
                $menu['icon'] = osc_esc_html($item['icon']);
            }
            if ($item['title'] !== $menu[0]) {
                $menu[0] = osc_esc_html($item['title']);
            }
            foreach ($item['sub'] as $key => $sub) {
                if ($sub['title'] !== $menu['sub'][$key][0]) {
                    $menu['sub'][$key][0] = osc_esc_html($sub['title']);
                }
            }
            $view->aMenu[$id] = $menu;
        }

        return $view;
    }

    /**
     * The section label above a plugin page's title: the sidebar section that holds the page,
     * else "Plugins". The custom_plugin_title filter has the last word.
     *
     * @return string
     */
    public function pluginSectionLabel(): string
    {
        $section = $this->get_array_menu()[$this->currentIds()[0]] ?? null;

        return osc_apply_filter('custom_plugin_title', self::isSection($section) ? $section[0] : __('Plugins'));
    }

    /**
     * The section and entry ids that the request being served lights up, as [menu, submenu].
     *
     * @return array{0:string,1:string}
     */
    public function currentIds(): array
    {
        $ids  = $this->litIds();
        $slug = $this->movedTo($ids[0], $ids[1]);

        return $slug === null ? $ids : array('plugins', $ids[1]);
    }

    /**
     * The plugin whose screen the request shows, for the breadcrumb: its name, and the title of
     * its lit link ("Settings" for its settings page). Null on a screen that is not a plugin's.
     *
     * @return array{name:string,page:string}|null
     */
    public function pluginCrumb(): ?array
    {
        [$menuId, $key] = $this->litIds();
        $slug           = $menuId === 'plugins' ? ($this->aOwner['plugins'][$key] ?? null) : $this->movedTo($menuId, $key);
        if ($slug === null && $menuId === 'plugins' && Params::getParam('action') === 'renderplugin') {
            $slug = Plugins::currentPluginSlug();
        }
        $this->activeNames ??= self::activePluginNames($this->aOwner);
        $name                = $slug === null ? null : ($this->activeNames[$slug] ?? self::activePluginNames(array('' => array('' => $slug)))[$slug] ?? null);
        if ($name === null) {
            return null;
        }
        $entry = ($this->aOwner[$menuId][$key] ?? null) === $slug ? ($this->aMenu[$menuId]['sub'][$key] ?? null) : null;
        $page  = $entry === null ? '' : (strpos($key, 'settings-page-') === 0 ? __('Settings') : (string) $entry[0]);

        return array('name' => $name, 'page' => $page);
    }

    /**
     * Whether the entry shows in its plugin's group under Plugins instead of in $menuId.
     * Returns the plugin folder, or null when the entry stays where it is.
     */
    private function movedTo(string $menuId, string $key): ?string
    {
        $slug = $menuId === 'plugins' ? null : ($this->aOwner[$menuId][$key] ?? null);
        if ($slug === null) {
            return null;
        }
        $this->activeNames ??= self::activePluginNames($this->aOwner);

        return isset($this->activeNames[$slug]) ? $slug : null;
    }

    /**
     * The section and entry ids the request lights, before an entry is moved into Plugins.
     *
     * @return array{0:string,1:string}
     */
    private function litIds(): array
    {
        $actual_url  = urldecode(Params::getServerParam('QUERY_STRING', false, false));
        $actual_page = Params::getParam('page');
        // A refused save redraws its form from a POST, which has no query string.
        if ($actual_url === '' && is_string($actual_page) && $actual_page !== '') {
            $actual_url = 'page=' . $actual_page;
            // A declared page's refused save is such a POST: light its own entry, not General.
            if ($actual_page === 'settings' && Params::getParam('action') === 'custom_post' && Params::getParamString('id') !== '') {
                $actual_url .= '&action=custom&id=' . Params::getParamString('id');
            }
            // A refused menu save redraws the menu editor: light Menus, not Manage themes.
            if ($actual_page === 'appearance' && Params::getParam('action') === 'menu_save_post') {
                $actual_url .= '&action=menus';
            }
            // A refused Security save redraws its own tab: light that tab, not General.
            if ($actual_page === 'settings') {
                $actual_url .= self::SECURITY_POSTS[(string) Params::getParam('action')] ?? '';
            }
        }

        // A declared page with no menu entry sits in no Settings group; the prefix match would light General.
        if (Params::getParam('page') === 'settings' && in_array(Params::getParam('action'), array('custom', 'custom_post'), true)) {
            $declared = osc_settings_page(Params::getParamString('id'));
            if ($declared !== null && $declared['menu'] === '') {
                // A page reached only through tabs lights the screen its tabs belong to.
                $lit = self::current($this->get_array_menu(), $actual_url, $actual_page, osc_is_moderator(), array(osc_admin_base_url(true) . '?', osc_admin_base_url()));
                if (($lit[0] === 'plugins' && $lit[1] !== '') || $this->movedTo($lit[0], $lit[1]) !== null) {
                    return $lit;
                }
                $tabs = is_callable($declared['tabs']) ? ($declared['tabs'])() : $declared['tabs'];

                return self::forTabs($this->get_array_menu(), is_array($tabs) ? $tabs : array(), osc_is_moderator(), array(osc_admin_base_url(true) . '?', osc_admin_base_url()))
                    ?? array('settings', '');
            }
        }

        return self::current(
            $this->get_array_menu(),
            $actual_url,
            $actual_page,
            osc_is_moderator(),
            array(osc_admin_base_url(true) . '?', osc_admin_base_url())
        );
    }

    /**
     * The entry whose link is exactly the first tab's link that is in the menu, or null when none is.
     *
     * @param array<string,mixed>            $aMenu
     * @param array<int,array<string,mixed>> $tabs  tab links, each with a 'url'
     * @param string[]                       $bases
     *
     * @return array{0:string,1:string}|null
     */
    public static function forTabs(array $aMenu, array $tabs, bool $is_moderator, array $bases): ?array
    {
        foreach ($tabs as $tab) {
            $url = str_replace($bases, '', (string) ($tab['url'] ?? ''));
            if ($url === '') {
                continue;
            }
            foreach ($aMenu as $section) {
                if (!self::isSection($section)) {
                    continue;
                }
                foreach ($section['sub'] ?? array() as $sub) {
                    $credential = $sub[4] ?? $sub[3];
                    if ((!$is_moderator || $credential === 'moderator') && str_replace($bases, '', $sub[1]) === $url) {
                        return array($section[2], $sub[2]);
                    }
                }
            }
        }

        return null;
    }

    /**
     * The Settings entries gathered by the heading they sit under, in menu order. Entries
     * a plugin added with no group of its own are gathered under "Other". A group with
     * nothing visible in it is left out.
     *
     * @param bool $isModerator hide entries a moderator may not see
     *
     * @return array<int,array{id:string,title:string,entries:array<int,array{title:string,url:string,id:string}>}>
     */
    public function settingsGroups(bool $isModerator = false): array
    {
        $core   = array_merge($this->aCoreSubmenus['settings'] ?? array(), $this->aPlaced['settings'] ?? array());
        $groups = array();
        $other  = array();
        $cur    = null;
        $curOwn = false;
        foreach ($this->aMenu['settings']['sub'] ?? array() as $key => $entry) {
            if (strpos($entry[1], 'divider_') === 0) {
                $cur            = substr($entry[1], 8);
                $curOwn         = !in_array($key, $core, true);
                $groups[$cur]   = array('id' => $cur, 'title' => $entry[0], 'entries' => array());
                continue;
            }
            if (($isModerator && ($entry[4] ?? $entry[3]) !== 'moderator') || $this->movedTo('settings', (string) $key) !== null) {
                continue;
            }
            $row = array('title' => $entry[0], 'url' => $entry[1], 'id' => $entry[2]);
            if ($cur !== null && (in_array($key, $core, true) || $curOwn)) {
                $groups[$cur]['entries'][] = $row;
            } else {
                $other[] = $row;
            }
        }
        $groups = array_values(array_filter($groups, static fn ($group) => $group['entries'] !== array()));
        if ($other !== array()) {
            $groups[] = array('id' => 'settings_group_other', 'title' => __('Other'), 'entries' => $other);
        }

        return $groups;
    }

    /**
     * Every screen the settings search can send an admin to, by entry id: the Settings
     * entries with their group, each section's own Settings entry, and the pages plugins add
     * to Billing or to a section as a declared settings page.
     *
     * @return array<string,array{path:string[],url:string}> path is the menu titles to click
     */
    public function settingsLocations(bool $isModerator = false): array
    {
        $out = array();
        foreach ($this->settingsGroups($isModerator) as $group) {
            foreach ($group['entries'] as $entry) {
                $out[$entry['id']] = array('path' => array($this->aMenu['settings'][0] ?? 'Settings', $group['title'], $entry['title']), 'url' => $entry['url']);
            }
        }
        foreach ($this->aMenu['settings']['sub'] ?? array() as $key => $entry) {
            $slug = $this->movedTo('settings', (string) $key);
            if ($slug !== null && strpos($entry[1], 'divider_') !== 0 && (!$isModerator || ($entry[4] ?? $entry[3]) === 'moderator')) {
                $out[$key] = array('path' => array($this->aMenu['plugins'][0] ?? 'Plugins', $this->activeNames[$slug], $entry[0]), 'url' => $entry[1]);
            }
        }
        $own = array('items_settings', 'users_settings', 'media_settings', 'billing_settings');
        foreach ($this->aMenu as $menuId => $menu) {
            if ($menuId === 'settings' || !self::isSection($menu)) {
                continue;
            }
            $core = $this->aCoreSubmenus[$menuId] ?? array();
            foreach ($menu['sub'] ?? array() as $key => $entry) {
                $isOwn   = in_array($key, $own, true);
                $isAdded = $menuId === 'billing' && !in_array($key, $core, true);
                if (!$isOwn && !$isAdded && strpos($key, 'settings-page-') !== 0) {
                    continue;
                }
                if ($isModerator && ($entry[4] ?? $entry[3]) !== 'moderator') {
                    continue;
                }
                $slug      = $this->movedTo($menuId, (string) $key);
                $out[$key] = array('path' => $slug === null ? array($menu[0], $entry[0]) : array($this->aMenu['plugins'][0] ?? 'Plugins', $this->activeNames[$slug], $entry[0]), 'url' => $entry[1]);
            }
        }

        return $out;
    }

    /**
     * Every section and entry the sidebar shows this admin, no dividers, in menu order. A
     * plugin's entry has the path Plugins › plugin name; titles are plain text and links drop
     * what changes with counts, such as the Orders "to ship" filter.
     *
     * @return array<int,array{0:string,1:string,2:string[],3:string,4:string}> [id, title, path, url, capability]
     */
    public function finderEntries(bool $isModerator = false): array
    {
        $this->activeNames ??= self::activePluginNames($this->aOwner);
        $plugins = self::plainTitle($this->aMenu['plugins'][0] ?? __('Plugins'));
        $out     = array();
        foreach ($this->aMenu as $menuId => $section) {
            if (!self::isSection($section)) {
                continue;
            }
            $menuId  = (string) $menuId;
            $title   = self::plainTitle($section[0]);
            $cap     = (string) ($section[3] ?? '');
            $visible = !$isModerator || $cap === 'moderator';
            if ($visible) {
                $out[] = array($menuId, $title, array(), self::stableUrl((string) $section[1]), $cap);
            }
            foreach ($section['sub'] ?? array() as $key => $entry) {
                if (!is_array($entry) || !isset($entry[1]) || strpos((string) $entry[1], 'divider_') === 0) {
                    continue;
                }
                $entryCap = (string) ($entry[4] ?? $entry[3] ?? '');
                if ($isModerator && $entryCap !== 'moderator') {
                    continue;
                }
                $slug = $menuId === 'plugins' ? ($this->aOwner['plugins'][$key] ?? null) : $this->movedTo($menuId, (string) $key);
                if ($slug !== null && !isset($this->activeNames[$slug])) {
                    $slug = null;
                }
                if ($slug === null && !$visible) {
                    continue;
                }
                $label = $slug !== null && strpos((string) $key, 'settings-page-') === 0 ? __('Settings') : self::plainTitle($entry[0]);
                $path  = $slug === null ? array($title) : array($plugins, self::plainTitle($this->activeNames[$slug]));
                $out[] = array((string) ($entry[2] ?? $key), $label, $path, self::stableUrl((string) $entry[1]), $entryCap);
            }
        }

        return $out;
    }

    /** A menu title as plain text. Tags are stripped again after decoding, so an encoded tag cannot become markup. */
    private static function plainTitle($title): string
    {
        $text = html_entity_decode(\mindstellar\utility\Sanitize::stripTags((string) $title), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(\mindstellar\utility\Sanitize::stripTags($text));
    }

    /** A menu link without its VOLATILE_QUERY keys, so it stays the same between visits. */
    private static function stableUrl(string $url): string
    {
        $hash = '';
        $at   = strpos($url, '#');
        if ($at !== false) {
            $hash = substr($url, $at);
            $url  = substr($url, 0, $at);
        }
        $parts = explode('?', $url, 2);
        if (!isset($parts[1])) {
            return $url . $hash;
        }
        $keep = array_filter(
            explode('&', $parts[1]),
            static fn (string $pair): bool => !in_array(explode('=', $pair, 2)[0], self::VOLATILE_QUERY, true)
        );

        return $parts[0] . ($keep === array() ? '' : '?' . implode('&', $keep)) . $hash;
    }

    /**
     * The tab links for the Settings group that holds the entry $currentId: label, url,
     * active. Empty when the entry is in no group, or its group has one screen only.
     *
     * @return array<int,array{label:string,url:string,active:bool}>
     */
    public function settingsGroupTabs(string $currentId, bool $isModerator = false): array
    {
        foreach ($this->settingsGroups($isModerator) as $group) {
            foreach ($group['entries'] as $entry) {
                if ($entry['id'] !== $currentId) {
                    continue;
                }
                if (count($group['entries']) < 2) {
                    return array();
                }

                return array_map(static fn ($e) => array(
                    'label'  => $e['title'],
                    'url'    => $e['url'],
                    'active' => $e['id'] === $currentId,
                ), $group['entries']);
            }
        }

        return array();
    }

    /**
     * The sidebar list for Settings: one entry per group, linking to the group's first screen.
     *
     * @return string
     */
    private function renderGroupList($parentMenuId, $activeMenu, $activeSubmenu)
    {
        $str = '<ul class="sidebar-submenu collapse list-unstyled ' . ($activeMenu === $parentMenuId ? 'show' : '') . '" id="' . $parentMenuId
               . '-submenu">';
        foreach ($this->settingsGroups(osc_is_moderator()) as $group) {
            $isCurrent = in_array($activeSubmenu, array_column($group['entries'], 'id'), true);
            $str       .= '<li><a class="nav-link py-1 ' . ($isCurrent ? 'sub-active' : '')
                          . '" id="' . $group['id'] . '" href="' . $group['entries'][0]['url'] . '"'
                          . ($isCurrent ? ' aria-current="page"' : '') . '>'
                          . $group['title']
                          . '</a></li>' . PHP_EOL;
        }

        return $str . '</ul>';
    }

    /**
     * Record the plugin that adds an entry: the plugin whose code is running, else the
     * plugin a renderplugin link points into.
     */
    private function setOwner(string $menuId, string $submenuId, string $url): void
    {
        $slug = Plugins::currentPluginSlug() ?? self::pluginInUrl($url);
        $this->activeNames = null;
        if ($slug === null || $slug === '') {
            unset($this->aOwner[$menuId][$submenuId]);

            return;
        }
        $this->aOwner[$menuId][$submenuId] = $slug;
    }

    /**
     * The plugin folder a renderplugin link names through its file, or its route's file.
     */
    private static function pluginInUrl(string $url): ?string
    {
        if (strpos($url, 'action=renderplugin') === false) {
            return null;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $file = $query['file'] ?? null;
        if (!is_string($file) && is_string($query['route'] ?? null) && class_exists('Rewrite', false)) {
            $file = Rewrite::getInstance()->getRoutes()[$query['route']]['file'] ?? null;
        }

        return is_string($file) && $file !== '' ? Plugins::slug($file) : null;
    }

    /**
     * One group per plugin with admin screens, sorted by name: every link the plugin added,
     * whichever section it registered it in.
     *
     * @param array<string,string> $names active plugin folder => plugin name
     *
     * @return array<int,array{plugin:string,title:string,entries:array<int,array{title:string,url:string,id:string,capability:string,count:int}>}>
     */
    public function pluginGroups(array $names, bool $isModerator = false): array
    {
        $groups = array();
        foreach ($this->aMenu as $menuId => $section) {
            foreach ($section['sub'] ?? array() as $key => $entry) {
                $slug = $this->aOwner[$menuId][$key] ?? null;
                if ($slug === null || !isset($names[$slug]) || strpos($entry[1], 'divider_') === 0) {
                    continue;
                }
                if ($isModerator && ($entry[4] ?? $entry[3]) !== 'moderator') {
                    continue;
                }
                $title = strpos((string) $key, 'settings-page-') === 0 ? __('Settings') : $entry[0];

                $groups[$slug]['entries'][] = array('title' => $title, 'url' => $entry[1], 'id' => $entry[2], 'capability' => (string) ($entry[4] ?? $entry[3]), 'count' => (int) ($entry['count'] ?? 0));
            }
        }
        $out = array();
        foreach ($groups as $slug => $group) {
            $out[] = array('plugin' => (string) $slug, 'title' => $names[$slug], 'entries' => $group['entries']);
        }
        usort($out, static fn ($a, $b) => strnatcasecmp($a['title'], $b['title']));

        return $out;
    }

    /**
     * The sidebar list for Plugins: the links no plugin owns, then each plugin's group
     * under a heading with its name. A plugin's own headings give way to that one.
     *
     * @param array<string,string> $names
     */
    private function renderPluginList(array $names, $activeMenu, $activeSubmenu): string
    {
        $isModerator = osc_is_moderator();
        $sub         = array();
        foreach ($this->aMenu['plugins']['sub'] ?? array() as $key => $entry) {
            if (!isset($names[$this->aOwner['plugins'][$key] ?? ''])) {
                $sub[$key] = $entry;
            }
        }
        foreach ($this->pluginGroups($names, $isModerator) as $group) {
            $sub['divider_plugin_' . $group['plugin']] = array(osc_esc_html($group['title']), 'divider_plugin_' . $group['plugin'], 'plugins');
            foreach ($group['entries'] as $entry) {
                $sub['plugin_entry_' . $entry['id']] = array($entry['title'], $entry['url'], $entry['id'], 'plugins', $entry['capability'], 'count' => $entry['count']);
            }
        }

        return $this->renderSubMenu('plugins', $sub, $isModerator, $activeMenu, $activeSubmenu, true);
    }

    /**
     * Names of the active plugins that added a menu entry, by folder.
     *
     * @param array<string,array<string,string>> $owners
     *
     * @return array<string,string>
     */
    private static function activePluginNames(array $owners): array
    {
        $owning = array();
        foreach ($owners as $entries) {
            $owning += array_flip($entries);
        }
        if ($owning === array()) {
            return array();
        }
        $names = array();
        foreach (Plugins::listEnabled() as $path) {
            $slug = Plugins::slug($path);
            if (isset($owning[$slug]) && is_file(osc_plugins_path() . $path)) {
                $names[$slug] = Plugins::getInfo($path)['plugin_name'] ?? $slug;
            }
        }

        return $names;
    }

    /**
     * The section and entry ids to highlight for a query string, as [menu, submenu].
     * The longest matching link wins; on a tie, the entry in the page's own section.
     *
     * @param array<string,mixed> $aMenu
     * @param string[]            $bases admin URL prefixes stripped from each link
     *
     * @return array{0:string,1:string}
     */
    public static function current(array $aMenu, string $actual_url, $actual_page, bool $is_moderator, array $bases): array
    {
        // find current menu section
        $current_menu    = '';
        $current_submenu = '';
        $priority        = 0;
        $urlLength       = 0;
        foreach ($aMenu as $key => $value) {
            if (!self::isSection($value)) {
                continue;
            }

            // --- submenu section
            if (array_key_exists('sub', $value)) {
                $aSubmenu = $value['sub'];
                foreach ($aSubmenu as $aSub) {
                    $credential_sub = $aSub[4] ?? $aSub[3];

                    if (!$is_moderator || ($credential_sub === 'moderator')) { // show
                        $url_submenu = str_replace($bases, '', $aSub[1]);
                        // A screen with tabs claims the urls of its other tabs; the longest one that matches counts.
                        if (strpos($actual_url, $url_submenu) !== 0) {
                            foreach ($aSub[6] ?? array() as $extra) {
                                $extra = str_replace($bases, '', $extra);
                                if ($extra !== '' && strpos($actual_url, $extra) === 0) {
                                    $url_submenu = $extra;
                                    break;
                                }
                            }
                        }

                        if ($url_submenu && strpos($actual_url, $url_submenu) === 0) {
                            // Two entries can share a link, such as a plugin's shortcut to a core screen; the one in the page's own section wins.
                            if ($urlLength < strlen($url_submenu)
                                || ($urlLength === strlen($url_submenu) && $value[2] === $actual_page && $current_menu !== $actual_page)
                            ) {
                                $urlLength       = strlen($url_submenu);
                                $current_submenu = $aSub['2'];
                                $current_menu    = $value[2];
                                $priority        = 2;
                            }
                        } elseif ($actual_page === $value[2] && $priority < 1) {
                            $current_menu    = $value[2];
                            $current_submenu = $aSub['2'];
                            $priority        = 1;
                        }
                    }
                }
            }

            // --- menu section
            $url_menu = $value[1];
            $url_menu = str_replace($bases, '', $url_menu);

            if ($url_menu && @strpos($actual_url, $url_menu) === 0) {
                if ($urlLength < strlen($url_menu)) {
                    $urlLength    = strlen($url_menu);
                    $current_menu = $value[2];
                    $priority     = 2;
                }
            } elseif ($actual_page === $value[2] && $priority < 1) {
                $current_menu = $value[2];
                $priority     = 1;
            } elseif ($url_menu === $actual_page) {
                $current_menu = $value[2];
                $priority     = 0;
            }
        }

        // The dashboard is the default route and its menu entry points at the bare admin
        // base, so no query fragment matches it by URL. An empty query string is the
        // reliable signal for that route — fall back to the dashboard when nothing else
        // matched, so the highlight never silently disappears on the home page.
        if ($current_menu === '' && ($actual_url === '' || $actual_page === 'dashboard')) {
            $current_menu = 'dash';
        }

        return array($current_menu, $current_submenu);
    }

    /**
     * Is this array a real section, or the husk add_submenu() leaves behind?
     *
     * Handing add_submenu() a menu id that was never registered still creates
     * `$aMenu[$id]['sub'][…]`, producing an entry with a submenu but no title, url or
     * capability. Rendering that gives a blank, clickable row, and reading its missing
     * indices warns on PHP 8 — so both render paths skip it and the plugin author sees
     * their item missing rather than the whole sidebar growing an empty section.
     *
     * @param mixed $value
     *
     * @return bool
     */
    private static function isSection($value)
    {
        return is_array($value) && isset($value[0], $value[1]) && $value[0] !== '';
    }

    /**
     * Key of the first entry in this section that core did not register, or null.
     *
     * Only meaningful where core grouped the section under headings — elsewhere there is
     * no group for an appended entry to be mistaken for, and a rule would be noise. An
     * entry that brings its own heading needs no rule either: the heading is the boundary.
     *
     * @param string                                   $menuId
     * @param array<int,array{0:bool,1:array,2:string}> $visible list of array($isDivider, $entry, $key)
     *
     * @return string|null
     */
    private function firstAddedKey($menuId, array $visible)
    {
        $core = $this->aCoreSubmenus[$menuId] ?? null;
        if ($core === null) {
            return null;
        }
        $core = array_merge($core, $this->aPlaced[$menuId] ?? array());

        $grouped = false;
        foreach ($visible as $entry) {
            if ($entry[0] && in_array($entry[2], $core, true)) {
                $grouped = true;
                break;
            }
        }
        if (!$grouped) {
            return null;
        }

        foreach ($visible as $entry) {
            if (!in_array($entry[2], $core, true)) {
                return $entry[0] ? null : $entry[2];
            }
        }

        return null;
    }

    /**
     * @deprecated 7.0.0 Use getInstance(); it returns the shared instance, not a new one.
     */
    public static function newInstance()
    {
        return self::getInstance();
    }

    /**
     * Return menu as array
     *
     * @return array<string,mixed> Sections keyed by menu id, each with an optional 'sub' list
     */
    public function get_array_menu()
    {
        return $this->aMenu;
    }

    /**
     * Render Menu in Admin Sidebar
     *
     * @param string $menuId
     * @param mixed  $value         The section entry; anything that is not a section renders ''
     * @param string $activeMenu
     * @param string $activeSubmenu
     *
     * @return string
     */
    private function renderMenu($menuId, $value, $activeMenu, $activeSubmenu, bool $bands = true)
    {
        if (!self::isSection($value)) {
            return '';
        }

        $is_moderator = osc_is_moderator();
        $str          = '';
        // A moderator sees Plugins only for plugin links marked for moderators; its heading opens the first.
        if ($is_moderator && $menuId === 'plugins' && $value[3] !== 'moderator') {
            $groups = $this->pluginGroups($this->activeNames ??= self::activePluginNames($this->aOwner), true);
            if ($groups === array()) {
                return '';
            }
            $value[1] = $groups[0]['entries'][0]['url'];
            $value[3] = 'moderator';
        }
        //If user is moderator and menu access is not available don't print menu
        if (!$is_moderator || ($value[3] === 'moderator')) {
            $grouped = AdminThemes::getInstance()->supports('menu-groups');
            $icon = $value['icon'] ?? $value[4];
            if (!$icon || str_starts_with($icon, 'http')) {
                $icon = 'bi bi-app';
            }
            $menuTag = '<i class="' . $icon . '"' . (isset($value['icon']) ? ' aria-hidden="true"></i>' : '></i> ');

            $isCurrent = ($activeMenu === $menuId);
            $band = $bands && in_array($menuId, self::BAND_STARTS, true) ? ' nav-item-band' : '';

            $str .= '<li class="nav-item mb-1' . $band . '">';
            $str .= '<div class="nav-link ' . ($isCurrent ? 'active' : '') . '">';
            // aria-current on the section only when it has no submenu to carry it: with a
            // submenu the child link is the actual current page, and two aria-currents in
            // one tree tell a screen reader the user is in two places at once.
            $ariaSection = ($isCurrent && empty($value['sub'])) ? ' aria-current="page"' : '';
            $label = $value[0];
            if ($grouped) {
                $label = '<span class="osc-nav-name">' . $label . '</span>';
            }
            $description = $grouped ? $this->queueDescription((string) $menuId) : '';
            if ($description !== '') {
                $ariaSection .= ' aria-description="' . osc_esc_html($description) . '"';
            }
            $str .= '<a class="h6" href="' . $value[1] . '"' . $ariaSection . '>';
            $str .= $menuTag . ' ' . $label . self::countBadge($value['count'] ?? 0, $description) . '</a>';

            if (isset($value['sub']) && !empty($value['sub'])) {
                $isOpen = ($activeMenu === $menuId);
                $str    .= ' <button type="button" class="nav-chevron' . ($isOpen ? '' : ' collapsed')
                           . '" data-osc-collapse="#' . $menuId . '-submenu"'
                           . ' aria-expanded="' . ($isOpen ? 'true' : 'false') . '"'
                           . ' aria-controls="' . $menuId . '-submenu"'
                           . ' aria-label="'
                           . osc_esc_html(sprintf(__('Toggle the %s submenu'), \mindstellar\utility\Sanitize::stripTags($value[0]))) . '">'
                           . '<i class="bi bi-chevron-down" aria-hidden="true"></i></button>';
                $str .= '</div>';
                $str .= $this->renderSubMenu($menuId, $value['sub'], $is_moderator, $activeMenu, $activeSubmenu);
            } else {
                $str .= '</div>';
            }

            $str .= '</li>' . PHP_EOL;
        }

        return $str;
    }

    /**
     * Private function for rendering submenus
     *
     * @param string                     $parentMenuId
     * @param array<string,array<mixed>> $subMenu
     * @param bool                       $is_moderator
     * @param string                     $activeMenu
     * @param string                     $activeSubmenu
     * @param bool                       $grouped      Plugins only: the entries are already grouped by plugin
     *
     * @return string
     */
    private function renderSubMenu($parentMenuId, $subMenu, $is_moderator, $activeMenu, $activeSubmenu, bool $grouped = false)
    {
        if ($parentMenuId === 'settings') {
            return $this->renderGroupList($parentMenuId, $activeMenu, $activeSubmenu);
        }
        if ($parentMenuId === 'plugins' && !$grouped) {
            return $this->renderPluginList($this->activeNames ??= self::activePluginNames($this->aOwner), $activeMenu, $activeSubmenu);
        }
        $str =
            '<ul class="sidebar-submenu collapse list-unstyled ' . ($activeMenu === $parentMenuId ? 'show' : '') . '" id="' . $parentMenuId
            . '-submenu">';
        // Which items this admin may see. Index 4 is the capability on a submenu entry.
        //
        // A divider is skipped here on purpose. It is a label with no destination, so it can
        // expose nothing, and judging it by its own capability gives the two ways a heading
        // can be wrong: `add_submenu_divider()` defaults the capability to null, hiding a
        // plugin's heading from a moderator while its items still show, and a heading whose
        // whole group is filtered out stays behind titling nothing. Its visibility is decided
        // below, by what actually follows it.
        $visible = array();
        foreach ($subMenu as $key => $arrSubMenu) {
            $isDivider = strpos($arrSubMenu[1], 'divider_') === 0;
            if (!$isDivider && $this->movedTo((string) $parentMenuId, (string) $key) !== null) {
                continue;
            }
            if (!$isDivider) {
                $capability = $arrSubMenu[4] ?? $arrSubMenu[3];
                if ($is_moderator && $capability !== 'moderator') {
                    continue;
                }
            }
            $visible[] = array($isDivider, $arrSubMenu, $key);
        }

        // Entries registered after core finished — by a plugin or the admin theme — are
        // appended, so in a section that uses headings they fall under whichever one core
        // happened to write last and read as part of it. A hairline closes core's final
        // group ahead of them. It carries no label: naming the group would mean inventing
        // a translated string for "everything else", and the boundary is the whole point.
        $break = $this->firstAddedKey($parentMenuId, $visible);
        $parentCount = AdminThemes::getInstance()->supports('menu-groups') && !empty($this->aMenu[$parentMenuId]['count']);

        foreach ($visible as $i => list($isDivider, $arrSubMenu, $key)) {
            if ($break !== null && $key === $break) {
                $str .= '<li class="submenu-break" aria-hidden="true"></li>' . PHP_EOL;
            }
            if ($isDivider) {
                // Keep it only if a real item follows before the next heading.
                $next = $visible[$i + 1] ?? null;
                if ($next === null || $next[0]) {
                    continue;
                }
                $str .= '<li class="submenu-divide">' . $arrSubMenu[0] . '</li>' . PHP_EOL;
            } else {
                $isCurrent = ($activeSubmenu === $arrSubMenu[2]);
                $description = $parentCount && !empty($arrSubMenu['count'])
                    ? osc_esc_html($this->queueDescription((string) $parentMenuId, (string) $arrSubMenu[2])) : '';
                $str       .= '<li><a class="nav-link py-1 ' . ($isCurrent ? 'sub-active' : '')
                              . '" id="' . $arrSubMenu[2] . '" href="' . $arrSubMenu[1] . '"'
                              . ($description !== '' ? ' aria-description="' . $description . '" title="' . $description . '"' : '')
                              . ($isCurrent ? ' aria-current="page"' : '') . '>'
                              . $arrSubMenu[0]
                              . (($arrSubMenu['hint'] ?? '') !== '' ? ' <span class="submenu-hint">' . osc_esc_html($arrSubMenu['hint']) . '</span>' : '')
                              . ($parentCount ? '' : self::countBadge($arrSubMenu['count'] ?? 0))
                              . '</a></li>' . PHP_EOL;
            }
        }
        $str .= '</ul>';

        return $str;

    }

    /**
     * Remove menu and submenus under menu with id $id_menu
     *
     * @param string $menu_id
     *
     * @return void
     */
    public function remove_menu($menu_id)
    {
        unset($this->aMenu[$menu_id]);
    }

    /**
     * Remove submenu with id $id_submenu under menu id $id_menu
     *
     * @param string $menu_id
     * @param string $submenu_id
     *
     * @return void
     */
    public function remove_submenu($menu_id, $submenu_id)
    {
        unset($this->aMenu[$menu_id]['sub'][$submenu_id], $this->aOwner[$menu_id][$submenu_id]);
    }

    // common functions

    /**
     * Add a group heading under menu id $menu_id.
     *
     * The heading titles whatever is added after it, until the next heading. It is drawn
     * only when a visible item follows, so $capability does not govern it — a label has no
     * destination to protect, and the items decide whether their heading is worth drawing.
     *
     * @param string      $menu_id
     * @param string      $submenu_title
     * @param string      $submenu_id
     * @param string|null $capability Kept for signature compatibility; not used for visibility.
     *
     * @return void
     * @since 3.1
     */
    public function add_submenu_divider($menu_id, $submenu_title, $submenu_id, $capability = null)
    {
        $array                                                  = array(
            $submenu_title,
            'divider_' . $submenu_id,
            $menu_id,
            $capability
        );
        unset($this->coreItems[$menu_id]['divider_' . $submenu_id]);
        $this->aMenu[$menu_id]['sub']['divider_' . $submenu_id] = $array;
        $this->setOwner($menu_id, 'divider_' . $submenu_id, '');
    }

    /**
     * Remove the group heading $submenu_id under menu id $menu_id
     *
     * @param string $menu_id
     * @param string $submenu_id
     *
     * @return void
     * @since 3.1
     */
    public function remove_submenu_divider($menu_id, $submenu_id)
    {
        unset($this->aMenu[$menu_id]['sub']['divider_' . $submenu_id]);
    }

    /**
     * Add a submenu entry under the Listings section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_items($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        $this->add_submenu('items', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Add a submenu entry under the Listings section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_categories($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        // Categories is an entry under Listings and has never been a section of its own,
        // so there is no 'categories' menu to attach to. Naming one anyway left behind a
        // menu entry holding nothing but a 'sub' key — no title, no url, no capability —
        // which rendered as a blank clickable row at the foot of the sidebar. Put the
        // item where Categories actually lives instead.
        $this->add_submenu('items', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Add a submenu entry under the Pages section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_pages($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        $this->add_submenu('pages', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Add a submenu entry under the Appearance section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_appearance($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        $this->add_submenu('appearance', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Add a submenu entry under the Plugins section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_plugins($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        $this->add_submenu('plugins', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Add a submenu entry under the Settings section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_settings($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        $this->add_submenu('settings', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Add a submenu entry under the Tools section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_tools($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        $this->add_submenu('tools', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Add a submenu entry under the Users section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_users($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        $this->add_submenu('users', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Add a submenu entry under the Statistics section.
     *
     * @param string      $submenu_title
     * @param string      $url
     * @param string      $submenu_id
     * @param string|null $capability 'moderator' to keep it visible to moderators
     * @param string|null $icon_url
     *
     * @return void
     */
    public function add_menu_stats($submenu_title, $url, $submenu_id, $capability = null, $icon_url = null)
    {
        $this->add_submenu('stats', $submenu_title, $url, $submenu_id, $capability, $icon_url);
    }

    /**
     * Drop every registered menu and submenu.
     *
     * @return void
     */
    public function clear_menu()
    {
        $this->aMenu = array();
    }
}
