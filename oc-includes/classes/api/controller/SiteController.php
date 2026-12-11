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

namespace mindstellar\api\controller;

use mindstellar\api\ApiCall;
use mindstellar\api\ApiServices;
use mindstellar\api\read\Page;
use mindstellar\api\Response;
use mindstellar\api\serializer\Format;
use mindstellar\api\serializer\LocationSerializer;
use mindstellar\apikey\ApiSettings;
use mindstellar\billing\CartPricer;
use mindstellar\billing\GuestOrders;
use mindstellar\form\FormSettings;

/**
 * `GET /`: what the site is, what the API allows on it and where its collections are.
 * `GET /currencies` and `GET /forms/listing`.
 */
final class SiteController
{
    /** What GET /forms/listing says about a field; how the web page draws it stays out. */
    private const FORM_FIELD = ['name', 'label', 'help', 'placeholder', 'mode', 'min', 'level', 'from_list'];

    private ApiSettings $settings;

    public function __construct(private ApiServices $api)
    {
        $this->settings = $api->settings();
    }

    public function show(ApiCall $call): Response
    {
        // Built per request, not cached: every value is a preference already in memory, and a
        // cached copy would outlive a settings change.
        $facts   = $this->api->facts();
        $locales = [];
        foreach ($facts->locales() as $code => $locale) {
            $locales[] = ['code' => $code, 'name' => $locale['name'], 'direction' => $locale['direction']];
        }
        $links = [];
        foreach (['listings' => 'listings', 'categories' => 'categories', 'countries' => 'countries', 'currencies' => 'currencies', 'pages' => 'pages', 'menus' => 'menus', 'custom_fields' => 'custom-fields', 'listing_form' => 'forms/listing', 'openapi' => 'openapi.json'] as $name => $path) {
            $links[$name] = $this->api->links()->api($path, $call->request()->version());
        }
        $settings     = $this->settings;
        $locale       = $this->api->locale($call->request());
        $translations = [];
        foreach (array_keys($facts->locales()) as $code) {
            $translations[(string) $code] = ['name' => _osc_site_text('pageTitle', (string) $code), 'description' => Format::text(_osc_site_text('pageDesc', (string) $code))];
        }
        $site = [
            'name'           => _osc_site_text('pageTitle', $locale),
            'description'    => Format::text(_osc_site_text('pageDesc', $locale)),
            'translations'   => $translations,
            'url'            => (string) osc_base_url(),
            'mode'           => osc_site_mode(),
            'api_version'    => $call->request()->version(),
            'default_locale' => $facts->defaultLocale(),
            'locales'        => $locales,
            'currency'       => Format::text(osc_currency()),
            'timezone'       => (string) osc_timezone(),
            'friendly_urls'  => (bool) osc_rewrite_enabled(),
            'features'       => [
                'users'        => $facts->usersEnabled(),
                'registration' => (bool) osc_user_registration_enabled(),
                'comments'     => $facts->commentsEnabled(),
                'ratings'      => $facts->commentsEnabled() && osc_comment_ratings_enabled(),
                'shop'         => osc_is_shop_mode(),
            ],
            'api'            => [
                'registration'  => $settings->registration() && $facts->usersEnabled() && (bool) osc_user_registration_enabled(),
                'personal_keys' => $settings->userKeys(),
                'photo_urls'    => $settings->photoUrls(),
            ],
            'cart'           => [
                'max_lines' => CartPricer::MAX_LINES,
                'max_qty'   => CartPricer::MAX_QTY,
            ],
            'guest_checkout' => GuestOrders::enabled(),
            'links'          => $links,
        ];

        return Response::ok($site);
    }

    public function currencies(ApiCall $call): Response
    {
        $rows = $this->api->currencies()->offered();
        $serializer = new LocationSerializer();

        return Page::whole(array_map([$serializer, 'currency'], $rows), $this->api->links(), $call);
    }

    public function listingForm(ApiCall $call): Response
    {
        $locale   = $this->api->locale($call->request());
        $settings = new FormSettings();
        $fields   = array_map(function (string $name) use ($settings, $locale): array {
            $field = array_intersect_key($settings->describe('listing', $name, $locale), array_flip(self::FORM_FIELD));
            if (isset($field['from_list'])) {
                $field['from_list'] = $field['from_list'] === '1';
            }

            return $field;
        }, $settings->order('listing'));

        return Response::ok(['locale' => $locale, 'fields' => $fields]);
    }
}
