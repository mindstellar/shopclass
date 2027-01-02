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
 * Settings > Currencies drawn and posted: the money form, the "Offered to sellers" switch, each
 * row's payment methods and use count with the link to the listings, and the payment methods tab.
 *
 * Usage:  php tests/models/admin/currencies-screen.php      (standalone, own scratch database)
 *         php tests/run-models.php currencies-screen  (as part of the suite)
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/stops-at-redirect.php';
require_once __DIR__ . '/../../lib/page-in-chrome.php';

use mindstellar\billing\CallbackResult;
use mindstellar\billing\CheckoutIntent;
use mindstellar\billing\Order;
use mindstellar\billing\PaymentGateway;
use mindstellar\billing\PaymentGatewayRegistry;
use mindstellar\currency\CurrencyService;
use mindstellar\security\Demo;

/** An online gateway, set up, for some currencies. */
final class ScreenGateway implements PaymentGateway
{
    /** @param string[] $codes */
    public function __construct(private string $id, private string $name, private array $codes)
    {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getSupportedCurrencies(): array
    {
        return $this->codes;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createCheckout(Order $order): CheckoutIntent
    {
        return CheckoutIntent::redirect('https://pay.example.test/' . $order->getId());
    }

    public function handleCallback(array $request): CallbackResult
    {
        return CallbackResult::ignored('none');
    }
}

$admin = api_admin_boot('osc_models_currencies_screen');
$p     = DB_TABLE_PREFIX;

$locale = seed_locale($admin);
foreach (['USD' => 'US Dollar', 'EUR' => 'Euro', 'GBP' => 'Pound', 'JPY' => 'Yen'] as $code => $name) {
    seed_currency($admin, $code, $name);
}
$set = static function (array $prefs): void {
    foreach ($prefs as $name => $value) {
        osc_set_preference($name, $value);
    }
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$mode = static function (string $mode) use ($admin): void {
    scratchdb_pin_site_mode($admin, $mode);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$mode('classifieds');
$set(['language' => 'en_US', 'currency' => 'USD', 'billing_currency' => '', 'billing_enabled' => '1', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'pageTitle' => 'Test', 'contactEmail' => 'owner@example.test', 'timezone' => 'UTC']);
require_once __DIR__ . '/../../lib/admin-shell.php';
$bossId = api_admin_seed_admin($admin, 'root');
test_sign_in_admin($bossId);

/** One request to the Currencies screen. */
function currencies(array $query = array(), array $post = array(), bool $token = true): array
{
    return test_admin_request(static fn () => (new CAdminSettingsCurrencies())->doModel(), 'settings', 'currencies', $post, $query, $token);
}

/** The switch post for one currency; $on false posts no `offered`, as an unticked box does. */
function offer(string $code, bool $on, bool $token = true): array
{
    return currencies(array(), array('type' => 'offer', 'code' => $code) + ($on ? array('offered' => '1') : array()), $token);
}

$pref    = static fn (string $name): ?string => $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = 'osclass' AND s_name = '" . $admin->real_escape_string($name) . "'")->fetch_row()[0] ?? null;
$enabled = static fn (string $code): string => (string) $admin->query("SELECT b_enabled FROM {$p}t_currency WHERE pk_c_code = '$code'")->fetch_row()[0];
$refresh = static function (): void {
    scratchdb_forget_cache();
    osc_reset_preferences();
    // The money form is declared once per request; a test that changes what it lists redeclares it.
    $entries = new ReflectionProperty(mindstellar\base\Registry::class, 'entries');
    $pages   = $entries->getValue(mindstellar\settings\SettingsPageRegistry::getInstance());
    unset($pages[mindstellar\admin\form\MainSettingsScreen::PAGE_MONEY]);
    $entries->setValue(mindstellar\settings\SettingsPageRegistry::getInstance(), $pages);
};
$row = static function (string $html, string $code): ?DOMElement {
    $tr = test_html_xpath($html)->query('//table[contains(@class,"cur-table")]//tr[td[@data-col-name="Currency"]/strong[normalize-space()="' . $code . '"]]')->item(0);

    return $tr instanceof DOMElement ? $tr : null;
};
$methods = static function (string $html, string $code): string {
    $ul = test_html_xpath($html)->query('//table[contains(@class,"cur-table")]//tr[td[@data-col-name="Currency"]/strong[normalize-space()="' . $code . '"]]//ul[contains(@class,"cur-pay")]')->item(0);

    return $ul === null ? '' : trim(preg_replace('/\s+/', ' ', $ul->textContent));
};
$cell = static function (string $html, string $code, string $col) use ($row): string {
    $tr = $row($html, $code);
    if ($tr === null) {
        return '';
    }
    foreach ($tr->getElementsByTagName('td') as $td) {
        if ($td->getAttribute('data-col-name') === $col) {
            return trim(preg_replace('/\s+/', ' ', $td->textContent));
        }
    }

    return '';
};
$select = static function (string $html, string $name): array {
    $out = array();
    foreach (test_html_xpath($html)->query('//select[@name="' . $name . '"]/option') as $o) {
        $out[$o->getAttribute('value')] = $o->hasAttribute('selected');
    }

    return $out;
};
$hasField = static fn (string $html, string $name): bool => test_html_xpath($html)->query('//*[@name="' . $name . '"]')->length > 0;
$base     = osc_admin_base_url(true);
$list     = $base . '?page=settings&action=currencies';

harness_section('the money form');
$admin->query("UPDATE {$p}t_currency SET b_enabled = 0 WHERE pk_c_code = 'EUR'");
$refresh();
$r = currencies();
pin('the site currency select keeps its id and shows the stored one', array('currency', true), array(
    test_html_xpath($r['html'])->query('//select[@id="currency_admin"]')->item(0)?->getAttribute('name'),
    $select($r['html'], 'currency')['USD'] ?? null,
));
pin('classifieds: the fees select starts with "same as the site currency", chosen when empty', array('', true), array(array_key_first($select($r['html'], 'billing_currency')), $select($r['html'], 'billing_currency')[''] ?? null));
$r = currencies(array(), array('type' => 'money', 'currency' => 'EUR', 'billing_currency' => ''));
pin('saving a new site currency stores it and goes back to the screen', array('EUR', array($list)), array($pref('currency'), $r['redirect'] === '' ? array() : array($r['redirect'])));
pin('and offers it to sellers, though its switch was off', '1', $enabled('EUR'));
$refresh();

$call = api_admin_caller();
$boss = api_admin_key($bossId);
$admin->query("UPDATE {$p}t_currency SET b_enabled = 0 WHERE pk_c_code = 'GBP'");
$refresh();
$r    = $call('PATCH', 'admin/settings', array('currency' => 'GBP'), $boss);
pin('PATCH admin/settings still sets the site currency', array(200, 'GBP'), array($r->status(), $pref('currency')));
pin('...and offers it', '1', $enabled('GBP'));
$refresh();
$set(array('currency' => 'USD'));

harness_section('the fees currency');
$r = currencies(array(), array('type' => 'money', 'currency' => 'USD', 'billing_currency' => 'JPY'));
pin('a fees currency is stored', 'JPY', $pref('billing_currency'));
$refresh();
check('and the screen tags that row "Site fees"', str_contains($cell(currencies()['html'], 'JPY', 'Currency'), 'Site fees'), $cell(currencies()['html'], 'JPY', 'Currency'));
currencies(array(), array('type' => 'money', 'currency' => 'USD', 'billing_currency' => ''));
pin('"Same as the site currency" stores nothing', '', $pref('billing_currency'));
$set(array('billing_currency' => 'XYZ'));
$refresh();
$choices = $select(currencies()['html'], 'billing_currency');
pin('a stored code that is not in the list is still a choice, and chosen', array(true, true), array(isset($choices['XYZ']), $choices['XYZ'] ?? null));
$set(array('billing_currency' => ''));
$refresh();
$r = currencies(array(), array('type' => 'money', 'currency' => 'ZZZ', 'billing_currency' => ''));
pin('a currency that is not in the list is refused', array('USD', 'warning'), array($pref('currency'), explode(':', $r['messages'][0] ?? '')[0]));
$r = currencies(array(), array('type' => 'money', 'currency' => 'USD', 'billing_currency' => 'ZZZ'));
pin('so is a fees currency that is not in the list', array('', 'warning'), array($pref('billing_currency'), explode(':', $r['messages'][0] ?? '')[0]));
$r = currencies(array(), array('type' => 'money', 'currency' => 'EUR', 'billing_currency' => 'JPY'), false);
pin('without the token the money form changes nothing', array(array('error:Probable invalid request.'), 'USD', ''), array($r['messages'], $pref('currency'), $pref('billing_currency')));

harness_section('the switch');
$r = offer('EUR', false);
pin('off: the row is switched off', array('0', array('ok:The currency is no longer offered to sellers')), array($enabled('EUR'), $r['messages']));
pin('off again changes nothing', array('info:No changes were made'), offer('EUR', false)['messages']);
$refresh();
$off = $cell(currencies()['html'], 'EUR', 'Offered to sellers');
check('and the screen reads it Off', str_starts_with($off, 'Off'), $off);
offer('EUR', true);
$refresh();
pin('on: the row is switched on', '1', $enabled('EUR'));
$r = offer('USD', false);
pin('the site currency cannot be switched off', array('1', 'error:The site currency is always offered.'), array($enabled('USD'), $r['messages'][0] ?? ''));
$r = offer('ZZZ', true);
pin('an unknown code is a warning, not a crash', 'warning', explode(':', $r['messages'][0] ?? '')[0]);
$before = $enabled('GBP');
$r      = offer('GBP', $before !== '1', false);
pin('without the token nothing changes', array($before, array('error:Probable invalid request.')), array($enabled('GBP'), $r['messages']));
check('the site currency row has no switch to press', str_contains(currencies()['html'], 'id="offer-USD"') && test_html_xpath(currencies()['html'])->query('//input[@id="offer-USD"][@disabled]')->length === 1);
$forms = test_html_xpath(currencies()['html'])->query('//form[.//input[@name="type"][@value="offer"]]');
pin('every other row has a post form of its own with the token', array(3, 3), array(
    $forms->length,
    test_html_xpath(currencies()['html'])->query('//form[.//input[@name="type"][@value="offer"]]//input[@name="CSRFToken"]')->length,
));
pin('and its box belongs to that form', 'offer-form-EUR', test_html_xpath(currencies()['html'])->query('//input[@id="offer-EUR"]')->item(0)?->getAttribute('form'));
// In Chrome: each click on the switch posts its row's form at once, with the box's new state.
$clicked = chrome_page_reading((string) preg_replace('~<script\b[^>]*\bsrc=[^>]*></script>~', '', currencies()['html']), array(), <<<'JS'
var sent = [];
document.addEventListener('submit', function (e) {
    e.preventDefault();
    var data = new FormData(e.target);
    sent.push([e.target.id, data.get('type'), data.get('code'), data.get('offered')]);
}, true);
document.getElementById('offer-EUR').click();
document.getElementById('offer-EUR').click();
setTimeout(function () { document.getElementById('osc-out').textContent = JSON.stringify(sent); }, 100);
JS);
if ($clicked !== null) {
    pin('a click on the switch posts it, off then on', array(array('offer-form-EUR', 'offer', 'EUR', null), array('offer-form-EUR', 'offer', 'EUR', '1')), $clicked);
}

harness_section('methods and use counts');
PaymentGatewayRegistry::getInstance()->register(new ScreenGateway('usdpay', 'Usdpay', ['USD']));
PaymentGatewayRegistry::getInstance()->register(new ScreenGateway('eurpay', 'Eurpay', ['EUR']));
$cat  = seed_category($admin, 'Cars', null, $locale);
$sue  = seed_user($admin, 'sue', 'sue@example.test');
$one  = seed_item($admin, $cat, $sue, 'Dollar car', 10.0);
$two  = seed_item($admin, $cat, $sue, 'Euro car', 10.0);
$thr  = seed_item($admin, $cat, $sue, 'Second euro car', 10.0);
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'USD' WHERE pk_i_id = $one");
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'EUR' WHERE pk_i_id IN ($two, $thr)");
$refresh();
$html = currencies()['html'];
pin('USD lists the method that takes it, EUR the other', array('Usdpay', 'Eurpay'), array($methods($html, 'USD'), $methods($html, 'EUR')));
pin('a method that does not take the site currency is named under it', true, str_contains($cell($html, 'USD', 'Payment methods'), 'Eurpay: no USD'));
$set(array('billing_currency' => 'EUR'));
$refresh();
$feesHtml = currencies()['html'];
pin('...and when fees are in another currency, under both rows', array(true, true), array(str_contains($cell($feesHtml, 'USD', 'Payment methods'), 'Eurpay: no USD'), str_contains($cell($feesHtml, 'EUR', 'Payment methods'), 'Usdpay: no EUR')));
$set(array('billing_currency' => ''));
$refresh();
pin('a row money is not charged in names no missing method', false, str_contains($cell($html, 'EUR', 'Payment methods'), ': no '));
pin('a currency no online method takes says so', 'None online', $cell($html, 'GBP', 'Payment methods'));
pin('the count per currency', array('1', '2', '0'), array($cell($html, 'USD', 'Listings'), $cell($html, 'EUR', 'Listings'), $cell($html, 'GBP', 'Listings')));
$link = test_html_xpath($html)->query('//tr[td[@data-col-name="Currency"]/strong="EUR"]//td[@data-col-name="Listings"]/a')->item(0)?->getAttribute('href');
pin('the count links to the listings filtered by that code', $base . '?page=items&currency=EUR', $link);
pin('a currency with none has no link', 0, test_html_xpath($html)->query('//tr[td[@data-col-name="Currency"]/strong="GBP"]//td[@data-col-name="Listings"]/a')->length);
$order = array_map(static fn (DOMNode $n): string => trim($n->textContent), iterator_to_array(test_html_xpath($html)->query('//table[contains(@class,"cur-table")]//td[@data-col-name="Currency"]/strong')));
pin('the site currency is listed first, then the most used', array('USD', 'EUR', 'GBP', 'JPY'), $order);
check('the site currency row is tagged', str_contains($cell($html, 'USD', 'Currency'), 'Site currency'));
check('no warning while the site currency has an online method', test_html_xpath($html)->query('//div[contains(@class,"money-note")]')->length === 0);
$admin->query("UPDATE {$p}t_currency SET b_enabled = 0 WHERE pk_c_code = 'GBP'");
$refresh();
$admin->query("UPDATE {$p}t_item SET fk_c_currency_code = 'GBP' WHERE pk_i_id = $thr");
$refresh();
$sub = static fn (string $html, string $code): string => trim(test_html_xpath($html)->query('//tr[td[@data-col-name="Currency"]/strong="' . $code . '"]//td[@data-col-name="Offered to sellers"]//span[contains(@class,"cur-sub")]')->item(0)?->textContent ?? '');
pin('a switched-off currency a listing still uses says so', '1 listing keeps it.', $sub(currencies()['html'], 'GBP'));
pin('an on currency says nothing', '', $sub(currencies()['html'], 'EUR'));

harness_section('the listings list');
$items = static function (array $query): array {
    $table = new ItemsDataTable();
    $table->table($query + array('sort' => 'date', 'direction' => 'desc'));
    $titles = array_map(static fn (array $row): string => (string) ($row['s_title'] ?? $row['title'] ?? ''), $table->rawRows());
    sort($titles);

    return array('titles' => $titles);
};
pin('the listings list filtered by a currency shows only its listings', array(array('Euro car'), array('Dollar car')), array($items(array('currency' => 'EUR'))['titles'], $items(array('currency' => 'usd'))['titles']));
pin('with no filter it shows all of them', array('Dollar car', 'Euro car', 'Second euro car'), $items(array())['titles']);
pin('a value that is not a currency code is not a filter', array('Dollar car', 'Euro car', 'Second euro car'), $items(array('currency' => "EUR' AND 1=0 -- "))['titles']);
pin('and shows no chip', array(), ItemsDataTable::filterChips(array('currency' => "EUR' AND 1=0 -- "), static fn (string $id): string => $id));
$chips = ItemsDataTable::filterChips(array('currency' => 'EUR'), static fn (string $id): string => $id);
pin('the filter shows as a chip that drops it', array(array('label' => 'Currency', 'value' => 'EUR', 'url' => $base . '?page=items')), $chips);

harness_section('no online method');
$set(array('currency' => 'JPY'));
$refresh();
$notes = static fn (string $html): array => array_map(static fn (DOMNode $n): string => trim(preg_replace('/\s+/', ' ', $n->textContent)), iterator_to_array(test_html_xpath($html)->query('//div[contains(concat(" ", @class, " ")," money-note ")][contains(@class,"is-warn")]')));
$gone = $notes(currencies()['html']);
pin('classifieds, fees on: the note names the currency and who cannot pay', array('No online payment method takes JPY. Sellers cannot pay. Payment methods'), $gone);
$set(array('billing_enabled' => '0'));
pin('with billing off there is no note', array(), $notes(currencies()['html']));
$set(array('billing_enabled' => '1', 'billing_currency' => 'USD'));
$refresh();
pin('the note follows the fees currency, not the site currency', array(), $notes(currencies()['html']));
$set(array('currency' => 'USD', 'billing_currency' => ''));
$refresh();

harness_section('the payment methods tab');
$methodsTab = static function (): array {
    $r     = test_admin_request(static fn () => (new CAdminSettingsBilling())->doModel(), 'settings', 'billing', array(), array('tab' => 'methods'));
    $cells = array();
    foreach (test_html_xpath($r['html'])->query('//table//tr[td]') as $tr) {
        $tds = $tr->getElementsByTagName('td');
        $cells[trim($tds->item(1)->textContent) === '' ? '' : preg_replace('/\s+/', ' ', trim($tds->item(1)->textContent))] = trim($tds->item(3)->textContent);
    }

    return array('cells' => $cells, 'html' => $r['html']);
};
$tab = $methodsTab();
pin('each method says whether it takes the fees currency', array('Bank transfer offline' => 'Takes USD', 'Usdpay usdpay' => 'Takes USD', 'Eurpay eurpay' => 'Does not take USD'), $tab['cells']);
check('the column is headed for the fees currency in classifieds', str_contains($tab['html'], '>Fees currency<'));
$set(array('billing_currency' => 'EUR'));
$refresh();
pin('it follows the fees currency', array('Bank transfer offline' => 'Takes EUR', 'Usdpay usdpay' => 'Does not take EUR', 'Eurpay eurpay' => 'Takes EUR'), $methodsTab()['cells']);
$set(array('billing_currency' => ''));
$refresh();

harness_section('a shop');
$mode('shop');
$set(array('currency' => 'USD', 'billing_currency' => 'GBP'));
$refresh();
$r    = currencies();
$cols = array_map(static fn (DOMNode $n): string => trim($n->textContent), iterator_to_array(test_html_xpath($r['html'])->query('//table[contains(@class,"cur-table")]//th')));
pin('the table has one currency, no "Offered to sellers" column, and counts products', array('', 'Currency', 'Symbol', 'Decimals', 'Products', 'Payment methods'), $cols);
check('there is no switch to post', test_html_xpath($r['html'])->query('//input[@name="type"][@value="offer"] | //input[@data-offer-switch]')->length === 0);
check('and no fees field', !$hasField($r['html'], 'billing_currency'));
currencies(array(), array('type' => 'money', 'currency' => 'USD', 'billing_currency' => 'JPY'));
pin('posting a fees currency changes nothing', 'GBP', $pref('billing_currency'));
$refresh();
check('the fees currency that applies is the site currency', CurrencyService::feesCode() === 'USD');
$products = $notes($r['html']);
pin('products priced outside the site currency are counted per currency, with a link to them', array(true, true), array(
    in_array('1 product is priced in EUR, not the site currency. A cart cannot mix currencies. Show the product', $products, true),
    test_html_xpath($r['html'])->query('//div[contains(@class,"money-note")]//a[@href="' . $base . '?page=items&currency=EUR"]')->length === 1,
));
$set(array('billing_offline_enabled' => '1', 'billing_offline_instructions' => 'Pay to account 1.'));
$byHand = currencies()['html'];
$set(array('billing_offline_enabled' => '0'));
pin('only the site currency row names the methods paid by hand', array('Also Bank transfer', ''), array(
    strstr($cell($byHand, 'USD', 'Payment methods'), 'Also ') ?: '',
    strstr($cell($byHand, 'EUR', 'Payment methods'), 'Also ') ?: '',
));
$oneNote = static fn (string $html): string => trim(preg_replace('/\s+/', ' ', test_html_xpath($html)->query('//div[@id="one-currency-note"]')->item(0)?->textContent ?? ''));
check('a shop whose stored billing currency is another is told payments now use the site currency', str_starts_with($oneNote($r['html']), 'Payments now use the site currency, USD This shop had a separate billing currency, GBP.'), $oneNote($r['html']));
$r = currencies(array(), array('type' => 'note_seen'), false);
pin('"Got it" without the token is refused', array(array('error:Probable invalid request.'), true), array($r['messages'], $oneNote(currencies()['html']) !== ''));
$r = currencies(array(), array('type' => 'note_seen'));
pin('"Got it" hides the note and goes back to the screen', array($list, ''), array($r['redirect'], $oneNote(currencies()['html'])));
$set(array('billing_currency' => 'JPY'));
check('a different stored billing currency brings it back', $oneNote(currencies()['html']) !== '');
$set(array('billing_currency' => 'USD'));
pin('no note when the stored billing currency is the site currency', '', $oneNote(currencies()['html']));
$set(array('billing_currency' => 'GBP'));
$set(array('currency' => 'JPY'));
$refresh();
$products = $notes(currencies()['html']);
check('a shop whose site currency no online method takes is told', str_starts_with($products[0] ?? '', 'No online payment method takes JPY. Shoppers '), json_encode($products));
$tab = $methodsTab();
pin('the methods tab follows the site currency in a shop', array('Usdpay usdpay' => 'Does not take JPY', 'Eurpay eurpay' => 'Does not take JPY'), array_diff_key($tab['cells'], array('Bank transfer offline' => 1, 'Cash on delivery cod' => 1)));
check('...is headed for it, and carries the note', str_contains($tab['html'], '>Site currency<') && str_contains($tab['html'], 'money-note'));
$set(array('currency' => 'USD', 'billing_currency' => ''));
$mode('classifieds');
$refresh();

$set(array('billing_currency' => 'GBP'));
pin('a classifieds site has no such note', '', $oneNote(currencies()['html']));
$set(array('billing_currency' => ''));

harness_section('general settings and pricing');
$main = test_admin_request(static fn () => (new CAdminSettingsMain())->doModel(), 'settings', '');
check('Main settings no longer has the currency select', !$hasField($main['html'], 'currency') && !str_contains($main['html'], 'id="currency_admin"'));
pin('and links to the Currencies screen, naming the site currency', array(1, true), array(
    test_html_xpath($main['html'])->query('//a[@href="' . $list . '"]')->length,
    str_contains($main['html'], '<strong>USD</strong>'),
));
$post = array('pageTitleen_US' => 'Test', 'contactEmail' => 'owner@example.test', 'language' => 'en_US', 'admin_language' => 'en_US', 'currency' => 'GBP', 'weekStart' => '0', 'timezone' => 'UTC', 'dateFormat' => 'Y/m/d', 'timeFormat' => 'H:i',
    'num_rss_items' => '25', 'max_latest_items_at_home' => '9', 'default_results_per_page' => '20', 'update_channel' => 'stable', 'site_mode' => 'classifieds');
$r = test_admin_request(static fn () => (new CAdminSettingsMain())->doModel(), 'settings', 'update', $post);
pin('a save of Main settings is accepted and leaves the site currency alone', array(array('ok:General settings have been updated'), 'USD'), array($r['messages'], $pref('currency')));
$pricing = test_admin_request(static fn () => (new CAdminSettingsBilling())->doModel(), 'settings', 'billing', array(), array('tab' => 'pricing'));
check('the Pricing tab has no currency box, and a link to Currencies', !$hasField($pricing['html'], 'billing_currency') && test_html_xpath($pricing['html'])->query('//a[@href="' . $list . '"]')->length === 1);

harness_section('on a demo site');
define('DEMO', true);
$before = array($enabled('EUR'), $pref('currency'));
pin('the switch is refused', array(array('warning:' . Demo::message()), $before), array(offer('EUR', false)['messages'], array($enabled('EUR'), $pref('currency'))));
$r = currencies(array(), array('type' => 'money', 'currency' => 'GBP', 'billing_currency' => ''));
pin('so is the money form', array(array('warning:' . Demo::message()), 'USD'), array($r['messages'], $pref('currency')));

harness_result();
