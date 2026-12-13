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

namespace mindstellar\user;

use Closure;
use mindstellar\container\Container;
use mindstellar\database\DbException;
use mindstellar\search\AlertStore;
use mindstellar\user\role\RolePolicy;
use mindstellar\utility\Utils;

/**
 * The one "My account" menu: the `user_menu_filter` entries with who may see each, sorted into
 * groups, and the markup every theme places. An entry is `name`, `url`, `class` plus the optional
 * `group`, `group_label`, `order`, `icon`, `badge`, `roles`, `audience`, `contexts` and `match` keys.
 * `match` lists the pages the entry is current on: `route:<name>`, `<location>/<section>` or
 * `<location>/*` (any section, weaker than a named one).
 */
final class AccountNav
{
    /** Groups core knows, in the order they come; plugin groups sit between selling and account. */
    public const MAIN = '';

    public const SELLING = 'selling';

    public const ACCOUNT = 'account';

    /** The group of log out, drawn last on its own. */
    public const END = '#end';

    public const DEFAULT_ORDER = 50;

    /** The `match` rules of core's entries by class, added to any entry of that class. */
    public const CORE_MATCH = [
        'opt_dashboard'      => ['user/dashboard'],
        'opt_alerts'         => ['user/alerts'],
        // The pay step after posting belongs to the seller's listings.
        'opt_items'          => ['user/items', 'billing/publish'],
        'opt_messages'       => ['messages/*'],
        'opt_account'        => ['user/profile', 'user/delete'],
        'opt_signin'         => ['user/change_email', 'user/change_password', 'user/change_username'],
        'opt_addresses'      => ['user/addresses', 'user/addresses_post'],
        'opt_api_access'     => ['user/api_access', 'user/api_access_post'],
        'opt_billing_buy'    => ['billing/buy', 'billing/checkout'],
        'opt_billing_orders' => ['billing/orders', 'billing/receipt', 'billing/return'],
        // The wallet has no action of its own: CWebBilling shows it for any other billing page.
        'opt_billing_wallet' => ['billing/*'],
    ];

    /** Icon name => SVG shapes on a 24-unit grid, drawn with the text colour. The set is closed: an unknown name draws no icon. */
    public const ICONS = [
        'home'       => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V21h14V9.5"/>',
        'message'    => '<path d="M21 12a8 8 0 0 1-11.8 7.05L3 21l1.95-6.2A8 8 0 1 1 21 12z"/>',
        'receipt'    => '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
        'bell'       => '<path d="M6 16v-5a6 6 0 0 1 12 0v5l2 2H4z"/><path d="M10 21h4"/>',
        'box'        => '<path d="M3 7.5 12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5 12 12l9-4.5M12 12v9"/>',
        'eye'        => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'card'       => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 10h18"/>',
        'user'       => '<circle cx="12" cy="8" r="4"/><path d="M4 21a8 8 0 0 1 16 0"/>',
        'lock'       => '<rect x="4" y="11" width="16" height="10" rx="2"/><path d="M8 11V7a4 4 0 0 1 8 0v4"/>',
        'pin'        => '<path d="M12 21s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="9" r="2.5"/>',
        'key'        => '<circle cx="8" cy="15" r="4"/><path d="m11 12 9-9M16 7l3 3"/>',
        'logout'     => '<path d="M9 4H5v16h4"/><path d="m14 8 4 4-4 4M18 12H9"/>',
        'calendar'   => '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
        'graduation' => '<path d="m2 9 10-5 10 5-10 5z"/><path d="M6 11v5c0 1.5 2.7 3 6 3s6-1.5 6-3v-5"/>',
        'heart'      => '<path d="M12 20s-8-4.7-8-10.5A4.5 4.5 0 0 1 12 7a4.5 4.5 0 0 1 8 2.5C20 15.3 12 20 12 20z"/>',
    ];

    /** Whether this request printed the icon sprite and the phone script. */
    private static bool $printed = false;

    /** @var Closure(int,string):bool */
    private Closure $holds;

