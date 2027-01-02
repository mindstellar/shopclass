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

/**
 * Helper Users
 *
 * @package    Shopclass
 * @subpackage Helpers
 * @author     Shopclass
 */

/**
 * Whether signed-in users can message sellers on the site.
 *
 * @return bool
 */
function osc_messaging_enabled(): bool
{
    return osc_users_enabled() && osc_get_bool_preference('enabled_messaging');
}

/**
 * The link to a message thread.
 *
 * @param int $conversationId
 *
 * @return string
 */
function osc_messaging_thread_url(int $conversationId): string
{
    return osc_core_url('messages_thread', array('id' => $conversationId));
}

/**
 * The link to the signed-in user's inbox.
 *
 * @return string
 */
function osc_messaging_inbox_url(): string
{
    return osc_core_url('messages');
}

/**
 * Unread messages across the signed-in user's threads; 0 for a guest or while messaging is off.
 * Read once per request and user.
 *
 * @return int
 */
function osc_messaging_unread_count(): int
{
    static $counts = array();
    $userId = (int) osc_logged_user_id();
    if ($userId <= 0 || !osc_messaging_enabled()) {
        return 0;
    }

    return $counts[$userId] ??= \mindstellar\container\Container::root()
        ->get(\mindstellar\messaging\MessagingService::class)->unreadCount($userId);
}

/**
 * The signed-in user's link to their messages, with the unread count, for a theme's header.
 * '' while messaging is off, for a guest and for a shopper. The first link on a page loads
 * messages.js, which keeps the count current on every page.
 *
 * Markup: a.oe-msg-link[data-osc-messages-link] > (icon) span.oe-msg-label +
 * span.oe-badge.oe-unread[data-osc-unread], the badge hidden at 0.
 *
 * @param array{class?: string, icon?: string} $args class: extra classes on the link;
 *                                                   icon: the theme's icon HTML, printed as given
 *
 * @return string
 */
function osc_messaging_link(array $args = array()): string
{
    if (!osc_messaging_enabled() || !osc_is_web_user_logged_in() || osc_is_shopper()) {
        return '';
    }
    static $script = false;
    $unread = osc_messaging_unread_count();
    $label  = _m('Messages');
    $some   = _m('Messages, %d unread');
    $class  = trim('oe-msg-link ' . (string) ($args['class'] ?? ''));

    $tail   = '';
    if (!$script) {
        $script = true;
        $tail   = '<script src="' . osc_esc_html(osc_asset_url_versioned(osc_assets_url('osclass/messages.js'))) . '" defer></script>';
    }

    return '<a class="' . osc_esc_html($class) . '" href="' . osc_esc_html(osc_messaging_inbox_url()) . '"'
        . ' aria-label="' . osc_esc_html($unread > 0 ? sprintf($some, $unread) : $label) . '"'
        . ' data-osc-messages-link data-label="' . osc_esc_html($label) . '" data-label-unread="' . osc_esc_html($some) . '"'
        . ' data-check-url="' . osc_esc_html(osc_base_url(true) . '?page=ajax&action=messages_check') . '"'
        . ' data-live-url="' . osc_esc_html(osc_messaging_live_url()) . '"'
        . (osc_get_osclass_location() === 'messages' ? ' aria-current="page"' : '') . '>'
        . (string) ($args['icon'] ?? '')
        . '<span class="oe-msg-label">' . osc_esc_html($label) . '</span>'
        . '<span class="oe-badge oe-unread" data-osc-unread' . ($unread > 0 ? '' : ' hidden') . '>' . $unread . '</span>'
        . '</a>' . $tail;
}

/**
 * The URL a signed-in user's page subscribes to for live message notes, or '' when live delivery
 * is off, messaging is off or nobody is signed in.
 *
 * @return string
 */
function osc_messaging_live_url(): string
{
    $userId = (int) osc_logged_user_id();
    if ($userId <= 0 || !osc_messaging_enabled()) {
        return '';
    }

    return \mindstellar\container\Container::root()
        ->get(\mindstellar\live\LivePublisher::class)->subscribeUrl(\mindstellar\live\LiveChannel::forUser($userId)) ?? '';
}

/**
 * Whether browser notifications for new messages are on: the switch, messaging, and a site
 * address browsers accept for push (https://, or localhost while testing).
 *
 * @return bool
 */
function osc_push_enabled(): bool
{
    if (!osc_get_bool_preference('enabled_push') || !osc_messaging_enabled()) {
        return false;
    }
    return \mindstellar\push\WebPushSender::secureSite((string) osc_base_url());
}

/**
 * The site's push key (base64url) for the browser to subscribe with; '' while push is off.
 *
 * @return string
 */
function osc_push_public_key(): string
{
    if (!osc_push_enabled()) {
        return '';
    }
    try {
        return \mindstellar\container\Container::root()->get(\mindstellar\push\Vapid::class)->publicKey();
    } catch (\Throwable $e) {
        return '';
    }
}

/*
 * "Messages" on the account menu, with the unread count while there is one; a shopper does not
 * get it. Plugins::addHook() because this file loads before hPlugins.php.
 */
Plugins::addHook('user_menu_filter', static function ($options) {
    $options = is_array($options) ? $options : array();
    if (!osc_messaging_enabled() || osc_logged_user_id() <= 0 || osc_is_shopper()) {
        return $options;
    }
    $unread    = osc_messaging_unread_count();
    $options[] = array(
        'name'     => $unread > 0 ? sprintf(_m('Messages (%d)'), $unread) : _m('Messages'),
        'url'      => osc_messaging_inbox_url(),
        'class'    => 'opt_messages',
        'order'    => 20,
        'icon'     => 'message',
        'audience' => 'seller',
    );

    return $options;
});

