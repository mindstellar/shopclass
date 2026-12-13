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
 * A currency switched off for sellers: the post form and the API refuse it on a new listing or a
 * change, a listing already priced in it keeps it, and the form lists only offered currencies.
 *
 * Usage:  php tests/models/listing/listing-currency-offered.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\api\Response;
use mindstellar\apikey\ApiKeys;
use mindstellar\apikey\KeyOwner;
use mindstellar\apikey\Scopes;
use mindstellar\auth\Actor;
use mindstellar\currency\CurrencyService;
use mindstellar\listing\form\ListingFormPrinter;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingPolicy;
use mindstellar\listing\ListingService;
use mindstellar\model\ApiCredential;
use mindstellar\utility\SystemClock;

$_SESSION = [];
$admin    = api_admin_boot('osc_models_listing_currency_offered');
scratchdb_pin_site_mode($admin, 'classifieds');

$p       = DB_TABLE_PREFIX;
$locale  = seed_locale($admin);
$country = seed_country($admin, 'US', 'United States');
$region  = seed_region($admin, $country, 'Texas');
$city    = seed_city($admin, $region, 'Austin', $country);
foreach (['USD' => 'US Dollar', 'EUR' => 'Euro', 'GBP' => 'Pound'] as $code => $name) {
    seed_currency($admin, $code, $name);
}
$cat = seed_category($admin, 'Cars', seed_category($admin, 'Vehicles', null, $locale), $locale);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['enableField#f_price@items' => '1', 'moderate_items' => '-1', 'items_wait_time' => '0', 'language' => 'en_US', 'currency' => 'USD', 'reg_user_post' => '0', 'title_character_length' => '100', 'description_character_length' => '5000'] as $k => $v) {
    osc_set_preference($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.83';
CurrencyService::make()->setOffered('EUR', false);

/** Thrown in place of the exit() a real redirect ends the request with. */
class OfferedRedirect extends RuntimeException
{
}

/** The real controller, with the view and the redirect recorded instead of taken. */
class TestOfferedItem extends CWebItem
{
    public function doView($file)
    {
    }

    public function redirectTo($url, $code = null)
    {
        throw new OfferedRedirect((string) $url);
    }
}

$fields = static fn (array $extra = []): array => $extra + [
    'catId'        => (string) $cat,
    'countryId'    => 'US',
    'country'      => 'United States',
    'region'       => 'Texas',
    'city'         => 'Austin',
    'title'        => ['en_US' => 'Red hatchback'],
    'description'  => ['en_US' => 'A small red car, one owner, full service history.'],
    'price'        => '1500',
    'currency'     => 'USD',
    'contactName'  => 'Sam',
    'contactEmail' => 'sam@example.test',
];

/** One post to the web form, as a guest; the flashed messages. */
$drive = static function (string $action, array $post): array {
    $_GET  = $_REQUEST = ['page' => 'item', 'action' => $action];
    $_POST = $post + test_csrf_fields();
    $_SERVER['REQUEST_METHOD'] = 'POST';
    Params::init();
    Session::getInstance()->_dropMessage('pubMessages');
    Session::getInstance()->_clearVariables();
    try {
        // Without the constructor: it boots the theme, which a model test has no use for.
        $web = (new ReflectionClass('TestOfferedItem'))->newInstanceWithoutConstructor();
        foreach (['page' => 'item', 'action' => $action, 'itemManager' => Item::getInstance(), 'user' => null] as $name => $value) {
            $prop = new ReflectionProperty(property_exists('CWebItem', $name) ? 'CWebItem' : 'BaseModel', $name);
            $prop->setValue($web, $value);
        }
        $web->doModel();
    } catch (OfferedRedirect) {
    }
    $flashes = Session::getInstance()->_getMessage('pubMessages');

    return is_array($flashes) ? array_column($flashes, 'msg') : [];
};
$refused  = static fn (array $flashes): bool => (bool) array_filter($flashes, static fn ($f) => str_contains((string) $f, 'This currency is not offered.'));
$count    = static fn (): int => (int) $admin->query("SELECT COUNT(*) FROM {$p}t_item")->fetch_row()[0];
$currency = static fn (int $id): ?string => $admin->query("SELECT fk_c_currency_code FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0];
$last     = static fn (): int => (int) $admin->query("SELECT MAX(pk_i_id) FROM {$p}t_item")->fetch_row()[0];
$secret   = static fn (int $id): string => (string) $admin->query("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0];
$editWeb  = static fn (int $id, array $extra): array => $drive('item_edit_post', ['id' => (string) $id, 'secret' => $secret($id)] + $fields($extra));

harness_section('the web form, a new listing');
$before  = $count();
$flashes = $drive('item_add_post', $fields(['currency' => 'EUR']));
check('EUR switched off is refused', $refused($flashes));
pin('and nothing is saved', $before, $count());
$drive('item_add_post', $fields(['currency' => 'GBP']));
pin('an offered currency saves', [$before + 1, 'GBP'], [$count(), $currency($last())]);
$gbp = $last();

harness_section('the web form, an edit');
$euro = seed_item($admin, $cat, null, 'Blue van', 900);
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'EUR' WHERE pk_i_id = $euro");
$flashes = $editWeb($euro, ['title' => ['en_US' => 'Blue van, new tyres'], 'currency' => 'EUR']);
check('a listing in EUR edits its title', !$refused($flashes));
pin('and stays in EUR', ['EUR', 'Blue van, new tyres'], [$currency($euro), $admin->query("SELECT s_title FROM {$p}t_item_description WHERE fk_i_item_id = $euro")->fetch_row()[0]]);
$flashes = $editWeb($gbp, ['currency' => 'EUR']);
check('another listing changed to EUR is refused', $refused($flashes));
pin('and keeps its currency', 'GBP', $currency($gbp));
$editWeb($euro, ['currency' => 'USD']);
pin('the EUR listing changed to USD saves', 'USD', $currency($euro));
$flashes = $editWeb($euro, ['currency' => 'EUR']);
check('and cannot go back to EUR', $refused($flashes));

harness_section('the API');
$token   = (new ApiKeys(new ApiCredential(), new Scopes(), new SystemClock()))->create('key', 'seller', ['listings:read', 'listings:write'], KeyOwner::user($sue))->token();
$call    = api_admin_caller();
$body    = static fn (array $extra = []): array => $extra + [
    'category_id' => $cat,
    'title'       => 'Green bike',
    'description' => 'A green bike with a basket and new brakes.',
    'price'       => '120',
    'currency'    => 'USD',
    'country'     => 'US',
    'region_id'   => $region,
    'city_id'     => $city,
];
$pointer = static fn (Response $r): array => [$r->status(), $r->body()['errors'][0]['pointer'] ?? null, $r->body()['errors'][0]['message'] ?? null];
$before  = $count();
pin('POST listings in EUR is 422 on /currency', [422, '/currency', 'This currency is not offered.'], $pointer($call('POST', 'listings', $body(['currency' => 'EUR']), $token)));
pin('and nothing is saved', $before, $count());
$made = $call('POST', 'listings', $body(), $token);
pin('in USD it is 201', 201, $made->status());
$mine = (int) ($made->body()['data']['id'] ?? 0);
pin('PATCH to EUR is 422 on /currency', [422, '/currency', 'This currency is not offered.'], $pointer($call('PATCH', 'listings/' . $mine, ['currency' => 'EUR'], $token)));
pin('and the listing stays in USD', 'USD', $currency($mine));
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'EUR', fk_i_user_id = $sue WHERE pk_i_id = $mine");
$r = $call('PATCH', 'listings/' . $mine, ['title' => 'Green bike, serviced'], $token);
pin('a listing already in EUR takes a new title', [200, 'EUR'], [$r->status(), $currency($mine)]);

harness_section('the admin and the importer');
$actor   = Actor::admin(1, '192.0.2.83');
$service = new ListingService();
$import  = static fn (string $code): int => $service->create(ListingInput::fromArray($fields(['currency' => $code]), $actor, true), $actor)->id();
pin('an import in an offered currency saves as before', 'GBP', $currency($import('GBP')));
$stopped = '';
try {
    $import('EUR');
} catch (\mindstellar\exception\InvalidException $e) {
    $stopped = implode(',', array_keys($e->byPointer()));
}
pin('an admin import in EUR is refused too', '/currency', $stopped);

harness_section('a shop takes only the site currency');
// GBP and EUR are offered, but a shop takes only USD, its site currency, or a product's own.
scratchdb_pin_site_mode($admin, 'shop');
CurrencyService::make()->setOffered('EUR', true);
scratchdb_forget_cache();
osc_reset_preferences();
$stopped = static function (callable $save): string {
    try {
        $save();
    } catch (\mindstellar\exception\InvalidException $e) {
        return implode(',', array_keys($e->byPointer()));
    }

    return '';
};
// Only an admin adds products to a shop, by the admin form or an import; the API adds none.
$adminEdit = static fn (int $id, string $code): string => $stopped(static fn () => $service->update(ListingInput::fromArray($fields(['id' => (string) $id, 'currency' => $code]), $actor, false), $actor, false, false));
$adminAdd  = static fn (string $code): string => $stopped(static fn () => $service->create(ListingInput::fromArray($fields(['currency' => $code]), $actor, true), $actor));
$bossKey  = api_admin_key(api_admin_seed_admin($admin, 'boss'));
$before   = $count();
pin('the admin form refuses a new product in GBP', '/currency', $adminAdd('GBP'));
pin('an admin import in EUR is refused', '/currency', $stopped(static fn () => $import('EUR')));
pin('and nothing is saved', $before, $count());
pin('the admin form saves a new product in USD', ['', $before + 1], [$adminAdd('USD'), $count()]);
pin('an admin import in USD saves', 'USD', $currency($import('USD')));
$closed = static fn (array $flashes): bool => in_array(ListingPolicy::changeRefusal(), $flashes, true);
check('the owner\'s web edit of a product is turned away and it keeps GBP', $closed($editWeb($gbp, ['currency' => 'GBP'])) && $currency($gbp) === 'GBP');
pin('and on the admin', ['', 'GBP'], [$adminEdit($gbp, 'GBP'), $currency($gbp)]);
$r = $call('PATCH', 'listings/' . $mine, ['currency' => 'EUR', 'title' => 'Green bike, shop'], $token);
pin('the owner\'s PATCH of a product is 403 and it keeps EUR', [403, 'EUR'], [$r->status(), $currency($mine)]);
check('a product in GBP changed to EUR on the web is refused', $closed($editWeb($gbp, ['currency' => 'EUR'])) && $currency($gbp) === 'GBP');
pin('on the admin too', ['/currency', 'GBP'], [$adminEdit($gbp, 'EUR'), $currency($gbp)]);
pin('PATCH a product in EUR to GBP is 403', 403, $call('PATCH', 'listings/' . $mine, ['currency' => 'GBP'], $token)->status());
pin('and it stays in EUR', 'EUR', $currency($mine));
pin('an admin PATCH to GBP is 422 too', [422, '/currency', 'EUR'], [...array_slice($pointer($call('PATCH', 'admin/listings/' . $mine, ['currency' => 'GBP'], $bossKey)), 0, 2), $currency($mine)]);
pin('an admin PATCH that keeps EUR saves', [200, 'EUR'], (static fn (Response $r): array => [$r->status(), $currency($mine)])($call('PATCH', 'admin/listings/' . $mine, ['currency' => 'EUR', 'title' => 'Green bike, checked'], $bossKey)));
pin('an admin PATCH to USD saves', [200, 'USD'], (static fn (Response $r): array => [$r->status(), $currency($mine)])($call('PATCH', 'admin/listings/' . $mine, ['currency' => 'USD'], $bossKey)));
pin('a product moves to the site currency', ['', 'USD'], [$adminEdit($gbp, 'USD'), $currency($gbp)]);
scratchdb_pin_site_mode($admin, 'classifieds');
scratchdb_forget_cache();
osc_reset_preferences();

harness_section('the form');
// The form reads only the switch and the session, so both start clean here.
CurrencyService::make()->setOffered('EUR', false);
Session::getInstance()->_clearVariables();
$codes = static function (?array $item): array {
    ob_start();
    ItemForm::currency_select(null, $item ?? []);
    preg_match_all('/<option[^>]*value="([A-Z]{3})"/', (string) ob_get_clean(), $m);

    return $m[1];
};
pin('a new listing lists only the offered currencies', ['GBP', 'USD'], $codes(null));
pin('a listing in EUR lists EUR too', ['EUR', 'GBP', 'USD'], $codes(['fk_c_currency_code' => 'EUR']));
pin('the post form printer lists the same', ['GBP', 'USD'], array_column(ListingFormPrinter::currencies(null), 'pk_c_code'));
pin('a caller that passes its own list still gets it', ['EUR', 'USD'], (static function (): array {
    ob_start();
    ItemForm::currency_select([['pk_c_code' => 'EUR', 's_description' => 'E'], ['pk_c_code' => 'USD', 's_description' => 'D']], []);
    preg_match_all('/value="([A-Z]{3})"/', (string) ob_get_clean(), $m);

    return $m[1];
})());

exit(harness_result());
