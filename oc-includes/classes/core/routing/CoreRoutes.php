<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\routing;

use mindstellar\language\LanguagePrefixes;

/**
 * Every core page that has a friendly URL, declared once.
 *
 * Both directions read this table: Rewrite::buildRules() compiles the match
 * patterns from it, and osc_core_url() builds the outgoing link from it. Before,
 * each route was written twice -- a regular expression on one side and a string
 * concatenation on the other -- and the two drifted silently, because nothing
 * fails when a link points somewhere no rule answers.
 *
 * Permalink structures ({ITEM_ID}, {PAGE_SLUG}, {CATEGORIES}) are not here. Those
 * already have a single definition in their own preference, and their builders
 * need category lookups this table has no business doing.
 */
class CoreRoutes
{
    /**
     * The table, in the order the rules must be tried. Order is load bearing:
     * the first pattern that matches wins, so a route whose path is a prefix of
     * another's has to come after it.
     *
     * pref    preference holding the editable path; null for a route that has no
     *         friendly form and is always built as a query string
     * path    fixed friendly path, for a route with no preference
     * to      fixed query parameters, in the order they are written
     * params  arguments, in path order. Each may set:
     *           re        pattern that captures it in a rule
     *           query     true to keep it a query parameter even when rewriting
     *           keepEmpty true to keep an empty value in the path
     *           enc       true to urlencode it
     *           sep       what precedes it in the pattern (default '/')
     * order   query parameter order, when it differs from path order
     * tail    end of the pattern (default '/?$')
     * base    'admin' to build against the admin URL instead of the site's
     * rule    false for a route that generates no rewrite rule
     * group   which block of the rule table it belongs to: 'listing' rules are
     *         tried before the listing permalink pattern, 'account' after it
     * localized false for a route whose URL never carries a language
     *
     * @return array<string,array<string,mixed>>
     */
    public static function all(): array
    {
        return array(
            'contact' => array(
                'group' => 'listing',
                'pref' => 'rewrite_contact',
                'to'   => array('page' => 'contact'),
            ),
            'feed' => array(
                'group' => 'listing',
                'pref' => 'rewrite_feed',
                'to'   => array('page' => 'search', 'sFeed' => 'rss'),
            ),
            'feed_named' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_feed',
                'to'     => array('page' => 'search'),
                'params' => array('sFeed' => array('re' => '(.+)')),
            ),
            'language' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_language',
                'to'     => array('page' => 'language'),
                'params' => array('locale' => array('re' => '(.*?)')),
                'localized' => false,
            ),
            'search' => array(
                'group' => 'listing',
                'pref' => 'rewrite_search_url',
                'to'   => array('page' => 'search'),
                'tail' => '$',
            ),
            'search_params' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_search_url',
                'to'     => array('page' => 'search'),
                'params' => array('sParams' => array('re' => '(.*)')),
                'tail'   => '$',
            ),
            'item_mark' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_item_mark',
                'to'     => array('page' => 'item', 'action' => 'mark'),
                'params' => array(
                    'as' => array('re' => '(.*?)'),
                    'id' => array('re' => '([0-9]+)'),
                ),
            ),
            'item_send_friend' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_item_send_friend',
                'to'     => array('page' => 'item', 'action' => 'send_friend'),
                'params' => array('id' => array('re' => '([0-9]+)')),
            ),
            'item_contact' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_item_contact',
                'to'     => array('page' => 'item', 'action' => 'contact'),
                'params' => array('id' => array('re' => '([0-9]+)')),
            ),
            'item_new' => array(
                'group' => 'listing',
                'pref' => 'rewrite_item_new',
                'to'   => array('page' => 'item', 'action' => 'item_add'),
            ),
            'item_new_in_category' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_item_new',
                'to'     => array('page' => 'item', 'action' => 'item_add'),
                'params' => array('catId' => array('re' => '([0-9]+)')),
            ),
            'item_activate' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_item_activate',
                'to'     => array('page' => 'item', 'action' => 'activate'),
                'params' => array(
                    'id'     => array('re' => '([0-9]+)'),
                    'secret' => array('re' => '(.*?)', 'keepEmpty' => true),
                ),
            ),
            'item_edit' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_item_edit',
                'to'     => array('page' => 'item', 'action' => 'item_edit'),
                'params' => array(
                    'id'     => array('re' => '([0-9]+)'),
                    'secret' => array('re' => '(.*?)', 'keepEmpty' => true),
                ),
            ),
            'item_delete' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_item_delete',
                'to'     => array('page' => 'item', 'action' => 'item_delete'),
                'params' => array(
                    'id'     => array('re' => '([0-9]+)'),
                    'secret' => array('re' => '(.*?)', 'keepEmpty' => true),
                ),
            ),
            'item_resource_delete' => array(
                'group' => 'listing',
                'pref'   => 'rewrite_item_resource_delete',
                'to'     => array('page' => 'item', 'action' => 'deleteResources'),
                'params' => array(
                    'id'     => array('re' => '([0-9]+)'),
                    'item'   => array('re' => '([0-9]+)'),
                    'code'   => array('re' => '([0-9A-Za-z]+)'),
                    'secret' => array('re' => '(.*?)', 'sep' => '/?'),
                ),
            ),
            'item' => array(
                'to'     => array('page' => 'item'),
                'params' => array('id' => array()),
                'rule'   => false,
            ),
            'item_delete_comment' => array(
                'to'     => array('page' => 'item', 'action' => 'delete_comment'),
                'params' => array('id' => array(), 'comment' => array()),
                'rule'   => false,
            ),
            // The friendly form of a static page comes from the {PAGE_SLUG}/{PAGE_ID}
            // structure, which its own builder expands; only the query form is here.
            'page' => array(
                'to'     => array('page' => 'page'),
                'params' => array('id' => array()),
                'rule'   => false,
            ),
            'item_view_beacon' => array(
                'to'     => array('page' => 'item', 'action' => 'view_beacon'),
                'params' => array('id' => array()),
                'rule'   => false,
            ),
            'user_login' => array(
                'pref' => 'rewrite_user_login',
                'to'   => array('page' => 'login'),
            ),
            'user_dashboard' => array(
                'pref' => 'rewrite_user_dashboard',
                'to'   => array('page' => 'user', 'action' => 'dashboard'),
            ),
            'user_logout' => array(
                'pref' => 'rewrite_user_logout',
                'to'   => array('page' => 'main', 'action' => 'logout'),
            ),
            'user_register' => array(
                'pref' => 'rewrite_user_register',
                'to'   => array('page' => 'register', 'action' => 'register'),
            ),
            'user_activate' => array(
                'pref'   => 'rewrite_user_activate',
                'to'     => array('page' => 'register', 'action' => 'validate'),
                'params' => array(
                    'id'   => array('re' => '([0-9]+)'),
                    'code' => array('re' => '(.*?)'),
                ),
            ),
            'user_activate_alert' => array(
                'pref'   => 'rewrite_user_activate_alert',
                'to'     => array('page' => 'user', 'action' => 'activate_alert'),
                'params' => array(
                    'id'     => array('re' => '([0-9]+)'),
                    'secret' => array('re' => '([a-zA-Z0-9]+)'),
                    'email'  => array('re' => '(.+)', 'enc' => true),
                ),
                'order'  => array('email', 'secret', 'id'),
                'tail'   => '$',
            ),
            'user_profile' => array(
                'pref' => 'rewrite_user_profile',
                'to'   => array('page' => 'user', 'action' => 'profile'),
            ),
            'user_pub_profile_id_paged' => array(
                'pref'   => 'rewrite_user_profile',
                'to'     => array('page' => 'user', 'action' => 'pub_profile'),
                'params' => array(
                    'id'    => array('re' => '([0-9]+)'),
                    'iPage' => array('re' => '([0-9]+)'),
                ),
            ),
            'user_pub_profile_id' => array(
                'pref'   => 'rewrite_user_profile',
                'to'     => array('page' => 'user', 'action' => 'pub_profile'),
                'params' => array('id' => array('re' => '([0-9]+)')),
            ),
            'user_pub_profile_paged' => array(
                'pref'   => 'rewrite_user_profile',
                'to'     => array('page' => 'user', 'action' => 'pub_profile'),
                'params' => array(
                    'username' => array('re' => '([^/]+)'),
                    'iPage'    => array('re' => '([0-9]+)'),
                ),
            ),
            'user_pub_profile' => array(
                'pref'   => 'rewrite_user_profile',
                'to'     => array('page' => 'user', 'action' => 'pub_profile'),
                'params' => array('username' => array('re' => '([^/]+)')),
            ),
            'user_items' => array(
                'pref'   => 'rewrite_user_items',
                'to'     => array('page' => 'user', 'action' => 'items'),
                'params' => array(
                    'iPage'    => array('query' => true, 'enc' => true),
                    'itemType' => array('query' => true, 'enc' => true),
                ),
            ),
            'user_alerts' => array(
                'pref' => 'rewrite_user_alerts',
                'to'   => array('page' => 'user', 'action' => 'alerts'),
            ),
            'messages' => array(
                'pref' => 'rewrite_messages',
                'to'   => array('page' => 'messages'),
            ),
            'messages_thread' => array(
                'pref'   => 'rewrite_messages_thread',
                'to'     => array('page' => 'messages'),
                'params' => array('id' => array('re' => '([0-9]+)')),
            ),
            'user_recover' => array(
                'pref' => 'rewrite_user_recover',
                'to'   => array('page' => 'login', 'action' => 'recover'),
            ),
            'user_forgot' => array(
                'pref'   => 'rewrite_user_forgot',
                'to'     => array('page' => 'login', 'action' => 'forgot'),
                'params' => array(
                    'userId' => array('re' => '([0-9]+)'),
                    'code'   => array('re' => '(.*)'),
                ),
            ),
            'user_change_password' => array(
                'pref' => 'rewrite_user_change_password',
                'to'   => array('page' => 'user', 'action' => 'change_password'),
            ),
            'user_change_email' => array(
                'pref' => 'rewrite_user_change_email',
                'to'   => array('page' => 'user', 'action' => 'change_email'),
            ),
            'user_change_username' => array(
                'pref' => 'rewrite_user_change_username',
                'to'   => array('page' => 'user', 'action' => 'change_username'),
            ),
            'user_change_email_confirm' => array(
                'pref'   => 'rewrite_user_change_email_confirm',
                'to'     => array('page' => 'user', 'action' => 'change_email_confirm'),
                'params' => array(
                    'userId' => array('re' => '([0-9]+)'),
                    'code'   => array('re' => '(.*?)'),
                ),
            ),
            'user_resend_activation' => array(
                'to'     => array('page' => 'login', 'action' => 'resend'),
                'params' => array('id' => array(), 'email' => array()),
                'rule'   => false,
            ),
            'user_unsub_alert' => array(
                'to'     => array('page' => 'user', 'action' => 'unsub_alert'),
                'params' => array(
                    'email'  => array('enc' => true),
                    'secret' => array(),
                    'id'     => array(),
                ),
                'rule'   => false,
            ),
            'user_export' => array(
                'to'     => array('page' => 'user', 'action' => 'export'),
                'params' => array(
                    'id'     => array(),
                    'secret' => array('enc' => 'raw'),
                ),
                'rule'   => false,
            ),
            'user_delete' => array(
                'to'   => array('page' => 'user', 'action' => 'delete'),
                'rule' => false,
            ),
            'user_addresses' => array(
                'path' => 'user/addresses',
                'to'   => array('page' => 'user', 'action' => 'addresses'),
            ),
            'user_api_access' => array(
                'to'   => array('page' => 'user', 'action' => 'api_access'),
                'rule' => false,
            ),
            // Billing's three navigable pages, specific first: the buy path nests
            // under the wallet's by default. Both patterns are end-anchored, which
            // already keeps them apart, but the order is what stays correct if an
            // admin renames one into something that does overlap. The gateway
            // callback keeps its query form -- gateways hold that URL on their side.
            'billing_buy' => array(
                'pref' => 'rewrite_billing_buy',
                'to'   => array('page' => 'billing', 'action' => 'buy'),
            ),
            'billing_orders' => array(
                'pref' => 'rewrite_billing_orders',
                'to'   => array('page' => 'billing', 'action' => 'orders'),
            ),
            'billing_wallet' => array(
                'pref' => 'rewrite_billing_wallet',
                'to'   => array('page' => 'billing'),
            ),
            'billing_receipt' => array(
                'to'     => array('page' => 'billing', 'action' => 'receipt'),
                'params' => array('id' => array()),
                'rule'   => false,
            ),
            'billing_document' => array(
                'to'     => array('page' => 'billing', 'action' => 'document'),
                'params' => array('id' => array()),
                'rule'   => false,
            ),
            'billing_return' => array(
                'to'     => array('page' => 'billing', 'action' => 'return'),
                'params' => array('id' => array()),
                'rule'   => false,
            ),
            'billing_guest_order' => array(
                'to'     => array('page' => 'billing', 'action' => 'guest_order'),
                'params' => array('id' => array(), 'key' => array('enc' => 'raw')),
                'rule'   => false,
            ),
            'billing_guest_document' => array(
                'to'     => array('page' => 'billing', 'action' => 'guest_document'),
                'params' => array('id' => array(), 'key' => array('enc' => 'raw')),
                'rule'   => false,
            ),
            'billing_guest_checkout' => array(
                'to'   => array('page' => 'billing', 'action' => 'guest_checkout'),
                'rule' => false,
            ),
            'billing_guest_account' => array(
                'to'   => array('page' => 'billing', 'action' => 'guest_account'),
                'rule' => false,
            ),
            'billing_guest_claim' => array(
                'to'     => array('page' => 'billing', 'action' => 'guest_claim'),
                'params' => array('t' => array('enc' => 'raw')),
                'rule'   => false,
            ),
            'billing_account_upgrade' => array(
                'to'     => array('page' => 'billing', 'action' => 'account_upgrade'),
                'params' => array('feature' => array('enc' => 'raw')),
                'rule'   => false,
            ),
            'billing_publish' => array(
                'to'     => array('page' => 'billing', 'action' => 'publish'),
                'params' => array('itemId' => array()),
                'rule'   => false,
            ),
            'billing_upgrade' => array(
                'to'     => array('page' => 'billing', 'action' => 'upgrade'),
                'params' => array(
                    'itemId'  => array(),
                    'feature' => array('enc' => 'raw'),
                ),
                'rule'   => false,
            ),
            'admin_item_edit' => array(
                'to'     => array('page' => 'items', 'action' => 'item_edit'),
                'params' => array('id' => array()),
                'base'   => 'admin',
                'rule'   => false,
            ),
            'admin_forgot' => array(
                'to'     => array('page' => 'login', 'action' => 'forgot'),
                'params' => array('adminId' => array(), 'code' => array()),
                'base'   => 'admin',
                'rule'   => false,
            ),
        );
    }

    /**
     * The three permalink structures an admin can rewrite, declared once.
     *
     * Each is a small template stored in a preference. Both directions read this:
     * the pattern that matches an incoming URL is compiled from it, and the link a
     * theme prints is the same template with values filled in.
     *
     * tokens    placeholder => what it means. `re` is the pattern that captures it
     *           (omit it for a placeholder that only exists when building a link);
     *           `param` names the request parameter that capture becomes.
     * variants  one entry per rule the structure produces, in the order they are
     *           tried. `suffix` appends a pattern whose capture becomes `suffixParam`.
     * order     request parameters the structure fills, most specific first: the
     *           first placeholder present in the structure is the one that is used.
     * strip     characters removed from a built link.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function templates(): array
    {
        return array(
            'item' => array(
                'pref'   => 'rewrite_item_url',
                'to'     => array('page' => 'item'),
                'tokens' => array(
                    '{ITEM_ID}'    => array('re' => '([0-9]+)', 'param' => 'id'),
                    '{ITEM_TITLE}' => array('re' => '.*'),
                    '{ITEM_CITY}'  => array('re' => '.*'),
                    '{CATEGORIES}' => array('re' => '.*'),
                ),
                'order'  => array('id'),
                'strip'  => '?',
                'variants' => array(
                    // A query string is cut off before the rules run, so neither
                    // comments-page rule can ever match. They are kept because the
                    // parameter still arrives as the ordinary GET one it is, and
                    // removing a published rule is not worth the nothing it buys.
                    array('suffix' => '\\?comments-page=([0-9al]*)',
                        'suffixParam' => 'comments-page', 'tail' => '$'),
                    array('tail' => '$'),
                ),
            ),
            'page' => array(
                'pref'   => 'rewrite_page_url',
                'to'     => array('page' => 'page'),
                'tokens' => array(
                    '{PAGE_ID}'    => array('re' => '([0-9]+)', 'param' => 'id'),
                    '{PAGE_SLUG}'  => array('re' => '([\p{L}\p{N}_\-,]+)', 'param' => 'slug', 'enc' => true),
                    // Never an accepted keyword on the permalinks screen, still
                    // filled in when a structure happens to carry it.
                    '{PAGE_TITLE}' => array(),
                ),
                'order'  => array('id', 'slug'),
                'variants' => array(
                    array('tail' => '/?$'),
                ),
            ),
            'category' => array(
                'pref'   => 'rewrite_cat_url',
                'to'     => array('page' => 'search'),
                'tokens' => array(
                    '{CATEGORIES}'     => array('re' => '(.+)', 'param' => 'sCategory'),
                    '{CATEGORY_NAME}'  => array('re' => '([^/]+)', 'param' => 'sCategory'),
                    '{CATEGORY_ID}'    => array('re' => '([0-9]+)', 'param' => 'sCategory'),
                    // The older spelling, sanitised away on save and still built.
                    '{CATEGORY_SLUG}'  => array(),
                ),
                'order'  => array('sCategory'),
                'variants' => array(
                    array('suffix' => '/([0-9]+)', 'suffixParam' => 'iPage', 'tail' => '$'),
                    array('tail' => '/?$'),
                ),
            ),
        );
    }

    /**
     * Match patterns for one permalink structure, in the order they are tried.
     *
     * @param string $name Template name
     *
     * @return array<string,string> pattern => rewrite target
     */
    public static function templateRules(string $name): array
    {
        $templates = self::templates();
        if (!isset($templates[$name])) {
            return array();
        }
        $tpl       = $templates[$name];
        $structure = trim((string)osc_get_preference($tpl['pref']));
        // An empty structure is skipped for the same reason rules() skips an empty
        // path: it would compile to '^/?$' and answer the site's front page.
        if ($structure === '') {
            return array();
        }

        // Every placeholder occurrence, in the order it is written: where one sits in
        // the structure is what decides which capture group it becomes. A structure may
        // name the same placeholder twice, so occurrences are counted, not placeholders.
        $found = array();
        foreach ($tpl['tokens'] as $token => $spec) {
            if (!isset($spec['re'])) {
                continue;
            }
            $offset = 0;
            while (($at = stripos($structure, $token, $offset)) !== false) {
                $found[$at] = array($token, $spec);
                $offset     = $at + strlen($token);
            }
        }
        ksort($found);

        $body     = '';
        $cursor   = 0;
        $captures = array();
        $index    = 0;
        foreach ($found as $at => $entry) {
            list($token, $spec) = $entry;
            $body   .= substr($structure, $cursor, $at - $cursor) . $spec['re'];
            $cursor  = $at + strlen($token);
            if (strpos($spec['re'], '(') === 0) {
                $index++;
                // First occurrence wins: a structure naming a parameter twice is
                // answered by the one the reader sees first.
                if (isset($spec['param']) && !isset($captures[$spec['param']])) {
                    $captures[$spec['param']] = $index;
                }
            }
        }
        $body .= substr($structure, $cursor);

        $rules = array();
        foreach ($tpl['variants'] as $variant) {
            $pattern = '^' . $body . ($variant['suffix'] ?? '') . $variant['tail'];

            $query = $tpl['to'];
            foreach ($tpl['order'] as $param) {
                if (isset($captures[$param])) {
                    $query[$param] = '$' . $captures[$param];
                }
            }
            if (isset($variant['suffixParam'])) {
                $query[$variant['suffixParam']] = '$' . ($index + 1);
            }

            $rules[$pattern] = 'index.php?' . self::join($query);
        }

        return $rules;
    }

    /**
     * The slug path of a category and its ancestors, root first -- what {CATEGORIES}
     * stands for in a listing or category permalink.
     *
     * @param int|string $categoryId
     *
     * @return string
     */
    public static function categoryPath($categoryId): string
    {
        $branch = \Category::getInstance()->hierarchy($categoryId);
        $slugs  = array();
        for ($i = count($branch); $i > 0; $i--) {
            if (isset($branch[$i - 1]['s_slug'])) {
                $slugs[] = $branch[$i - 1]['s_slug'];
            }
        }

        return implode('/', $slugs);
    }

    /**
     * The URL of one permalink structure, filled in, in language $locale.
     *
     * @param string               $name   Template name
     * @param array<string,string> $values Placeholder name (no braces) => value
     * @param string|null          $locale a locale code; '' or null for the current language
     */
    public static function templateUrl(string $name, array $values, ?string $locale = null): string
    {
        return self::localizedUrl(self::expand($name, $values), $locale);
    }

    /**
     * $path, relative to the site root, as a URL in language $locale ('' or null: the current one).
     * The language is a path prefix, or `lang=` in the query when the path cannot carry one.
     */
    public static function localizedUrl(string $path, ?string $locale = null): string
    {
        $prefix = self::prefix($locale);
        if ($prefix === '') {
            return osc_base_url() . $path;
        }
        if (osc_rewrite_enabled() && ReservedSlugs::pathPrefixesSafe()) {
            return osc_base_url() . $prefix . '/' . $path;
        }

        return osc_base_url() . $path . (str_contains($path, '?') ? '&' : '?') . 'lang=' . $prefix;
    }

    /**
     * Fill one permalink structure in. Returns the path only, with no base URL and
     * no language prefix -- templateUrl() adds both.
     *
     * @param string               $name   Template name
     * @param array<string,string> $values Placeholder name (no braces) => value
     *
     * @return string
     */
    public static function expand(string $name, array $values): string
    {
        $templates = self::templates();
        if (!isset($templates[$name])) {
            return '';
        }
        $tpl  = $templates[$name];
        $path = (string)osc_get_preference($tpl['pref']);

        foreach ($tpl['tokens'] as $token => $spec) {
            $key = trim($token, '{}');
            if (!array_key_exists($key, $values)) {
                continue;
            }
            $value = (string)$values[$key];
            $path  = str_ireplace($token, empty($spec['enc']) ? $value : urlencode($value), $path);
        }

        return isset($tpl['strip']) ? str_replace($tpl['strip'], '', $path) : $path;
    }

    /**
     * Match patterns for every route that has one, in table order.
     *
     * A route whose path preference is empty is skipped: an empty path compiles to
     * '^/?$', which would answer the site's front page. That is reachable in
     * practice -- the table is rebuilt the moment new code is deployed, which can
     * be before the release's migration has seeded a newly added preference.
     *
     * @param string|null $group Only this block of the table, or all of it
     *
     * @return array<string,string> pattern => rewrite target
     */
    public static function rules(?string $group = null): array
    {
        $rules = array();
        foreach (self::all() as $route) {
            if (($route['rule'] ?? true) === false) {
                continue;
            }
            if ($group !== null && ($route['group'] ?? 'account') !== $group) {
                continue;
            }
            $path = self::path($route);
            if ($path === '') {
                continue;
            }

            $pattern  = '^' . $path;
            $captures = array();
            foreach (($route['params'] ?? array()) as $name => $spec) {
                if (!isset($spec['re'])) {
                    continue;
                }
                $pattern    .= ($spec['sep'] ?? '/') . $spec['re'];
                $captures[]  = $name;
            }
            $pattern .= $route['tail'] ?? '/?$';

            $query = $route['to'];
            foreach ($route['order'] ?? $captures as $name) {
                $query[$name] = '$' . (array_search($name, $captures, true) + 1);
            }

            $rules[$pattern] = 'index.php?' . self::join($query);
        }

        return $rules;
    }

    /**
     * The first path segment of a permalink structure, as written (placeholders included).
     *
     * @param string $name 'item', 'page' or 'category'
     */
    public static function firstSegment(string $name): string
    {
        $tpl = self::templates()[$name] ?? null;
        if ($tpl === null) {
            return '';
        }

        return explode('/', trim((string)osc_get_preference($tpl['pref']), '/'))[0];
    }

    /**
     * Every first path segment the site already answers: core routes, permalink structures that
     * start with fixed text, and plugin routes.
     *
     * @return string[] lowercase, without duplicates
     */
    public static function firstSegments(): array
    {
        $segments = array();
        foreach (self::all() as $route) {
            if (($route['base'] ?? '') === 'admin') {
                continue;
            }
            $segments[] = explode('/', self::path($route))[0];
        }
        foreach (array('item', 'page', 'category') as $name) {
            $first = self::firstSegment($name);
            if ($first !== '' && !str_contains($first, '{')) {
                $segments[] = $first;
            }
        }
        if (class_exists('Rewrite')) {
            foreach (\Rewrite::newInstance()->getRoutes() as $route) {
                if (preg_match('#^\^?([a-z0-9_.-]+)(?![a-z0-9_.-])#i', (string)($route['regexp'] ?? ''), $m)) {
                    $segments[] = $m[1];
                }
            }
        }

        return array_values(array_unique(array_filter(array_map('strtolower', $segments), static fn (string $s): bool => $s !== '')));
    }

    /**
     * A route's friendly path: its preference's value, or its fixed path.
     *
     * @param array<string,mixed> $route
     */
    private static function path(array $route): string
    {
        return trim(isset($route['pref']) ? (string)osc_get_preference($route['pref']) : (string)($route['path'] ?? ''), '/');
    }

    /**
     * Build a route's URL. Returns '' for a name the table does not hold.
     *
     * @param string              $name Route name
     * @param array<string,mixed> $args Values for the route's parameters
     *
     * @return string
     */
    public static function url(string $name, array $args = array()): string
    {
        $routes = self::all();
        if (!isset($routes[$name])) {
            return '';
        }
        $route  = $routes[$name];
        $admin  = ($route['base'] ?? 'web') === 'admin';
        $params = $route['params'] ?? array();
        // `lang` names the locale code of the page; without it the current language is used.
        $locale = $admin || ($route['localized'] ?? true) === false ? null : (string)($args['lang'] ?? '');

        $friendly = !$admin && (isset($route['pref']) || isset($route['path'])) && osc_rewrite_enabled();
        if ($friendly) {
            $path  = self::path($route);
            $query = array();
            foreach ($params as $key => $spec) {
                $value = (string)($args[$key] ?? '');
                if (!empty($spec['query'])) {
                    if ($value !== '') {
                        $query[$key] = self::encode($value, $spec);
                    }
                    continue;
                }
                if ($value === '' && empty($spec['keepEmpty'])) {
                    continue;
                }
                $path .= '/' . self::encode($value, $spec);
            }

            $path .= $query === array() ? '' : '?' . self::join($query);

            return $locale === null ? osc_base_url() . $path : self::localizedUrl($path, $locale);
        }

        $query = $route['to'];
        foreach ($route['order'] ?? array_keys($params) as $key) {
            $value = (string)($args[$key] ?? '');
            if ($value === '') {
                continue;
            }
            $query[$key] = self::encode($value, $params[$key]);
        }
        $prefix = $locale === null ? '' : self::prefix($locale);
        if ($prefix !== '') {
            $query['lang'] = $prefix;
        }

        return ($admin ? osc_admin_base_url(true) : osc_base_url(true)) . '?' . self::join($query);
    }

    /**
     * The URL prefix of $locale ('' or null: the current language); '' for the default language
     * or one with no prefix stored.
     */
    private static function prefix(?string $locale): string
    {
        $locale = $locale === null || $locale === '' ? (string)osc_current_user_locale() : $locale;
        // The default language and a site with no prefixes skip the map.
        if ($locale === osc_language() || in_array((string)osc_get_preference('language_prefixes'), array('', '{}', '[]'), true)) {
            return '';
        }

        return LanguagePrefixes::load()->prefixFor($locale) ?? '';
    }

    /**
     * @param string             $value
     * @param array<string,mixed> $spec
     *
     * @return string
     */
    private static function encode(string $value, array $spec): string
    {
        if (($spec['enc'] ?? false) === 'raw') {
            return rawurlencode($value);
        }

        return !empty($spec['enc']) ? urlencode($value) : $value;
    }

    /**
     * @param array<string,string> $query
     *
     * @return string
     */
    private static function join(array $query): string
    {
        $parts = array();
        foreach ($query as $k => $v) {
            $parts[] = $k . '=' . $v;
        }

        return implode('&', $parts);
    }
}