/**
 * Gets a specific field from current user
 *
 * @param string $field
 * @param string $locale
 *
 * @return mixed
 */
function osc_user_field($field, $locale = '')
{
    if (View::getInstance()->_exists('users')) {
        $user = View::getInstance()->_current('users');
    } else {
        $user = View::getInstance()->_get('user');
    }

    return osc_field($user, $field, $locale);
}

/**
 * Gets user array from view
 *
 * @return array<string,mixed>|string Empty string when there is no current user
 */
function osc_user()
{
    if (View::getInstance()->_exists('users')) {
        $user = View::getInstance()->_current('users');
    } else {
        $user = View::getInstance()->_get('user');
    }

    return $user;
}

/**
 * Gets true if user is logged in web
 *
 * @return boolean
 */
function osc_is_web_user_logged_in()
{
    $user = osc_resolve_web_user();
    if (isset($user['b_enabled'], $user['b_active']) && $user['b_enabled'] == 1 && $user['b_active'] == 1) {
        // Expose the identity through the historical Session::_get('userId') readers, but
        // request-scoped only — no physical session is written, so the visitor stays
        // session-free and cacheable. Identity persists across requests via the signed cookie.
        osc_web_user_apply_identity($user);

        return true;
    }

    return false;
}

/**
 * Resolve the current front-end user for this request, or null.
 *
 * Preference order: the request cache, then the signed identity cookie (the primary,
 * session-free source), then — transitionally — a physical session left behind by a login
 * that predates the cookie mechanism. The resolved row is cached in the View for the rest
 * of the request. Read-only: never starts a session for an anonymous, cookieless visitor.
 *
 * @return array|null
 */
function osc_resolve_web_user()
{
    if (View::getInstance()->_exists('_loggedUser')) {
        return View::getInstance()->_get('_loggedUser');
    }

    $cookieId     = Cookie::getInstance()->get_value('oc_userId');
    $cookieSecret = Cookie::getInstance()->get_value('oc_userSecret');
    if ($cookieId != '' && $cookieSecret != '') {
        $candidate = User::getInstance()->findByPrimaryKey((int) $cookieId);
        if (isset($candidate['pk_i_id'])
            && \mindstellar\security\RememberMe::verify(
                'web',
                $cookieId,
                $cookieSecret,
                $candidate['s_password'],
                \mindstellar\auth\AuthStamp::of($candidate)
            )
        ) {
            View::getInstance()->_exportVariableToView('_loggedUser', $candidate);

            return $candidate;
        }
    }

    // Transitional: honour identity still held in a physical session from before the cookie
    // mechanism shipped, so upgrading does not log anyone out. Signing out of all devices ends it.
    $sessionId = Session::getInstance()->_get('userId');
    if ($sessionId != '') {
        $candidate = User::getInstance()->findByPrimaryKey($sessionId);
        if (isset($candidate['pk_i_id']) && \mindstellar\auth\AuthStamp::of($candidate) === 0) {
            View::getInstance()->_exportVariableToView('_loggedUser', $candidate);

            return $candidate;
        }
    }

    return null;
}

/**
 * Populate the request-scoped identity for the given user.
 *
 * Uses Session::_setEphemeral so the historical Session::_get('userId'|'userName'|...)
 * readers keep working without a physical session being started or written.
 *
 * @param array $user
 *
 * @return void
 */
function osc_web_user_apply_identity($user)
{
    $session = Session::getInstance();
    $session->_setEphemeral('userId', $user['pk_i_id']);
    $session->_setEphemeral('userName', $user['s_name']);
    $session->_setEphemeral('userEmail', $user['s_email']);
    $session->_setEphemeral('userPhone', $user['s_phone_mobile'] ?: $user['s_phone_land']);
    View::getInstance()->_exportVariableToView('_loggedUser', $user);
}

/**
 * Log a front-end user in by issuing the signed identity cookie.
 *
 * Every login (remember or not) goes through here, so identity lives in an HMAC-signed
 * cookie ({@see \mindstellar\security\RememberMe}) rather than the session — logged-in
 * requests need no server session, enabling reverse-proxy caching and multi-server
 * deployment without sticky sessions. "Remember me" only controls the cookie lifetime
 * (persistent vs browser-session); the signed token binds the account's password hash, so
 * a password change still invalidates every outstanding cookie.
 *
 * @param array $user     the authenticated user row (needs pk_i_id, s_password, s_name, …)
 * @param bool  $remember persist across browser restarts when true
 *
 * @return void
 */
function osc_web_user_login($user, $remember = false)
{
    $cookie = Cookie::getInstance();
    if ($remember) {
        // Persistent: the cookie and its signed token both last a year.
        $tokenTtl = osc_time_cookie();
        $cookie->set_expires($tokenTtl);
    } else {
        // Browser-session cookie (dropped when the browser closes). The signed token
        // also carries a short absolute TTL so a stolen non-remember cookie value can
        // only be replayed for a brief window rather than a year. Filterable for sites
        // that want longer-lived non-persistent logins.
        $tokenTtl = (int)osc_apply_filter('non_remember_login_ttl', 2 * 3600);
        $cookie->set_expires(0);
    }
    $cookie->push('oc_userId', $user['pk_i_id']);
    $cookie->push('oc_userSecret', \mindstellar\security\RememberMe::issue(
        'web',
        $user['pk_i_id'],
        $user['s_password'],
        $tokenTtl,
        \mindstellar\auth\AuthStamp::of($user)
    ));
    $cookie->set();

    // Make the identity live for the remainder of this request without a session.
    osc_web_user_apply_identity($user);
}

