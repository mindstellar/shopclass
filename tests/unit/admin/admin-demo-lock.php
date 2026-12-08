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
 * A demo site (DEMO) refuses billing and shop settings, bank transfer details, plugin
 * settings pages, currencies (screen and API) and email templates, with the demo message.
 * The same saves work on a normal site, and an order action still works on a demo site.
 *
 * DB-backed.  Usage: php tests/unit/admin/admin-demo-lock.php
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

use mindstellar\billing\Order;
use mindstellar\billing\OrderStore;
use mindstellar\security\Demo;

$admin = api_admin_boot('osc_admin_demo_lock');
$p     = DB_TABLE_PREFIX;

seed_locale($admin);
seed_currency($admin);
$tom = seed_user($admin, 'tom', 'tom@example.test');
foreach (['language' => 'en_US', 'currency' => 'USD', 'billing_enabled' => '1', 'billing_currency' => 'USD', 'site_mode' => 'shop'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();

foreach (['_e' => 'echo $key;', '_n' => 'return $key;'] as $fn => $body) {
    if (!function_exists($fn)) {
        eval('function ' . $fn . '($key, $plural = "", $n = 0) { ' . $body . ' }');
    }
}
foreach ([
    'osc_admin_base_url'           => 'return "https://example.test/oc-admin/" . (func_get_args() !== [] && func_get_arg(0) ? "index.php" : "");',
    'osc_current_admin_locale'     => 'return "en_US";',
    'osc_current_admin_theme_path' => 'return "";',
    'osc_add_admin_submenu_page'   => 'return null;',
    'osc_locale_dec_point'         => 'return ".";',
    'osc_logged_admin_id'          => 'return 1;',
] as $fn => $body) {
    if (!function_exists($fn)) {
        eval('function ' . $fn . '(...$a) { ' . $body . ' }');
    }
}
foreach (['error', 'ok', 'warning', 'info'] as $kind) {
    if (!function_exists('osc_add_flash_' . $kind . '_message')) {
        eval('function osc_add_flash_' . $kind . '_message($msg, $section = "pubMessages") {'
             . '$GLOBALS["flashes"][] = "' . $kind . ':" . $msg; }');
    }
}
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSanitize.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hValidate.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hSettings.php';
require_once ABS_PATH . 'oc-includes/osclass/helpers/hUtils.php';

/** The base controller, stubbed: redirects are recorded and nothing is drawn. */
class AdminSecBaseModel
{
    protected $action;

    protected $page;

    public function doModel()
    {
    }

    public function isModerator()
    {
        return false;
    }

    public function redirectTo($url, $code = null)
    {
        $GLOBALS['redirects'][] = $url;
    }

    public function _exportVariableToView($key, $value)
    {
    }

    public function doView($view)
    {
        $GLOBALS['drawn'][] = $view;
    }

    /** The real guard's body: Demo decides, its message is flashed. */
    protected function refuseOnDemo($redirectUrl = null)
    {
        if (!Demo::active()) {
            return false;
        }
        osc_add_flash_warning_message(Demo::message(), 'admin');
        $this->redirectTo($redirectUrl ?? osc_admin_base_url(true));

        return true;
    }
}

/** One posted request to $class, with a valid CSRF token; returns the flashes. */
function drive(string $class, string $action, array $fields): array
{
    $csrf  = new \mindstellar\security\Csrf();
    $_GET  = [];
    $_POST = $_REQUEST = $fields + ['action' => $action, 'CSRFName' => $csrf->getCsrfTokenName(), 'CSRFToken' => $csrf->getCsrfTokenValue()];
    Params::init();
    $GLOBALS['flashes']   = [];
    $GLOBALS['redirects'] = [];
    $controller = (new ReflectionClass($class))->newInstanceWithoutConstructor();
    $prop       = new ReflectionProperty('AdminSecBaseModel', 'action');
    $prop->setValue($controller, $action);
    if ($class === 'CAdminPages' || $class === 'CAdminEmails') {
        $manager = new ReflectionProperty($class, $class === 'CAdminPages' ? 'pageManager' : 'emailManager');
        $manager->setValue($controller, Page::getInstance());
    }
    ob_start();
    $controller->doModel();
    ob_end_clean();

    return $GLOBALS['flashes'];
}

$pref = static function (string $name, string $section) use ($admin, $p): ?string {
    $r = $admin->query("SELECT s_value FROM {$p}t_preference WHERE s_section = '" . $admin->real_escape_string($section) . "' AND s_name = '" . $admin->real_escape_string($name) . "'");
    $row = $r ? $r->fetch_assoc() : null;

    return $row['s_value'] ?? null;
};
$currency = static function (string $code) use ($admin, $p): ?string {
    $r   = $admin->query("SELECT s_name FROM {$p}t_currency WHERE pk_c_code = '" . $admin->real_escape_string($code) . "'");
    $row = $r ? $r->fetch_assoc() : null;

    return $row['s_name'] ?? null;
};
$mailId = seed_exec($admin, "INSERT INTO {$p}t_pages (s_internal_name, b_indelible, dt_pub_date) VALUES ('email_demo_test', 1, NOW())", '', []);
$admin->query("INSERT INTO {$p}t_pages_description (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES ({$mailId}, 'en_US', 'Old subject', 'Old text')");
$subject = static function () use ($admin, $p, $mailId): string {
    $r = $admin->query("SELECT s_title FROM {$p}t_pages_description WHERE fk_i_pages_id = {$mailId} AND fk_c_locale_code = 'en_US'");

    return (string) ($r->fetch_assoc()['s_title'] ?? '');
};
$adminId = api_admin_seed_admin($admin, 'root');
$token   = api_admin_key($adminId);
$call    = api_admin_caller();

osc_register_settings_page('demo-lock-plugin', [
    'title'  => 'Demo lock plugin',
    'menu'   => 'plugins',
    'groups' => [['title' => 'Keys', 'fields' => [['type' => 'text', 'name' => 'api_secret', 'label' => 'Secret']]]],
]);

require_once ABS_PATH . 'oc-includes/osclass/classes/controller/admin/settings/CAdminSettingsBilling.php';
require_once ABS_PATH . 'oc-includes/osclass/classes/controller/admin/settings/CAdminSettingsCurrencies.php';
require_once ABS_PATH . 'oc-includes/osclass/classes/controller/admin/settings/CAdminSettingsCustom.php';
require_once ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdminEmails.php';
require_once ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdminPages.php';
require_once ABS_PATH . 'oc-includes/osclass/classes/controller/admin/CAdminBilling.php';

$mail = ['id' => (string) $mailId, 'en_US#s_title' => 'New subject', 'en_US#s_text' => 'New text'];

harness_section('a normal site saves');
drive('CAdminSettingsBilling', 'billing_offline_post', ['billing_offline_enabled' => '1', 'billing_offline_instructions' => 'IBAN ONE']);
pin('bank transfer details', 'IBAN ONE', $pref('billing_offline_instructions', 'osclass'));
drive('CAdminSettingsCustom', 'custom_post', ['id' => 'demo-lock-plugin', 'api_secret' => 'first']);
pin('a plugin settings page', 'first', $pref('api_secret', 'demo-lock-plugin'));
drive('CAdminSettingsCurrencies', 'currencies', ['type' => 'add_post', 'pk_c_code' => 'CHF', 's_name' => 'Franc', 's_description' => 'Fr']);
pin('a currency on the screen', 'Franc', $currency('CHF'));
pin('a currency through the API', '201 ', api_admin_code($call('POST', 'admin/currencies', ['code' => 'SEK', 'name' => 'Krona', 'symbol' => 'kr'], $token)));
drive('CAdminEmails', 'edit_post', $mail);
pin('an email template', 'New subject', $subject());

harness_section('a demo site refuses');
define('DEMO', true);
$refused = ['warning:' . Demo::message()];
pin('billing settings', $refused, drive('CAdminSettingsBilling', 'billing_offline_post', ['billing_offline_enabled' => '1', 'billing_offline_instructions' => 'IBAN TWO']));
pin('...and the bank details stay', 'IBAN ONE', $pref('billing_offline_instructions', 'osclass'));
pin('shop settings', $refused, drive('CAdminSettingsBilling', 'billing_shop_post', []));
pin('a plugin settings page', $refused, drive('CAdminSettingsCustom', 'custom_post', ['id' => 'demo-lock-plugin', 'api_secret' => 'second']));
pin('...and its value stays', 'first', $pref('api_secret', 'demo-lock-plugin'));
pin('adding a currency', $refused, drive('CAdminSettingsCurrencies', 'currencies', ['type' => 'add_post', 'pk_c_code' => 'NOK', 's_name' => 'Krone', 's_description' => 'kr']));
pin('...and none is added', null, $currency('NOK'));
pin('editing a currency', $refused, drive('CAdminSettingsCurrencies', 'currencies', ['type' => 'edit_post', 'pk_c_code' => 'CHF', 's_name' => 'Renamed', 's_description' => 'Fr']));
pin('deleting a currency', $refused, drive('CAdminSettingsCurrencies', 'currencies', ['type' => 'delete', 'code' => 'CHF']));
pin('...and it is unchanged', 'Franc', $currency('CHF'));
pin('the API add', '403 demo_site', api_admin_code($call('POST', 'admin/currencies', ['code' => 'NOK', 'name' => 'Krone', 'symbol' => 'kr'], $token)));
pin('the API edit', '403 demo_site', api_admin_code($call('PATCH', 'admin/currencies/CHF', ['name' => 'Renamed'], $token)));
pin('the API delete', '403 demo_site', api_admin_code($call('DELETE', 'admin/currencies/SEK', null, $token)));
pin('...and nothing changed', ['Franc', 'Krona', null], [$currency('CHF'), $currency('SEK'), $currency('NOK')]);
pin('an email template', $refused, drive('CAdminEmails', 'edit_post', ['en_US#s_title' => 'Demo subject'] + $mail));
pin('the same template through the pages editor', $refused, drive('CAdminPages', 'edit_post', ['id' => (string) $mailId, 'en_US#s_title' => 'Demo subject']));
pin('...and the subject stays', 'New subject', $subject());

harness_section('a demo site still runs orders');
$order = OrderStore::create($tom, 'offline', 5000000, 'USD', 0, ['_kind' => Order::KIND_GOODS, '_label' => 'Tee']);
$flash = drive('CAdminBilling', 'order_cancel', ['id' => (string) $order->getId()]);
pin('cancelling an order works', ['cancelled', false], [OrderStore::find($order->getId())->getStatus(), in_array('warning:' . Demo::message(), $flash, true)]);

exit(harness_result());
