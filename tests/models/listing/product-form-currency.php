<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * A shop has one currency: the product form draws no currency choice unless the product is already
 * priced in another one, and a new product saves in the site currency. Classifieds keeps the choice.
 *
 * Usage:  php tests/models/listing/product-form-currency.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/editor-screens.php';

use mindstellar\auth\Actor;
use mindstellar\currency\CurrencyService;
use mindstellar\database\Db;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;

define('PRODUCT_DB', scratchdb_name('osc_models_product_form_currency'));
editor_database(PRODUCT_DB);
api_admin_env();

/** The currency control of the admin form: the select's codes, or the hidden input's code. */
$admin = static function (string $screen): array {
    $html = editor_screen(PRODUCT_DB, $screen);
    preg_match('/<select[^>]*name="currency".*?<\/select>/s', $html, $select);
    preg_match_all('/<option[^>]*value="([A-Z]{3})"/', $select[0] ?? '', $codes);
    preg_match('/<input[^>]*type="hidden"[^>]*name="currency"[^>]*value="([A-Z]{3})"|<input[^>]*name="currency"[^>]*type="hidden"[^>]*value="([A-Z]{3})"/', $html, $hidden);

    return ['select' => $codes[1], 'hidden' => ($hidden[1] ?? '') ?: ($hidden[2] ?? null)];
};
/** The same for the public post form. */
$public = static function (?array $item): array {
    ob_start();
    ItemForm::currency_select(null, $item ?? []);
    $html = (string) ob_get_clean();
    preg_match_all('/<option[^>]*value="([A-Z]{3})"/', $html, $codes);
    preg_match('/name="currency"[^>]*value="([A-Z]{3})"|value="([A-Z]{3})"[^>]*name="currency"/', $html, $hidden);

    return ['select' => $codes[1], 'hidden' => str_contains($html, '<select') ? null : (($hidden[1] ?? '') ?: ($hidden[2] ?? null))];
};
$mode = static function (string $mode, string $currency): void {
    osc_set_preference('site_mode', $mode);
    osc_set_preference('currency', $currency);
    scratchdb_forget_cache();
    osc_reset_preferences();
};

harness_section('admin form, shop in EUR');
pin('a new product has no select, only the site currency', ['select' => [], 'hidden' => 'EUR'], $admin('item-add-shop'));
pin('a product in EUR, the site currency, the same', ['select' => [], 'hidden' => 'EUR'], $admin('item-edit-shop'));

harness_section('admin form, shop in USD');
$mode('shop', 'USD');
pin('a new product takes USD and says so', ['select' => [], 'hidden' => 'USD'], $admin('item-add-shop'));
pin('a product still in EUR draws the select with both', ['select' => ['USD', 'EUR'], 'hidden' => null], $admin('item-edit-shop'));

harness_section('admin form, classifieds');
$mode('classifieds', 'USD');
pin('a new listing chooses from the offered currencies', ['select' => ['EUR', 'USD'], 'hidden' => null], $admin('item-add'));
CurrencyService::make()->setOffered('EUR', false);
pin('with EUR off one is left, drawn hidden', ['select' => [], 'hidden' => 'USD'], $admin('item-add'));
pin('a listing in EUR keeps EUR as a choice', ['select' => ['EUR', 'USD'], 'hidden' => null], $admin('item-edit'));
CurrencyService::make()->setOffered('EUR', true);

harness_section('public form');
$mode('shop', 'USD');
pin('a new product has the site currency hidden', ['select' => [], 'hidden' => 'USD'], $public(null));
pin('a product in EUR draws both', ['select' => ['USD', 'EUR'], 'hidden' => null], $public(['fk_c_currency_code' => 'EUR']));
$mode('classifieds', 'USD');
pin('classifieds lists every offered currency', ['select' => ['EUR', 'USD'], 'hidden' => null], $public(null));

harness_section('saving a product');
$mode('shop', 'USD');
foreach (['enableField#f_price@items' => '1', 'moderate_items' => '-1', 'items_wait_time' => '0', 'description_character_length' => '5000'] as $k => $v) {
    osc_set_preference($k, $v);
}
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.84';
$actor   = Actor::admin(1, '192.0.2.84');
$service = new ListingService();
$save    = static fn (array $extra): int => $service->create(ListingInput::fromArray($extra + [
    'catId'        => '7',
    'countryId'    => 'US',
    'country'      => 'United States',
    'title'        => ['en_US' => 'A blue mug'],
    'description'  => ['en_US' => 'A blue mug that holds a large coffee.'],
    'contactName'  => 'Shop',
    'contactEmail' => 'shop@example.test',
    'price'        => '12',
    'product'      => ['sell' => '1'],
], $actor, true), $actor)->id();
$code = static fn (int $id): ?string => Db::selectOne('SELECT fk_c_currency_code FROM ' . DB_TABLE_PREFIX . 't_item WHERE pk_i_id = ?', [$id])['fk_c_currency_code'] ?? null;
pin('the hidden site currency saves the product in USD', 'USD', $code($save(['currency' => 'USD'])));
pin('a sold product with no currency posted takes the site currency', 'USD', $code($save(['currency' => ''])));

exit(harness_result());