/**
 * Resolve front-end identity early in the bootstrap so the historical
 * Session::_get('userId') readers see a cookie-authenticated user even before any
 * osc_is_web_user_logged_in() call. No-op — and no session, no DB query — for an
 * anonymous, cookieless visitor, which keeps such requests cacheable.
 *
 * @return void
 */
function osc_run_web_user_identity()
{
    if (View::getInstance()->_exists('_loggedUser')) {
        return;
    }
    // A physical session already carrying identity (transitional pre-upgrade login)
    // already satisfies the readers — leave it alone.
    if (Session::getInstance()->_get('userId') != '') {
        return;
    }
    if (Cookie::getInstance()->get_value('oc_userId') == '') {
        return;
    }
    osc_is_web_user_logged_in();
}

/**
 * Gets logged user id
 *
 * @return int
 */
function osc_logged_user_id()
{
    return (int)Session::getInstance()->_get('userId');
}

/**
 * Gets logged user mail
 *
 * @return string
 */
function osc_logged_user_email()
{
    return (string)Session::getInstance()->_get('userEmail');
}

/**
 * Gets logged user name
 *
 * @return string
 */
function osc_logged_user_name()
{
    return (string)Session::getInstance()->_get('userName');
}

/**
 * Gets logged user phone
 *
 * @return string
 */
function osc_logged_user_phone()
{
    return (string)Session::getInstance()->_get('userPhone');
}

/**
 * Gets user's profile url
 *
 * @param int|null $id Defaults to the current user
 *
 * @return string Empty string when no user id is known, and always in shop mode, which has no
 *                public profile. Themes must check for '' before printing a link.
 */
function osc_user_public_profile_url($id = null)
{
    if (osc_is_shop_mode()) {
        return '';
    }
    if ($id == null) {
        $id = osc_user_id();
    }
    if ($id != '') {
        if (osc_rewrite_enabled()) {
            $user = User::getInstance()->findByPrimaryKey($id);
            $path = osc_core_url('user_pub_profile', array('username' => $user['s_username']));
        } else {
            $path = osc_core_url('user_pub_profile_id', array('id' => (int)$id));
        }
    } else {
        $path = '';
    }

    return $path;
}

/**
 * Gets current items page from public profile
 *
 * @param int|string $page
 * @param int|string|bool $itemsPerPage
 *
 * @return string Empty string in shop mode, which has no public profile.
 */
function osc_user_list_items_pub_profile_url($page = '', $itemsPerPage = false)
{
    $path = osc_user_public_profile_url();
    if ($path === '') {
        return '';
    }

    // On a friendly-URL install the query string is stripped before routing, so a
    // ?iPage= page number never reaches the controller. Carry the page as a path
    // segment instead (matched by the paginated profile rewrite rule).
    if (osc_rewrite_enabled() && $page) {
        $path = rtrim($path, '/') . '/' . $page;
        if ($itemsPerPage) {
            $path .= '?itemsPerPage=' . $itemsPerPage;
        }

        return $path;
    }

    // Without friendly URLs the profile address already has a query string.
    $glue = str_contains($path, '?') ? '&' : '?';
    if ($itemsPerPage) {
        $path .= $glue . 'itemsPerPage=' . $itemsPerPage;
        $glue  = '&';
    }
    if ($page) {
        $path .= $glue . 'iPage=' . $page;
    }

    return $path;
}

/**
 * Gets true if admin user is logged in
 *
 * @return boolean
 */
function osc_is_admin_user_logged_in()
{
    if (Session::getInstance()->_get('adminId') != '') {
        $admin = Admin::getInstance()->findByPrimaryKey(Session::getInstance()->_get('adminId'));
        // A session from before the admin signed out of all devices no longer counts.
        if (isset($admin['pk_i_id'])
            && (int) Session::getInstance()->_get('adminStamp') === \mindstellar\auth\AuthStamp::of($admin)
        ) {
            return true;
        }

        return false;
    }

    //can already be a logged user or not, we'll take a look into the cookie
    if (Cookie::getInstance()->get_value('oc_adminId') != ''
        && Cookie::getInstance()->get_value('oc_adminSecret') != ''
    ) {
        $adminId = Cookie::getInstance()->get_value('oc_adminId');
        $admin   = Admin::getInstance()->findByPrimaryKey($adminId);
        if (isset($admin['pk_i_id'])
            && \mindstellar\security\RememberMe::verify(
                'admin',
                $adminId,
                Cookie::getInstance()->get_value('oc_adminSecret'),
                \mindstellar\security\AdminTwoFactor::rememberBinding($admin),
                \mindstellar\auth\AuthStamp::of($admin)
            )
        ) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            Session::getInstance()->_set('adminId', $admin['pk_i_id']);
            Session::getInstance()->_set('adminUserName', $admin['s_username']);
            Session::getInstance()->_set('adminName', $admin['s_name']);
            Session::getInstance()->_set('adminEmail', $admin['s_email']);
            Session::getInstance()->_set('adminStamp', \mindstellar\auth\AuthStamp::of($admin));
            Session::getInstance()->_set('adminLocale', Cookie::getInstance()->get_value('oc_adminLocale'));

            return true;
        }

        return false;
    }

    return false;
}

