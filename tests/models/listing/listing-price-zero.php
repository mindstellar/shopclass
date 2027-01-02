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
 * A listing saved with the price 0 keeps its currency and can be bought; one with no price stores
 * none. The price reads "Free" either way.
 *
 * Usage:  php tests/models/listing/listing-price-zero.php (standalone, own scratch database)
 *         php tests/run-models.php listing-price-zero   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\billing\CartPricer;
use mindstellar\currency\CurrencyService;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\listing\VariantStore;

$admin = api_admin_boot('osc_models_listing_price_zero');

$p      = DB_TABLE_PREFIX;
$locale = seed_locale($admin);
seed_currency($admin);
$admin->query("INSERT IGNORE INTO {$p}t_currency (pk_c_code, s_name, s_description, b_enabled) VALUES ('EUR', 'Euro', '€', 1)");
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Books', seed_category($admin, 'Media', null, $locale), $locale);
// EUR is the site currency, as a shop takes no other for a new product.
foreach (['enableField#f_price@items' => '1', 'moderate_items' => '-1', 'items_wait_time' => '0', 'language' => 'en_US', 'currency' => 'EUR', 'title_character_length' => '100', 'description_character_length' => '5000'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.72';

$service = new ListingService();
$actor   = Actor::admin(1, '192.0.2.72');
$form    = static fn (array $extra): array => $extra + [
    'catId'        => (string) $cat,
    'countryId'    => 'US',
    'country'      => 'United States',
    'title'        => ['en_US' => 'A small guide'],
    'description'  => ['en_US' => 'Everything about the subject in forty pages.'],
    'contactName'  => 'Office',
    'contactEmail' => 'office@example.test',
];
$save    = static fn (array $extra): int => $service->create(ListingInput::fromArray($form($extra), $actor, true), $actor)->id();
$stored  = static fn (int $id): array => $admin->query("SELECT i_price, fk_c_currency_code FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row();

harness_section('a new listing');
$free = $save(['price' => '0', 'currency' => 'EUR', 'product' => ['sell' => '1']]);
pin('the price 0 keeps its currency', ['0', 'EUR'], $stored($free));
$none = $save(['price' => '', 'currency' => 'EUR']);
pin('no price stores no currency', [null, null], $stored($none));
pin('the price 0 in a currency the site does not have is still saved, without it', ['0', null], $stored($save(['price' => '0', 'currency' => 'XXX'])));
pin('a listing with a price is as before', ['5000000', 'EUR'], $stored($save(['price' => '5', 'currency' => 'EUR'])));

harness_section('an edit');
$edit = static function (int $id, array $extra) use ($service, $actor, $form): void {
    $service->update(ListingInput::fromArray(['id' => (string) $id] + $form($extra), $actor, false), $actor, false, false);
};
$edit($free, ['price' => '7', 'currency' => 'EUR', 'product' => ['sell' => '1']]);
$edit($free, ['price' => '0', 'currency' => 'EUR', 'product' => ['sell' => '1']]);
pin('down to 0 keeps the currency', ['0', 'EUR'], $stored($free));
$edit($none, ['price' => '0', 'currency' => 'EUR']);
pin('from no price to 0 stores it', ['0', 'EUR'], $stored($none));
$edit($none, ['price' => '', 'currency' => 'EUR']);
pin('back to no price clears it', [null, null], $stored($none));

harness_section('what buyers and admins get');
$variant = (int) VariantStore::ofItem($free)[0]['pk_i_id'];
$quote   = (new CartPricer())->quote([['variant' => $variant, 'qty' => 1]]);
pin('the product can be bought', [[], 1, 'EUR', 0], [$quote->problems(), count($quote->lines()), $quote->currency(), $quote->total()]);
pin('the price reads Free', 'Free', osc_format_price(0, '€', 'EUR'));
// USD becomes the site currency, so only the listing keeps EUR from being deleted.
Preference::getInstance()->set('currency', 'USD');
scratchdb_forget_cache();
osc_reset_preferences();
$kept = false;
try {
    CurrencyService::make()->delete('EUR');
} catch (Throwable $e) {
    $kept = true;
}
check('a currency a free listing is in cannot be deleted', $kept);

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
