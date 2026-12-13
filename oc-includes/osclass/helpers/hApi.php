<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * Helpers for the REST API under /api/v1.
 */

if (!function_exists('osc_api_enabled')) {
    /**
     * Whether the REST API answers at all.
     *
     * @api
     *
     * @return bool
     */
    function osc_api_enabled(): bool
    {
        return \mindstellar\apikey\ApiSettings::fromPreferences()->enabled();
    }
}

if (!function_exists('osc_is_api_request')) {
    /**
     * Whether this request is for the REST API: `?page=api`, or the /api/ path while friendly
     * URLs are on. It works before the router has run.
     *
     * @api
     *
     * @return bool
     */
    function osc_is_api_request(): bool
    {
        if (Params::getParamString('page') === 'api') {
            return true;
        }
        if (!Preference::getInstance()->get('rewriteEnabled')) {
            return false;
        }

        return preg_match('#^api(?:[/?\\#]|$)#', ltrim(Params::getRequestURI(false, false, false), '/')) === 1;
    }
}

if (!function_exists('osc_api_register_route')) {
    /**
     * Add an API endpoint, through the `api_routes` filter. The path is below /api/v1/ and
     * must start with `ext/<plugin-slug>/`; other paths are refused when the table is built,
     * except a route with both `deprecated` and `sunset`, which may keep a plugin's old path
     * until its sunset day. A second route with the same method and path is refused and logged.
     * `plugin` defaults to the plugin or theme whose code makes the call.
     *
     * @api
     *
     * @param string              $method GET, POST, PUT, PATCH or DELETE
     * @param string              $path   e.g. 'ext/acme/offers/{id}'
     * @param array<string,mixed> $spec   handler, auth, scope, summary, description, tags, query,
     *                                    body, responses, deprecated, sunset, where, versions, plugin
     *
     * @return void
     */
    function osc_api_register_route(string $method, string $path, array $spec): void
    {
        $key = strtoupper($method) . ' ' . trim($path, '/');
        $owner = Plugins::currentOwner();
        if (!isset($spec['plugin']) && $owner !== null) {
            $spec['plugin'] = $owner[1];
        }
        osc_add_filter('api_routes', static function ($routes) use ($key, $spec) {
            $routes = is_array($routes) ? $routes : [];
            if (isset($routes[$key])) {
                error_log('API route ' . $key . ' refused: it is already registered' . (isset($routes[$key]['plugin']) ? ' by plugin ' . $routes[$key]['plugin'] : '') . '.');

                return $routes;
            }
            $routes[$key] = $spec;

            return $routes;
        });
    }
}

if (!function_exists('osc_api_register_schema')) {
    /**
     * Add a component schema for a plugin's routes, through the `api_schemas` filter. It is
     * named `Ext<Slug><Name>` (`acme-ratings`, `Rating`: `ExtAcmeRatingsRating`), so it never
     * clashes with core's components, which are not part of the plugin contract. A second,
     * different schema under the same name is refused and logged; the first one stays.
     *
     * @api
     *
     * @param string              $slug   the plugin's slug, e.g. 'acme-ratings'
     * @param string              $name   StudlyCaps, e.g. 'Rating'
     * @param array<string,mixed> $schema JSON Schema
     *
     * @return array{'$ref':string} the reference to use in a route's schemas
     */
    function osc_api_register_schema(string $slug, string $name, array $schema): array
    {
        $component = 'Ext' . str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', strtolower($slug)))) . $name;
        osc_add_filter('api_schemas', static function ($schemas) use ($component, $schema) {
            $schemas = is_array($schemas) ? $schemas : [];
            if (isset($schemas[$component])) {
                if ($schemas[$component] !== $schema) {
                    error_log('API schema ' . $component . ' refused: it is already registered.');
                }

                return $schemas;
            }
            $schemas[$component] = $schema;

            return $schemas;
        });

        return ['$ref' => '#/components/schemas/' . $component];
    }
}