/**
 * Whether a signed-in admin is browsing the site, for display and preview only: it grants no
 * admin power, and permission checks must use osc_is_admin_user_logged_in() instead.
 *
 * On a page request it is the admin session; on an API call from the site's own pages it is the
 * signed admin-browsing cookie set at admin sign-in.
 *
 * @return bool
 */
function osc_admin_is_browsing(): bool
{
    if (function_exists('osc_is_api_request') && osc_is_api_request()) {
        return \mindstellar\auth\AdminBrowsing::verified();
    }

    return (bool) osc_is_admin_user_logged_in();
}

/**
 * True for a shopper: a signed-in user, with no admin session, on a site in shop mode.
 *
 * A shopper buys and never sells, so the account hides the seller pages: listings, public
 * profile, credits and API access. Alerts show only the products the shopper follows. Admins see everything; classifieds mode is untouched.
 *
 * @return bool
 */
function osc_is_shopper(): bool
{
    return osc_is_shop_mode()
        && osc_is_web_user_logged_in()
        && !osc_is_admin_user_logged_in();
}

/**
 * Gets logged admin id
 *
 * @return int
 */
function osc_logged_admin_id()
{
    return (int)Session::getInstance()->_get('adminId');
}

/**
 * Gets logged admin username
 *
 * @return string
 */
function osc_logged_admin_username()
{
    return (string)Session::getInstance()->_get('adminUserName');
}

/**
 * Gets logged admin name
 *
 * @return string
 */
function osc_logged_admin_name()
{
    return (string)Session::getInstance()->_get('adminName');
}

/**
 * Gets logged admin email
 *
 * @return string
 */
function osc_logged_admin_email()
{
    return (string)Session::getInstance()->_get('adminEmail');
}

/**
 * Gets name of current user
 *
 * @return string
 */
function osc_user_name()
{
    return (string)osc_user_field('s_name');
}

/**
 * Gets email of current user
 *
 * @return string
 */
function osc_user_email()
{
    return (string)osc_user_field('s_email');
}

/**
 * Gets username of current user
 *
 * @return string
 */
function osc_user_username()
{
    return (string)osc_user_field('s_username');
}

/**
 * Gets registration date of current user
 *
 * @return string
 */
function osc_user_regdate()
{
    return (string)osc_user_field('dt_reg_date');
}

/**
 * Gets id of current user
 *
 * @return int
 */
function osc_user_id()
{
    return (int)osc_user_field('pk_i_id');
}

/**
 * Gets last access date
 *
 * @return string
 */
function osc_user_access_date()
{
    return (string)osc_user_field('dt_access_date');
}

/**
 * Gets last access ip
 *
 * @return string
 */
function osc_user_access_ip()
{
    return (string)osc_user_field('s_access_ip');
}

/**
 * Gets website of current user
 *
 * @return string
 */
function osc_user_website()
{
    return (string)osc_user_field('s_website');
}

/**
 * Gets description/information of current user
 *
 * @param string $locale
 *
 * @return string
 */
function osc_user_info($locale = '')
{
    $userId = osc_user_id();
    if ($locale == '') {
        $locale = osc_current_user_locale();
    }
    $info = osc_user_field('s_info', $locale);
    $info = osc_apply_filter('user_info', $info, $userId, $locale);
    if ($info == '') {
        $info = osc_user_field('s_info', osc_language());
        $info = osc_apply_filter('user_info', $info, $userId, osc_language());
        if ($info == '') {
            $aLocales = osc_get_locales();
            foreach ($aLocales as $locale2) {
                $info = osc_user_field('s_info', $locale2['pk_c_code']);
                $info = osc_apply_filter('user_info', $info, $userId, $locale2['pk_c_code']);
                if ($info != '') {
                    break;
                }
            }
        }
    }

    return (string)$info;
}

/**
 * Gets phone of current user
 *
 * @return string
 */
function osc_user_phone_land()
{
    return (string)osc_user_field('s_phone_land');
}

/**
 * Gets cell phone of current user
 *
 * @return string
 */
function osc_user_phone_mobile()
{
    return (string)osc_user_field('s_phone_mobile');
}

/**
 * Gets phone_land if exist, else if exist return phone_mobile,
 * else return string blank
 *
 * @return string
 */
function osc_user_phone()
{
    if (osc_user_field('s_phone_land') != '') {
        return osc_user_field('s_phone_land');
    }

    if (osc_user_field('s_phone_mobile') != '') {
        return osc_user_field('s_phone_mobile');
    }

    return '';
}

/**
 * Gets country of current user
 *
 * @return string
 */
function osc_user_country()
{
    return (string)osc_user_field('s_country');
}

/**
 * Gets region of current user
 *
 * @return string
 */
function osc_user_region()
{
    return (string)osc_user_field('s_region');
}

/**
 * Gets region id of current user
 *
 * @return string
 */
function osc_user_region_id()
{
    return (string)osc_user_field('fk_i_region_id');
}

/**
 * Gets city of current user
 *
 * @return string
 */
function osc_user_city()
{
    return (string)osc_user_field('s_city');
}

/**
 * Gets city id of current user
 *
 * @return string
 */
function osc_user_city_id()
{
    return (string)osc_user_field('fk_i_city_id');
}

/**
 * Gets city area of current user
 *
 * @return string
 */
function osc_user_city_area()
{
    return (string)osc_user_field('s_city_area');
}

/**
 * Gets city area id of current user
 *
 * @return string
 */
function osc_user_city_area_id()
{
    return (string)osc_user_field('fk_i_city_area_id');
}

/**
 * Gets address of current user
 *
 * @return string
 */
function osc_user_address()
{
    return (string)osc_user_field('s_address');
}