    /**
     * @param Closure(int,string):bool|null $holds whether a user holds a role, for tests; RolePolicy::holds() by default
     */
    public function __construct(?Closure $holds = null)
    {
        $this->holds = $holds ?? static fn (int $userId, string $role): bool
            => Container::root()->get(RolePolicy::class)->holds($userId, $role);
    }

    /**
     * Core's own entries, before the filter. A shopper gets Alerts only while they follow a
     * product, the only alerts their alerts page lists.
     *
     * @return list<array<string,mixed>>
     */
    public static function coreItems(): array
    {
        $items = [
            ['name' => _m('Dashboard'), 'url' => osc_user_dashboard_url(), 'class' => 'opt_dashboard', 'order' => 10, 'icon' => 'home'],
            ['name' => _m('Alerts'), 'url' => osc_user_alerts_url(), 'class' => 'opt_alerts', 'order' => 40, 'icon' => 'bell'],
            ['name' => _m('Your listings'), 'url' => osc_user_list_items_url(), 'class' => 'opt_items',
             'group' => self::SELLING, 'order' => 10, 'icon' => 'box', 'audience' => 'seller'],
            ['name' => _m('Public profile'), 'url' => osc_user_public_profile_url(osc_logged_user_id()), 'class' => 'opt_publicprofile',
             'group' => self::SELLING, 'order' => 20, 'icon' => 'eye', 'audience' => 'seller'],
            ['name' => _m('Profile'), 'url' => osc_user_profile_url(), 'class' => 'opt_account',
             'group' => self::ACCOUNT, 'order' => 10, 'icon' => 'user'],
            ['name' => _m('Sign-in details'), 'url' => osc_change_user_email_url(), 'class' => 'opt_signin',
             'group' => self::ACCOUNT, 'order' => 20, 'icon' => 'lock'],
            ['name' => _m('Log out'), 'url' => osc_user_logout_url(), 'class' => 'opt_logout', 'group' => self::END, 'icon' => 'logout'],
        ];
        if (osc_is_shopper() && !self::hasProductAlerts((int) osc_logged_user_id())) {
            unset($items[1]);
        }

        return array_values($items);
    }

    /**
     * The entries after `user_menu_filter`: an entry repeating an earlier one's class and url
     * dropped, the ones this user may not see dropped, sorted by group then `order`, log out last.
     *
     * @param array<int,mixed>|null $base the entries to filter, or null for core's list
     * @param bool                  $markCurrent false skips the `current` flags
     * @param array<string,mixed>   $options account layout settings for this page
     *
     * @return list<array<string,mixed>>
     */
    public function items(?array $base = null, bool $markCurrent = true, array $options = []): array
    {
        $base ??= self::coreItems();
        $items = osc_apply_filter('user_menu_filter', $base);
        if (!is_array($items)) {
            return [];
        }

        $shopper = osc_is_shopper();
        $userId  = (int) osc_logged_user_id();
        $seen    = [];
        $kept    = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $class = (string) ($item['class'] ?? '');
            $key   = $class . "\n" . (string) ($item['url'] ?? '');
            if (($class !== '' && isset($seen[$key])) || !self::audienceAllows($item, $shopper)
                || (!empty($item['contexts']) && !in_array($options['context'] ?? '', (array) $item['contexts'], true))
                || !$this->rolesAllow($item, $userId)
            ) {
                continue;
            }
            $seen[$key] = true;
            if (isset(self::CORE_MATCH[$class])) {
                $item['match'] = array_merge((array) ($item['match'] ?? []), self::CORE_MATCH[$class]);
            }
            // Lists from older themes give log out no group.
            if ($class === 'opt_logout' && !isset($item['group'])) {
                $item['group'] = self::END;
            }
            $kept[] = $item;
        }

        $rank = $this->groupRanks($kept);
        // usort is stable, so entries with the same group and order keep the filter's order.
        usort($kept, static fn (array $a, array $b): int => [$rank[self::groupOf($a)], self::orderOf($a)]
            <=> [$rank[self::groupOf($b)], self::orderOf($b)]);
        $menu = $options['menu'] ?? '';
        $links = is_string($menu) && $menu !== '' && $kept !== [] ? osc_menu($menu) : [];
        if ($links) {
            $kept = self::withMenu($links, $kept, array_merge($base, $items));
        }