if (!function_exists('osc_api_register_field')) {
    /**
     * Declare a field a plugin adds to a listing, user or category, so the OpenAPI document
     * shows it and `?fields=ext.<slug>.<name>` selects it. The plugin sends the value under
     * `ext.<slug>.<name>` from the `api_listing`, `api_user` or `api_category` filter. A
     * public field reaches everyone, an owner field the owner and admins, an admin field
     * admins only.
     *
     * @api
     *
     * @param string              $object listing, user or category
     * @param string              $slug   the plugin's slug, e.g. 'acme'
     * @param string              $name   lowercase letters, digits and _
     * @param array<string,mixed> $schema JSON Schema of the value
     * @param string[]            $views  public, owner or admin
     *
     * @return void
     */
    function osc_api_register_field(string $object, string $slug, string $name, array $schema, array $views = ['public']): void
    {
        $field = [$object, $slug, $name, $schema, $views];
        osc_add_filter('api_fields', static function ($fields) use ($field) {
            $fields   = is_array($fields) ? $fields : [];
            $fields[] = $field;

            return $fields;
        });
    }
}

if (!function_exists('osc_api_url')) {
    /**
     * The absolute URL of an API path, with or without friendly URLs.
     *
     * @api
     *
     * @param string      $path    below the version, may carry a query string
     * @param string|null $version e.g. `v1`; ApiSettings::PINNED_VERSION when null
     *
     * @return string
     */
    function osc_api_url(string $path = '', ?string $version = null): string
    {
        $parts = explode('?', ltrim($path, '/'), 2);
        $route = ($version ?? \mindstellar\apikey\ApiSettings::PINNED_VERSION) . ($parts[0] === '' ? '' : '/' . $parts[0]);
        $query = $parts[1] ?? '';

        if (osc_rewrite_enabled()) {
            return osc_base_url() . 'api/' . $route . ($query === '' ? '' : '?' . $query);
        }

        // PHP keeps the last of two `page` values, so a page number goes before the routing page=api.
        parse_str($query, $params);
        if (array_key_exists('page', $params)) {
            return osc_base_url() . 'index.php?path=' . $route . '&' . $query . '&page=api';
        }

        return osc_base_url() . 'index.php?page=api&path=' . $route . ($query === '' ? '' : '&' . $query);
    }
}

if (!function_exists('osc_api_session_token')) {
    /**
     * The page token theme JavaScript sends as the X-Shopclass-Token header to call the API from
     * this site's own pages: the signed-in user's, or a guest's that reads public data only. It
     * lives two hours. It works while the API is off too.
     *
     * @api
     */
    function osc_api_session_token(): string
    {
        return \mindstellar\apikey\ApiAccess::site()->pageTokens()->forPage()->token();
    }
}

if (!function_exists('osc_api_session_meta')) {
    /**
     * A `<meta name="shopclass-api">` tag for the page head. Its content is JSON: the API's
     * address (`url`), the page token (`token`, a guest's when nobody is signed in), the `header`
     * to send it in, when it expires (`expires_at`) and the page's language (`locale`) when the
     * API serves it. It is printed while the API is off too.
     * osc_head() prints it; a page gets it once, so a second call returns ''.
     *
     * @api
     *
     * @param \mindstellar\apikey\IssuedToken|null $token another page token to print; this page's by default
     */
    function osc_api_session_meta(?\mindstellar\apikey\IssuedToken $token = null): string
    {
        static $printed = false;
        if ($printed) {
            return '';
        }
        $printed = true;
        $token ??= \mindstellar\apikey\ApiAccess::site()->pageTokens()->forPage();
        $data    = [
            'url'        => osc_api_url(),
            'token'      => $token->token(),
            'header'     => \mindstellar\apikey\PageTokens::HEADER,
            'expires_at' => \mindstellar\database\UtcDatetime::rfc3339((int) $token->expiresAt()),
        ];
        $locale = defined('OC_ADMIN') && OC_ADMIN ? osc_current_admin_locale() : osc_current_user_locale();
        if (in_array($locale, array_column((array) osc_get_locales(), 'pk_c_code'), true)) {
            $data['locale'] = $locale;
        }

        return '<meta name="shopclass-api" content="' . osc_esc_html((string) json_encode($data, JSON_UNESCAPED_SLASHES)) . '">' . PHP_EOL;
    }
}

if (!function_exists('osc_api_admin_session_meta')) {
    /**
     * The `<meta name="shopclass-api">` tag for an admin panel page, with the signed-in admin's
     * page token. Admin JavaScript sends it to call admin endpoints as that admin.
     *
     * @api
     *
     * @return string '' when no admin is signed in
     */
    function osc_api_admin_session_meta(): string
    {
        $token = \mindstellar\apikey\ApiAccess::site()->pageTokens()->forAdmin();

        return $token === null ? '' : osc_api_session_meta($token);
    }
}