/**
 * Gets postal zip of current user
 *
 * @return string
 */
function osc_user_zip()
{
    return (string)osc_user_field('s_zip');
}

/**
 * Gets latitude of current user
 *
 * @return float
 */
function osc_user_latitude()
{
    return (float)osc_user_field('d_coord_lat');
}

/**
 * Gets longitude of current user
 *
 * @return float
 */
function osc_user_longitude()
{
    return (float)osc_user_field('d_coord_long');
}

/**
 * Gets type (company/user) of current user
 *
 * @return bool
 */
function osc_user_is_company()
{
    return (bool)osc_user_field('b_company');
}

/**
 * Gets number of items validated of current user
 *
 * @return int
 */
function osc_user_items_validated()
{
    return (int)osc_user_field('i_items');
}

/**
 * Gets number of comments validated of current user
 *
 * @return int|string
 */
function osc_user_comments_validated()
{
    return osc_user_field('i_comments');
}

/**
 * Gets number of users
 *
 * @param string $condition 'active', 'enabled', or empty for every user
 *
 * @return int
 */
function osc_total_users($condition = '')
{
    switch ($condition) {
        case 'active':
            return User::getInstance()->countUsers('b_active = 1');
        case 'enabled':
            return User::getInstance()->countUsers('b_enabled = 1');
        default:
            return User::getInstance()->countUsers();
    }
}

/////////////
// ALERTS  //
/////////////

/**
 * Gets a specific field from current alert
 *
 * @param string $field
 *
 * @return mixed
 */
function osc_alert_field($field)
{
    return osc_field(View::getInstance()->_current('alerts'), $field, '');
}

/**
 * Gets next alert if there is, else return null
 *
 * @return bool False once the loop is exhausted
 */
function osc_has_alerts()
{
    $result = View::getInstance()->_next('alerts');
    $alert  = osc_alert();
    $items  = isset($alert['items']) ? $alert['items'] : array();
    // A product alert shows its own listing while that is live.
    $product = is_array($alert) ? \mindstellar\search\AlertEnvelope::productOf((string) ($alert['s_search'] ?? '')) : null;
    if ($items === array() && $product !== null) {
        $item  = Item::getInstance()->findByPrimaryKey($product['listing']);
        $items = is_array($item) && $item !== array() && \mindstellar\listing\ListingStatus::isLive($item) ? array($item) : array();
    }
    View::getInstance()->_exportVariableToView('items', $items);

    return $result;
}

/**
 * Gets number of alerts in array alerts
 *
 * @return int
 */
function osc_count_alerts()
{
    return (int)View::getInstance()->_count('alerts');
}

/**
 * Gets current alert fomr view
 *
 * @return array<string,mixed>|string Empty string when there is none
 */
function osc_alert()
{
    return View::getInstance()->_current('alerts');
}

/**
 * Gets search field of current alert.
 *
 * For an alert stored as search values, a JSON object with the fields the old stored
 * format had (sPattern, aCategories, city_areas, cities, regions, countries, price_min,
 * price_max) plus `params`, the stored values; for a held alert, the same fields empty
 * plus `held`, the reason. The raw column stays readable through osc_alert_field('s_search').
 *
 * @return string
 */