        return $markCurrent ? $this->markCurrent($kept, $links !== []) : $kept;
    }

    /**
     * Pin the menu's top-level links in the main group. Preserve each matching entry's
     * icon and page rules, and leave links outside the menu in their original groups.
     *
     * @param array<int,array<string,mixed>> $links
     * @param list<array<string,mixed>> $visible
     * @param array<mixed> $registered entries before and after the plugin filter
     * @return list<array<string,mixed>>
     */
    private static function withMenu(array $links, array $visible, array $registered): array
    {
        // A link copied into Appearance must not restore a hidden entry. Some core links
        // are registered only when the current account has access.
        $known = [];
        foreach (array_merge(array_column($registered, 'url'), [
            osc_user_alerts_url(), osc_messaging_inbox_url(), osc_user_addresses_url(), osc_user_api_access_url(),
            osc_billing_orders_url(), osc_billing_wallet_url(), osc_billing_buy_url(),
        ]) as $url) {
            $known[self::linkKey((string) $url)] = true;
        }
        $byUrl = [];
        foreach ($visible as $index => $item) {
            $byUrl[self::linkKey((string) ($item['url'] ?? ''))] ??= $index;
        }

        $pinned = [];
        foreach ($links as $link) {
            $key = self::linkKey($link['url']);
            if (isset($pinned[$key])) {
                continue;
            }
            if (isset($byUrl[$key])) {
                $index = $byUrl[$key];
                $item  = $visible[$index];
                if (self::groupOf($item) === self::END) {
                    continue;
                }
                unset($visible[$index]);
            } elseif (isset($known[$key])) {
                continue;
            } else {
                $item = ['url' => $link['url']];
            }
            $item['name']  = $link['label'];
            $item['group'] = self::MAIN;
            $pinned[$key]  = $item;
        }

        return array_merge(array_values($pinned), $visible);
    }

    private static function linkKey(string $url): string
    {
        return Utils::toSitePath(explode('#', $url, 2)[0]);
    }

    /**
     * The entries in their groups, in group order, with log out alone under END.
     *
     * @param list<array<string,mixed>> $items from items()
     *
     * @return array<string,array{label:string,items:list<array<string,mixed>>}>
     */
    public function groups(array $items): array
    {
        $groups = [self::MAIN => ['label' => '', 'items' => []]];
        $end    = [];
        foreach ($items as $item) {
            $key = self::groupOf($item);
            if ($key === self::END) {
                $end[] = $item;
                continue;
            }
            if (!isset($groups[$key])) {
                $groups[$key] = ['label' => self::coreLabel($key) ?? '', 'items' => []];
            }
            if ($groups[$key]['label'] === '' && $key !== self::MAIN && is_string($item['group_label'] ?? null)) {
                $groups[$key]['label'] = trim($item['group_label']);
            }
            $groups[$key]['items'][] = $item;
        }
        foreach ($groups as $key => $group) {
            if ($key !== self::MAIN && $group['label'] === '') {
                $groups[$key]['label'] = ucfirst((string) $key);
            }
        }
        if ($end !== []) {
            $groups[self::END] = ['label' => '', 'items' => $end];
        }

        return $groups;
    }

    /**
     * The menu's markup. The first call of a request also prints the icon sprite and the script
     * that folds the menu into one row while the theme shows its toggle. The `user_menu` hook
     * prints in the last list before log out, where the old single list fired it.
     *
     * @param array<string,mixed> $options account layout settings for this page
     */
    public function render(array $options = []): string
    {
        $items = $this->items(null, true, $options);
        $icons = ($options['icons'] ?? true) !== false;
        if ($items === []) {
            return '';
        }
        $groups  = $this->groups($items);
        $current = '';
        foreach ($items as $item) {
            if (!empty($item['current'])) {
                $current = (string) ($item['name'] ?? '');
                break;
            }
        }
        $filled   = array_keys(array_filter(
            array_diff_key($groups, [self::END => true]),
            static fn (array $group): bool => $group['items'] !== []
        ));
        $sections = count($filled);
        $hookIn   = (string) (end($filled) ?: self::MAIN);

        $html = '<nav class="oe-account-nav" aria-label="' . osc_esc_html(_m('Your account')) . '">'
            . '<h2>' . osc_esc_html(_m('Your account')) . '</h2>'
            . '<details class="oe-account-nav-menu" open>'
            . '<summary class="oe-account-nav-toggle"><span>' . osc_esc_html(_m('Menu')) . '</span>'
            . ($current !== '' ? ' <b>' . osc_esc_html($current) . '</b>' : '') . '</summary>';
        foreach ($groups as $key => $group) {
            $key = (string) $key;
            if ($key === self::END) {
                $html .= '<ul class="oe-account-nav-list oe-account-nav-end">' . self::entries($group['items'], $icons) . '</ul>';
                continue;
            }
            $list = '<ul class="oe-account-nav-list" data-group="' . osc_esc_html($key) . '">' . self::entries($group['items'], $icons);
            if ($key === $hookIn) {
                // Plugins written for the old menu echo an <li> on this hook.
                ob_start();
                osc_run_hook('user_menu');
                $list .= ob_get_clean();
            }
            if ($key === self::MAIN) {
                $html .= $list . '</ul>';
                continue;
            }
            $heading = $sections > 1
                ? '<h3 class="oe-account-nav-heading">' . osc_esc_html($group['label']) . '</h3>'
                : '';
            $html .= '<div class="oe-account-nav-section" data-group="' . osc_esc_html($key) . '">'
                . $heading . $list . '</ul></div>';
        }
        $html .= '</details></nav>';

        if (!self::$printed) {
            self::$printed = true;
            $html = self::sprite() . $html . self::script();
        }

        return $html;
    }

    /**
     * @param list<array<string,mixed>> $items
     */
    private static function entries(array $items, bool $icons): string
    {
        $html = '';
        foreach ($items as $item) {
            if (empty($item['name']) || empty($item['url']) || !self::safeUrl((string) $item['url'])) {
                continue;
            }
            $icon = $icons && is_string($item['icon'] ?? null) && isset(self::ICONS[$item['icon']])
                ? '<svg class="oe-nav-icon" width="18" height="18" aria-hidden="true" focusable="false"><use href="#oe-i-'
                    . $item['icon'] . '"/></svg>'
                : '';
            $badge = $item['badge'] ?? '';
            $badge = (is_string($badge) || is_int($badge)) && $badge !== ''
                ? '<span class="oe-account-nav-badge">' . osc_esc_html((string) $badge) . '</span>'
                : '';
            $html .= '<li class="' . osc_esc_html((string) ($item['class'] ?? '')) . '"><a href="'
                . osc_esc_html((string) $item['url']) . '"' . (!empty($item['current']) ? ' aria-current="page"' : '') . '>'
                . $icon . '<span>' . osc_esc_html((string) $item['name']) . '</span>' . $badge . '</a></li>';
        }

        return $html;
    }

    /** A relative url, or one on http or https. */
    public static function safeUrl(string $url): bool
    {
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (trim($url) === '' || preg_match('/[\x00-\x1f\x7f\\\\]/', $url)) {
            return false;
        }

        return !preg_match('/^\s*([a-z][a-z0-9+.-]*):/i', $url, $m) || in_array(strtolower($m[1]), ['http', 'https'], true);
    }

    private static function sprite(): string
    {
        $symbols = '';
        foreach (self::ICONS as $name => $shapes) {
            $symbols .= '<symbol id="oe-i-' . $name . '" viewBox="0 0 24 24" fill="none" stroke="currentColor"'
                . ' stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round">' . $shapes . '</symbol>';
        }

        // The toggle stays hidden unless the theme shows it, so the script never folds the menu on a theme that does not style it.
        return '<style>:where(.oe-account-nav-toggle){display:none}</style>'
            . '<svg xmlns="http://www.w3.org/2000/svg" width="0" height="0" aria-hidden="true"'
            . ' style="position:absolute;width:0;height:0;overflow:hidden">' . $symbols . '</svg>';
    }

    /** Closes the menu when its toggle is shown (a narrow screen) and opens it when the toggle is hidden. */
    private static function script(): string
    {
        return '<script>(function(){function f(){document.querySelectorAll("details.oe-account-nav-menu").forEach(function(d){'
            . 'var t=d.querySelector(".oe-account-nav-toggle"),n=!!t&&getComputedStyle(t).display!=="none";'
            . 'if(d.oeNarrow!==n){d.oeNarrow=n;d.open=!n;}});}f();addEventListener("resize",f);})();</script>';
    }

    /**
     * Whether an entry's `audience` lets this viewer see it: `seller` hides it from a shopper,
     * `shopper` shows it only to one.
     *
     * @param array<string,mixed> $entry
     */
    private static function audienceAllows(array $entry, bool $shopper): bool
    {
        return match ($entry['audience'] ?? 'all') {
            'seller'  => !$shopper,
            'shopper' => $shopper,
            default   => true,
        };
    }

    /**
     * @param array<string,mixed> $item
     */
    private function rolesAllow(array $item, int $userId): bool
    {
        $roles = array_filter((array) ($item['roles'] ?? []), 'is_string');
        if ($roles === []) {
            return true;
        }
        if ($userId <= 0) {
            return false;
        }
        foreach ($roles as $role) {
            if (($this->holds)($userId, $role)) {
                return true;
            }
        }

        return false;
    }

    private static function hasProductAlerts(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        try {
            return AlertStore::hasForUser($userId, \Alerts::PRODUCT);
        } catch (DbException $e) {
            error_log('Shopclass product alert lookup failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param list<array<string,mixed>> $items
     *
     * @return array<string,int> group => rank: main, selling, plugin groups as first seen, account
     */
    private function groupRanks(array $items): array
    {
        $rank = [self::MAIN => 0, self::SELLING => 1];
        $next = 2;
        foreach ($items as $item) {
            $key = self::groupOf($item);
            if (!isset($rank[$key]) && $key !== self::ACCOUNT && $key !== self::END) {
                $rank[$key] = $next++;
            }
        }
        $rank[self::ACCOUNT] = $next;
        $rank[self::END]     = $next + 1;

        return $rank;
    }

    /**
     * The first entry with a rule naming the page shown is current; failing that, the first with a
     * `<location>/*` rule for it.
     *
     * @param list<array<string,mixed>> $items
     *
     * @return list<array<string,mixed>>
     */
    private function markCurrent(array $items, bool $matchUrl): array
    {
        $here = null;
        foreach ([false, true] as $wild) {
            foreach ($items as $k => $item) {
                foreach ((array) ($item['match'] ?? []) as $rule) {
                    if (is_string($rule) && str_ends_with($rule, '/*') === $wild && self::matches($rule)) {
                        $here = $k;
                        break 3;
                    }
                }
            }
        }
        if ($here === null && $matchUrl) {
            $path = (string) \Params::getServerParam('REQUEST_URI', false, false, false);
            foreach ($items as $k => $item) {
                if ($path !== '' && self::linkKey((string) ($item['url'] ?? '')) === $path) {
                    $here = $k;
                    break;
                }
            }
        }
        foreach ($items as $k => $item) {
            $items[$k]['current'] = $k === $here;
        }

        return $items;
    }

    /** Whether the page shown is `route:<name>`, `<location>/<section>` or `<location>/*`. */
    private static function matches(string $rule): bool
    {
        if (str_starts_with($rule, 'route:')) {
            return substr($rule, 6) !== '' && \Params::getParamString('route') === substr($rule, 6);
        }
        [$location, $section] = array_pad(explode('/', $rule, 2), 2, '');
        if ($location === '') {
            return false;
        }

        return $section === '*' ? osc_get_osclass_location() === $location : osc_is_current_page($location, $section);
    }

    /** @param array<string,mixed> $item */
    private static function groupOf(array $item): string
    {
        return is_string($item['group'] ?? null) ? $item['group'] : self::MAIN;
    }

    /** @param array<string,mixed> $item */
    private static function orderOf(array $item): int
    {
        return is_numeric($item['order'] ?? null) ? (int) $item['order'] : self::DEFAULT_ORDER;
    }

    private static function coreLabel(string $group): ?string
    {
        return match ($group) {
            self::MAIN    => '',
            self::SELLING => _m('Selling'),
            self::ACCOUNT => _m('Settings'),
            default       => null,
        };
    }
}