if (!function_exists('osc_api_get')) {
    /**
     * Read an API route from PHP, in this process: no HTTP request, no rate limit, and it works
     * while the API is switched off. It acts as the signed-in web user, as the admin on an admin
     * page, or else as a visitor reading public data. An admin route called from a public page
     * answers 403.
     *
     * @api
     *
     *     $page = osc_api_get('listings', ['limit' => 12]);
     *     if ($page['status'] === 200) { foreach ($page['body']['data'] as $listing) { ... } }
     *
     * @param string              $path  below the version, e.g. 'listings/12'
     * @param array<string,mixed> $query the query parameters
     *
     * @return array{status:int,body:array<mixed>,headers:array<string,string>}
     */
    function osc_api_get(string $path, array $query = []): array
    {
        return osc_api_call('GET', $path, $query);
    }
}

if (!function_exists('osc_api_call')) {
    /**
     * Call an API route from PHP, in this process, with any method. It acts as osc_api_get() does;
     * a signed-in user or admin may only read, and a problem comes back as its status and body.
     *
     * @api
     *
     *     $seo = osc_api_call('GET', 'seo', ['for' => 'listing', 'id' => 12]);
     *
     * @param string              $method GET, POST, PUT, PATCH or DELETE
     * @param string              $path   below the version, e.g. 'listings/12'
     * @param array<string,mixed> $query  the query parameters
     * @param array<mixed>        $body   the JSON body; none when empty
     *
     * @return array{status:int,body:array<mixed>,headers:array<string,string>}
     */
    function osc_api_call(string $method, string $path, array $query = [], array $body = []): array
    {
        return \mindstellar\apikey\ApiAccess::call($method, $path, $query, $body);
    }
}

if (!function_exists('osc_webhook_emit')) {
    /**
     * Queue a webhook event for every enabled endpoint that subscribes to it. A plugin's
     * event is named `ext.<plugin-slug>.<name>` and registered on `api_webhook_events` first.
     *
     * @api
     *
     *     osc_webhook_emit('ext.acme.offer_created', ['id' => $offerId, 'url' => $url]);
     *
     * @param string              $type    a type from the catalogue, e.g. 'listing.created'
     * @param array<string,mixed> $data    the event's `data`; keep secrets and e-mails out
     * @param array<string,mixed> $options thin: the `data` sent when the body is over 64 KB
     *                                     (default: its id and url). endpoints: only these ids.
     *
     * @return string|null the message id (`webhook-id`), or null when no endpoint wants it
     * @throws InvalidArgumentException for a type the catalogue does not have
     */
    function osc_webhook_emit(string $type, array $data, array $options = []): ?string
    {
        return \mindstellar\webhook\WebhookServices::site()->dispatcher()->emit($type, $data, $options);
    }
}

if (!function_exists('osc_user_api_access_url')) {
    /**
     * The account page listing the user's API sign-ins and personal keys, for a theme's account menu.
     *
     * @api
     */
    function osc_user_api_access_url(): string
    {
        return osc_core_url('user_api_access');
    }
}

/*
 * "API access" on the account menu, once the user has something there: a sign-in or key, or
 * a site that lets users make keys.
 */
osc_add_filter('user_menu_filter', static function ($options) {
    $options = is_array($options) ? $options : [];
    $userId  = (int) osc_logged_user_id();
    if ($userId > 0 && \mindstellar\apikey\ApiAccess::site()->accountAccess()->relevant($userId)) {
        $options[] = [
            'name'     => _m('API access'),
            'url'      => osc_user_api_access_url(),
            'class'    => 'opt_api_access',
            'group'    => 'account',
            'order'    => 40,
            'icon'     => 'key',
            'audience' => 'seller',
        ];
    }

    return $options;
});

// A theme that does not call osc_head() still gets the API meta tag, unless it declined that part.
osc_add_hook('header', static function (): void {
    $head = osc_theme_supports('head');
    if (!is_array($head) || ($head['api'] ?? true) !== false) {
        echo osc_api_session_meta();
    }
});

// Signing out everywhere (which a password change does) revokes the API sign-ins and keys
// too, in the same transaction.
osc_add_hook('user_signout_all_after', static function ($userId): void {
    \mindstellar\apikey\ApiAccess::site()->accessEntries()->endAll((int) $userId);
});
osc_add_hook('admin_signout_all_after', static function ($adminId): void {
    \mindstellar\apikey\ApiAccess::site()->keyService()->revokeAdminKeys((int) $adminId);
});

// The REST API registers its request handler and turns core events into webhooks.
require_once __DIR__ . '/../../classes/api/boot.php';