function osc_alert_search()
{
    $search = (string)osc_alert_field('s_search');
    $params = \mindstellar\search\AlertEnvelope::validate($search);
    if ($params === null) {
        $held = \mindstellar\search\AlertEnvelope::heldReason($search);
        if ($held === null) {
            return $search;
        }
        // A held alert has no search: the display keys empty, plus the reason.
        $display         = \mindstellar\search\AlertEnvelope::legacyFields(array());
        $display['held'] = $held;

        return (string)json_encode($display, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $display           = \mindstellar\search\AlertEnvelope::legacyFields($params);
    $display['params'] = (object)$params;

    return (string)json_encode($display, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/**
 * Gets secret of current alert
 *
 * @return string
 */
function osc_alert_secret()
{
    return (string)osc_alert_field('s_secret');
}

/**
 * Gets id of current alert
 *
 * @return string
 */
function osc_alert_id()
{
    return (string)osc_alert_field('pk_i_id');
}

/**
 * Gets aate of current alert
 *
 * @return string
 */
function osc_alert_date()
{
    return (string)osc_alert_field('dt_date');
}

/**
 * Gets unsub date of current alert
 *
 * @return string
 */
function osc_alert_unsub_date()
{
    return (string)osc_alert_field('dt_unsub_date');
}

/**
 * Gets type of current alert
 *
 * @return string
 */
function osc_alert_type()
{
    return (string)osc_alert_field('e_type');
}

/**
 * Gets active of current alert
 *
 * @return boolean
 */
function osc_alert_is_active()
{
    return (bool)osc_alert_field('b_active');
}

/**
 * What an alert searches for, as labelled parts: each entry is ['label', 'value'].
 * Empty for an alert on all listings. A paused alert (one the upgrade could not
 * keep) returns one 'held' entry. Defaults to the current alert in the loop.
 *
 * @param array<string,mixed>|null $alert an alert row
 *
 * @return array<string,array{label:string,value:string}>
 */
function osc_alert_criteria(?array $alert = null): array
{
    $search = $alert !== null ? ($alert['s_search'] ?? '') : osc_alert_field('s_search');
    $product = \mindstellar\search\AlertEnvelope::productOf((string) $search);
    if ($product !== null) {
        return _osc_product_alert_criteria($product);
    }
    $raw    = osc_get_raw_search((array) json_decode((string) $search, true));
    if (isset($raw['held'])) {
        return array('held' => array(
            'label' => _m('Paused'),
            'value' => _m('This alert could not be kept after an update. Save the search again.'),
        ));
    }

    $parts = array();
    if (!empty($raw['sPattern'])) {
        $parts['pattern'] = array('label' => _m('Keywords'), 'value' => (string) $raw['sPattern']);
    }
    $lists = array('aCategories' => _m('Category'));
    // Alerts older than the search-values format store locations as SQL.
    if (isset($raw['params'])) {
        $lists += array('city_areas' => _m('Neighbourhood'), 'cities' => _m('City'),
                        'regions' => _m('Region'), 'countries' => _m('Country'));
    }
    foreach ($lists as $key => $label) {
        if (!empty($raw[$key])) {
            $parts[$key] = array('label' => $label, 'value' => implode(', ', array_map('strval', (array) $raw[$key])));
        }
    }
    $min = !empty($raw['price_min']) ? (string) $raw['price_min'] : '';
    $max = !empty($raw['price_max']) ? (string) $raw['price_max'] : '';
    if ($min !== '' || $max !== '') {
        $parts['price'] = array('label' => _m('Price'), 'value' => $max === '' ? '≥ ' . $min
            : ($min === '' ? '≤ ' . $max : $min . ' – ' . $max));
    }
    if (!empty($raw['withPicture'])) {
        $parts['picture'] = array('label' => _m('Photos'), 'value' => _m('With photos only'));
    }
    if (!empty($raw['onlyPremium'])) {
        $parts['premium'] = array('label' => _m('Featured'), 'value' => _m('Featured listings only'));
    }

    return $parts;
}

/**
 * The labelled parts of a product alert: the listing, the variant when one is named, and the
 * price to go under for a price alert.
 *
 * @param array{below:?int,kind:string,listing:int,variant:?int} $product
 *
 * @return array<string,array{label:string,value:string}>
 * @internal
 */
function _osc_product_alert_criteria(array $product): array
{
    $item  = Item::getInstance()->findByPrimaryKey($product['listing']);
    $title = is_array($item) && isset($item['s_title']) && $item['s_title'] !== '' ? (string) $item['s_title'] : sprintf(_m('Listing #%d'), $product['listing']);
    $parts = array('product' => array(
        'label' => $product['kind'] === 'price' ? _m('Price drop') : _m('Back in stock'),
        'value' => $title,
    ));
    if ($product['variant'] !== null) {
        foreach (\mindstellar\listing\VariantStore::ofItem($product['listing']) as $row) {
            $options = (int) $row['pk_i_id'] === $product['variant'] && is_string($row['s_options']) ? json_decode($row['s_options'], true) : null;
            if (is_array($options) && $options !== array()) {
                $parts['variant'] = array('label' => _m('Option'), 'value' => implode(' / ', array_map('strval', $options)));
            }
        }
    }
    if ($product['below'] !== null) {
        $currency       = is_array($item) ? Currency::getInstance()->findByPrimaryKey($item['fk_c_currency_code'] ?? '') : false;
        $parts['below'] = array('label' => _m('Below'), 'value' => osc_format_price($product['below'], is_array($currency) ? (string) $currency['s_description'] : '', is_array($currency) ? (string) $currency['pk_c_code'] : null));
    }

    return $parts;
}

/**
 * One line naming what the current alert searches for, e.g. "bike · Cycling · Leeds".
 *
 * @return string
 */
function osc_alert_summary(): string
{
    $parts = osc_alert_criteria();
    if (isset($parts['held'])) {
        return $parts['held']['value'];
    }
    if (isset($parts['product'])) {
        return $parts['product']['label'] . ': ' . $parts['product']['value'];
    }
    unset($parts['picture'], $parts['premium']);
    $values = array_map(static fn ($p) => $p['value'], $parts);
    if (isset($parts['pattern'])) {
        $values['pattern'] = '"' . $parts['pattern']['value'] . '"';
    }
    if (isset($parts['price'])) {
        $values['price'] = $parts['price']['label'] . ': ' . $parts['price']['value'];
    }

    return $values !== array() ? implode(' · ', $values) : _m('All listings');
}

/**
 * Public URL of a user's avatar, or a bundled placeholder when they have none.
 *
 * Resolves the user's single 'user'-owned resource through the polymorphic
 * resource layer, so the URL reflects whichever storage adapter the avatar lives
 * on (local or remote). The main image is stored at the 'normal' variant (its
 * base file, no suffix) and a 'thumbnail' variant; pass 'normal' for the base
 * file or 'thumbnail' (the default) for the small one.
 *
 * @param int|null $userId  defaults to the logged-in web user
 * @param string   $variant 'normal' (base file), 'thumbnail', 'preview', 'original'
 *
 * @return string
 */
function osc_user_avatar_url(?int $userId = null, string $variant = 'thumbnail'): string
{
    if ($userId === null) {
        $userId = osc_logged_user_id();
    }
    $userId = (int)$userId;

    if ($userId > 0) {
        $resources = osc_get_resources('user', $userId);
        if (!empty($resources)) {
            return osc_get_resource_url($resources[0], $variant === 'normal' ? '' : $variant);
        }
    }

    return osc_base_url() . 'oc-includes/images/avatar-placeholder.svg';
}

/**
 * Whether a user has an uploaded avatar.
 *
 * @param int|null $userId defaults to the logged-in web user
 *
 * @return bool
 */
function osc_has_user_avatar(?int $userId = null): bool
{
    if ($userId === null) {
        $userId = osc_logged_user_id();
    }
    $userId = (int)$userId;

    return $userId > 0 && !empty(osc_get_resources('user', $userId));
}

/**
 * Gets next user in users array
 *
 * @return bool False once the loop is exhausted
 */
function osc_prepare_user_info()
{
    if (!View::getInstance()->_exists('users')) {
        View::getInstance()
            ->_exportVariableToView('users', array(User::getInstance()->findByPrimaryKey(osc_item_user_id())));
    }

    return View::getInstance()->_next('users');
}

/**
 * Rewinds the user loop, so osc_prepare_user_info() can be read again.
 *
 * That loop is one-shot: the second call returns false and every osc_user_*
 * helper then reads an empty row. Fine for the one caller that owns a page, and
 * a trap for everyone after it -- a theme that reads the seller in its listing
 * view leaves nothing for a plugin listening on item_detail, and neither side
 * can tell that is what happened. Reset after reading and the next caller gets
 * the row it expected.
 *
 * The counterpart to osc_reset_items() and osc_reset_resources(), which the
 * other loops have had all along.
 *
 * @return mixed The first user row, or an empty array when the loop is not set
 */
function osc_reset_users()
{
    return View::getInstance()->_reset('users');
}

/**
 * Seller pages a shopper is sent to the dashboard from, by page: the actions hidden, or the only
 * actions kept. A new seller page goes here, and its menu entry gets `'audience' => 'seller'`.
 */
const OSC_SHOPPER_PAGES = array(
    'user'    => array('hide' => array('items', 'api_access', 'api_access_post', 'pub_profile')),
    'billing' => array('keep' => array('orders', 'receipt', 'document', 'cancel', 'return')),
    'messages' => array('keep' => array()),
);

/**
 * Whether a page is a seller page a shopper does not get.
 *
 * @param string $page   the request's page, such as 'user'
 * @param string $action the request's action
 *
 * @return bool
 */
function osc_shopper_page_hidden(string $page, string $action): bool
{
    $rule = OSC_SHOPPER_PAGES[$page] ?? null;
    if ($rule === null) {
        return false;
    }
    if (isset($rule['keep'])) {
        return !in_array($action, $rule['keep'], true);
    }

    return in_array($action, $rule['hide'], true);
}

/** Seller entries in older account menus that do not specify an audience. */
const OSC_SHOPPER_HIDDEN_MENU = array(
    'opt_items',
    'opt_publicprofile',
    'opt_billing_wallet',
    'opt_billing_buy',
    'opt_api_access',
    'opt_messages',
);

/**
 * The account menu in shop mode: no public profile entry for anyone, and "Your orders" for every
 * signed-in user when no one else added it.
 *
 * @param mixed $options the user_menu_filter list
 *
 * @return mixed
 */
function osc_shopper_user_menu($options)
{
    if (!is_array($options) || !osc_is_shop_mode()) {
        return $options;
    }

    $shopper = osc_is_shopper();
    $options = array_values(array_filter($options, static function ($entry) use ($shopper): bool {
        if (!is_array($entry)) {
            return true;
        }
        $class = $entry['class'] ?? '';

        return $class !== 'opt_publicprofile'
            && (!$shopper || isset($entry['audience']) || !in_array($class, OSC_SHOPPER_HIDDEN_MENU, true));
    }));
    if (osc_is_web_user_logged_in() && osc_billing_enabled()
        && !in_array('opt_billing_orders', array_column($options, 'class'), true)
    ) {
        $options[] = array(
            'name'  => _m('Your orders'),
            'url'   => osc_billing_orders_url(),
            'class' => 'opt_billing_orders',
            'order' => 30,
            'icon'  => 'receipt',
        );
    }

    return $options;
}

/**
 * The account page with the user's saved delivery addresses.
 *
 * @return string
 */
function osc_user_addresses_url(): string
{
    return osc_core_url('user_addresses');
}

/**
 * Whether the account area offers the address book: in shop mode only, since only goods
 * orders are delivered.
 */
function osc_address_book_enabled(): bool
{
    return osc_is_shop_mode();
}

/**
 * The address format of every country the site offers, by country code: `fields` (in order),
 * `required`, `state` and `postcode` labels (translated; empty when the field is not asked),
 * `pattern` (null for none) and an `example` postcode.
 *
 * @return array<string,array{fields:list<string>,required:list<string>,state:string,postcode:string,pattern:?string,example:string}>
 *
 * @since 7.1.0
 */
function osc_address_formats(): array
{
    $formats = array();
    foreach ((array) osc_get_countries() as $country) {
        $code = (string) ($country['pk_c_code'] ?? '');
        if ($code !== '') {
            $formats[$code] = \mindstellar\user\AddressFormat::for($code);
        }
    }

    return $formats;
}

/**
 * Prints the country address formats as JSON and the script that reshapes an address form to the
 * chosen country and fills the State field from the shop's regions. Call it after the form; a second call prints nothing. The form carries
 * `data-address-form`, its fields are found by `name` and their wrappers by
 * `data-address-field="<name>"`.
 *
 * @since 7.1.0
 */
function osc_address_form_script(): void
{
    static $printed = false;
    if ($printed) {
        return;
    }
    $printed = true;
    $json    = json_encode(osc_address_formats(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    echo '<script type="application/json" id="osc-address-formats" data-required="' . osc_esc_html(_m('This field is needed.'))
        . '" data-pattern="' . osc_esc_html(_m('Enter a valid %1$s, such as %2$s.'))
        . '" data-choose="' . osc_esc_html(_m('Choose…'))
        . '" data-regions-url="' . osc_esc_html(osc_base_url(true) . '?page=ajax&action=regions&countryId=') . '">' . $json . '</script>' . "\n";
    echo '<script src="' . osc_esc_html(osc_asset_url_versioned(osc_assets_url('osclass/address-form.js'))) . '" defer></script>' . "\n";
}

/**
 * One saved address on a line, in its country's order and without fields the country does not
 * use: "1 Main St, Austin, Texas 73301, United States · 5550100".
 *
 * @param array<string,mixed> $address an address from the address book
 */
function osc_address_text(array $address): string
{
    static $names = null;
    if ($names === null) {
        $names = array_column((array) osc_get_countries(), 's_name', 'pk_c_code');
    }
    $country = (string) ($address['country'] ?? '');
    $parts   = \mindstellar\user\AddressFormat::lines($address);
    if ($country !== '') {
        $parts[] = (string) ($names[$country] ?? $country);
    }
    $text  = implode(', ', $parts);
    $phone = trim((string) ($address['phone'] ?? ''));

    return $phone === '' ? $text : $text . ' · ' . $phone;
}

/**
 * The checkout address picker for the signed-in buyer: each saved address as a radio card, the
 * default chosen, and "Use a new address". The theme wraps its own address fields in an element
 * with `data-address-form`; the picker fills them from the chosen address, hides them while a saved
 * one is chosen and fires `osc:address` ({id, address}) on each change. Prints nothing for a
 * buyer with no saved address.
 *
 * @param array<string,mixed> $opts `name`: the radio name, `address_id` by default
 */
function osc_address_picker(array $opts = array()): void
{
    $userId = (int) osc_logged_user_id();
    if ($userId <= 0) {
        return;
    }
    $pickerAddresses = (new \mindstellar\user\AddressBook())->all($userId);
    if ($pickerAddresses === array()) {
        return;
    }
    $pickerName = preg_replace('/[^a-z0-9_]/i', '', (string) ($opts['name'] ?? 'address_id')) ?: 'address_id';
    require ABS_PATH . 'oc-includes/osclass/gui/parts/address-picker.php';
}

/**
 * The "Save this address" box for a typed checkout address, ticked by default. Shown with the
 * address fields; nothing once the address book is full.
 *
 * @param array<string,mixed> $opts `name`: the checkbox name, `save_address` by default
 */
function osc_address_save_field(array $opts = array()): void
{
    $userId = (int) osc_logged_user_id();
    if ($userId <= 0 || count((new \mindstellar\user\AddressBook())->all($userId)) >= \mindstellar\user\AddressBook::MAX) {
        return;
    }
    $name = preg_replace('/[^a-z0-9_]/i', '', (string) ($opts['name'] ?? 'save_address')) ?: 'save_address';
    echo '<label class="osc-address-save" data-address-save><input type="checkbox" name="' . osc_esc_html($name) . '" value="1" checked> <span>'
        . osc_esc_html(_m('Save this address to my address book')) . '</span></label>';
}

/*
 * "Addresses" on the account menu once the user has saved one: checkout saves the first, and a shop
 * that ships nothing never asks for one. The page itself stays open by its URL.
 */
Plugins::addHook('user_menu_filter', static function ($options) {
    $options = is_array($options) ? $options : array();
    $userId  = (int) osc_logged_user_id();
    if ($userId <= 0 || !osc_address_book_enabled() || in_array('opt_addresses', array_column($options, 'class'), true)) {
        return $options;
    }
    if ((new \mindstellar\user\AddressBook())->all($userId) !== array()) {
        $options[] = array(
            'name'  => _m('Addresses'),
            'url'   => osc_user_addresses_url(),
            'class' => 'opt_addresses',
            'group' => 'account',
            'order' => 30,
            'icon'  => 'pin',
        );
    }

    return $options;
});

// Priority 20, so core's billing and API entries are already in the list; entries added after it
// are not filtered. Plugins::addHook() because this file loads before hPlugins.php.
Plugins::addHook('user_menu_filter', 'osc_shopper_user_menu', 20);

// The sign-in and register forms carry the page to return to.
Plugins::addHook('user_login_form', 'osc_login_return_field');
Plugins::addHook('user_register_form', 'osc_login_return_field');

/**
 * Register a user role. Call it inside a `register_user_roles` hook; anywhere else it does nothing.
 * `$spec` keys: `label` and `about` (a string or a closure that gives one), `plugin` (shown as "From <plugin>"),
 * `public` (bool, whether the API shows the role to everyone), `posts_products` (bool, holders may post products
 * in shop mode), `link` and `link_label` (where a holder starts), and `note_hint` (the line under the request's note box).
 *
 * @param string              $id   2 to 32 lowercase letters, digits or underscores, starting with a letter.
 * @param array<string,mixed> $spec
 *
 * @return void
 */
function osc_register_user_role(string $id, array $spec): void
{
    \mindstellar\container\Container::root()->get(\mindstellar\user\role\UserRoles::class)->register($id, $spec);
}

/**
 * Whether a confirmed, enabled user holds a registered role through a grant, an approved request or taking an open role.
 *
 * @param string   $role   The role id, as the plugin registered it.
 * @param int|null $userId The user; null is the signed-in user, and false when nobody is signed in.
 *
 * @return bool
 */
function osc_user_has_role(string $role, ?int $userId = null): bool
{
    if ($userId === null) {
        $userId = osc_is_web_user_logged_in() ? (int) osc_logged_user_id() : 0;
    }

    return $userId > 0 && \mindstellar\container\Container::root()->get(\mindstellar\user\role\RolePolicy::class)->holds($userId, $role);
}
