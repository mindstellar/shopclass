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
 * The public listing actions on hidden and held listings: the page, contact and share answer 404
 * to whoever may not see it, the owner's delete link needs the CSRF token, only the owner deletes
 * a photo, the e-mail activation link and an edit of a listing waiting for payment.
 *
 * Usage:  php tests/models/listing/item-public-actions.php      (standalone, own scratch database)
 *         php tests/run-models.php item-public-actions  (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
ob_start();
require_once __DIR__ . '/../../lib/stops-at-redirect.php';

$admin = api_admin_boot('osc_models_item_public_actions');
scratchdb_pin_site_mode($admin, 'classifieds');
$p = DB_TABLE_PREFIX;

$set = static function (string $key, string $value): void {
    Preference::getInstance()->replace($key, $value);
    scratchdb_forget_cache();
    osc_reset_preferences();
};
$col = static fn (string $sql) => $admin->query($sql)->fetch_row()[0];

/** The real listing controller with the template only named. */
final class PublicItem extends CWebItem
{
    use StopsAtRedirect;

    public function doView($file)
    {
        $GLOBALS['view'] = $file;
    }
}

/**
 * One request to the listing controller as $userId (null: signed out), with a good CSRF token,
 * a bad one or none.
 *
 * @return array{redirect:string, messages:list<string>, view:?string}
 */
function item_request(?int $userId, string $method, array $get, array $post = array(), string $token = 'none'): array
{
    test_sign_in_user($userId === null ? null : User::getInstance()->findByPrimaryKey($userId));
    $_SERVER['REMOTE_ADDR'] = '10.0.0.9';
    $GLOBALS['view']        = null;
    View::getInstance()->_exportVariableToView('item', 'not set');
    $done = test_public_request(static fn () => (new PublicItem())->doModel(), $get, $method === 'POST' ? $post : null, $token);

    return array('redirect' => $done['redirect'], 'messages' => $done['messages'], 'view' => $GLOBALS['view']);
}

seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$owner    = seed_user($admin, 'olga', 'olga@example.test');
$stranger = seed_user($admin, 'stan', 'stan@example.test');
$cat      = seed_category($admin);
$live     = seed_item($admin, $cat, $owner, 'Live bike');
$spam     = seed_item($admin, $cat, $owner, 'Spam bike');
$admin->query("UPDATE {$p}t_item SET b_spam = 1 WHERE pk_i_id = $spam");
$set('enabled_users', '1');
$set('enable_send_friend', '1');
$set('reg_user_can_contact', '0');
$set('reg_user_can_send_friend', '0');
$set('enabled_messaging', '0');
$counted = array();
osc_add_filter('count_view_on_render', static function ($count, array $item) use (&$counted) {
    $counted[] = (int) $item['pk_i_id'];

    return false;
});

harness_section('a hidden listing\'s page');
$r = item_request(null, 'GET', array('page' => 'item', 'id' => $spam));
pin('a spam listing is a 404 to the public', array('404', 'not set'), array($r['redirect'], View::getInstance()->_get('item')));
pin('...and is not counted as a view', array(), $counted);
$r = item_request($stranger, 'GET', array('page' => 'item', 'id' => $spam));
pin('...and to another user', '404', $r['redirect']);
$r = item_request($owner, 'GET', array('page' => 'item', 'id' => $spam));
pin('the owner sees it, with the notice', array('', $spam), array($r['redirect'], (int) (View::getInstance()->_get('item')['pk_i_id'] ?? 0)));
check('...once', count($r['messages']) === 1, implode('|', $r['messages']));
$r = item_request($owner, 'GET', array('id' => $spam, 'page' => 'item'));
pin('a moved address is sent on with no notice kept for the next page', array(osc_item_url_ns($spam), array()), array($r['redirect'], $r['messages']));
$r = item_request(null, 'GET', array('page' => 'item', 'id' => $live));
pin('a live listing is shown and counted', array('', array($live)), array($r['redirect'], $counted));

harness_section('contact and share refuse a hidden listing');
$asks = array(
    'send_friend'      => array('GET', 'none'),
    'send_friend_post' => array('POST', 'good'),
    'contact'          => array('GET', 'none'),
    'contact_post'     => array('POST', 'good'),
);
foreach ($asks as $action => [$method, $token]) {
    $fields = $method === 'POST' ? array('id' => $spam, 'yourName' => 'Ann', 'yourEmail' => 'ann@example.test', 'friendName' => 'Bo', 'friendEmail' => 'bo@example.test', 'message' => 'Look') : array();
    $r      = item_request(null, $method, array('page' => 'item', 'action' => $action, 'id' => $spam), $fields, $token);
    pin("$action is a 404 before the listing reaches the page", array('404', 'not set'), array($r['redirect'], View::getInstance()->_get('item')));
}
$r = item_request(null, 'GET', array('page' => 'item', 'action' => 'contact', 'id' => $live));
pin('the contact form of a live listing draws', array('', $live), array($r['redirect'], (int) (View::getInstance()->_get('item')['pk_i_id'] ?? 0)));

harness_section('deleting a listing');
$gone   = static fn (int $id): bool => (int) $col("SELECT COUNT(*) FROM {$p}t_item WHERE pk_i_id = $id") === 0;
$doomed = seed_item($admin, $cat, $owner, 'Old lamp');
$r      = item_request($owner, 'GET', array('page' => 'item', 'action' => 'item_delete', 'id' => $doomed), array(), 'bad');
pin('the owner\'s link with a bad token is refused for the token', array('error:' . _m('Invalid CSRF token.'), false), array($r['messages'][0] ?? '', $gone($doomed)));
$r = item_request($owner, 'GET', array('page' => 'item', 'action' => 'item_delete', 'id' => $doomed), array(), 'good');
pin('...and with the token it deletes', array(osc_user_list_items_url(), true), array($r['redirect'], $gone($doomed)));
$doomed = seed_item($admin, $cat, null, 'Guest lamp');
$secret = (string) $col("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $doomed");
$r      = item_request(null, 'GET', array('page' => 'item', 'action' => 'item_delete', 'id' => $doomed, 'secret' => $secret));
pin('the secret link of a guest listing deletes with no token', array(osc_base_url(), true), array($r['redirect'], $gone($doomed)));
$doomed = seed_item($admin, $cat, $owner, 'Blue lamp');
$r      = item_request($stranger, 'GET', array('page' => 'item', 'action' => 'item_delete', 'id' => $doomed), array(), 'good');
pin('another user\'s link with a good token deletes nothing', array(array('error:' . _m("The listing you are trying to delete couldn't be deleted")), osc_base_url(), false), array($r['messages'], $r['redirect'], $gone($doomed)));

harness_section('deleting a photo');
$photo   = seed_photo($admin, $live, array('s_name' => 'abc123'));
$other   = seed_photo($admin, $spam, array('s_name' => 'def456'));
$secret  = (string) $col("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $live");
$there   = static fn (int $id): bool => (int) $col("SELECT COUNT(*) FROM {$p}t_resource WHERE pk_i_id = $id") === 1;
$delete  = static fn (?int $as, int $id, int $item, string $code, string $secret = ''): array => item_request($as, 'GET', array(
    'page' => 'item', 'action' => 'deleteResources', 'id' => $id, 'item' => $item, 'code' => $code, 'secret' => $secret,
));
$r = $delete(null, $photo, $live, 'abc123');
pin('a signed-out visitor with the photo code is refused', array('error:' . _m("The listing doesn't belong to you"), true), array($r['messages'][0] ?? '', $there($photo)));
$r = $delete(null, $photo, $live, 'abc123', $secret);
pin('...even with the listing secret', array('error:' . _m("The listing doesn't belong to you"), true), array($r['messages'][0] ?? '', $there($photo)));
$r = $delete($stranger, $photo, $live, 'abc123');
pin('another user is refused', array('error:' . _m("The listing doesn't belong to you"), true), array($r['messages'][0] ?? '', $there($photo)));
$r = $delete($owner, $other, $live, 'def456');
pin('the owner cannot take a photo of another listing through this one', array('error:' . _m('The selected photo does not belong to you'), true), array($r['messages'][0] ?? '', $there($other)));
$r = $delete($owner, $photo, $live, 'abc123');
pin('the owner deletes it', array('ok:' . _m('The selected photo has been successfully deleted'), false), array($r['messages'][0] ?? '', $there($photo)));

harness_section('the activation link');
$waiting = seed_item($admin, $cat, null, 'Waiting lamp', 10.0, 0, 0);
$secret  = (string) $col("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $waiting");
$r       = item_request(null, 'GET', array('page' => 'item', 'action' => 'activate', 'id' => $waiting, 'secret' => $secret));
pin('a guest whose listing still waits for the admin is sent home, told why', array(osc_base_url(), 'warning:' . _m('The listing will be public once the admin has approved it'), '1'), array(
    $r['redirect'], $r['messages'][1] ?? '', $col("SELECT b_active FROM {$p}t_item WHERE pk_i_id = $waiting"),
));
$ready  = seed_item($admin, $cat, null, 'Ready lamp', 10.0, 0, 1);
$secret = (string) $col("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $ready");
$r      = item_request(null, 'GET', array('page' => 'item', 'action' => 'activate', 'id' => $ready, 'secret' => $secret));
pin('a guest whose listing goes live lands on it', osc_item_url_ns($ready), $r['redirect']);
$r = item_request(null, 'GET', array('page' => 'item', 'action' => 'activate', 'id' => $ready, 'secret' => 'wrong'));
pin('a wrong secret is a 404', '404', $r['redirect']);

harness_section('editing a listing that waits for payment');
$cars = seed_category($admin, 'Cars', $cat, 'en_US', 1, 30);
$held = seed_item($admin, $cars, $owner, 'Held bike', 10.0, 0, 0);
$admin->query("UPDATE {$p}t_item SET dt_first_pub_date = NULL WHERE pk_i_id = $held");
$set('moderate_admin_edit', '1');
$r = item_request($owner, 'POST', array('page' => 'item', 'action' => 'item_edit_post'), array(
    'id' => $held, 'secret' => $col("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $held"), 'catId' => (string) $cars, 'countryId' => 'US', 'country' => 'United States', 'region' => 'Texas', 'city' => 'Austin',
    'title' => array('en_US' => 'Held bike, red'), 'description' => array('en_US' => 'A red bike that waits for its payment.'),
    'price' => '12', 'contactName' => 'Olga', 'contactEmail' => 'olga@example.test',
), 'good');
pin('the seller goes back to the pay step, not the moderation line', array(osc_billing_publish_url($held), array('info:' . _m('Your changes are saved. Pay for the listing to publish it.'))), array($r['redirect'], $r['messages']));
pin('...with the edit saved', 'Held bike, red', $col("SELECT s_title FROM {$p}t_item_description WHERE fk_i_item_id = $held"));

harness_section('deleting a photo from the edit form script');
// Last: the AJAX controller makes a refused CSRF token end the request.
$photo = seed_photo($admin, $live, array('s_name' => 'ghi789'));
$ajax  = static function (?int $as, int $id, string $code, int $item) use ($live): array {
    test_sign_in_user($as === null ? null : User::getInstance()->findByPrimaryKey($as));
    $_GET = $_REQUEST = array('page' => 'ajax', 'action' => 'delete_image', 'id' => $id, 'item' => $item, 'code' => $code);
    $_POST = array();
    Params::init();

    return (array) json_decode(html_of(static fn () => (new CWebAjax())->doModel()), true);
};
pin('a signed-out visitor with the photo code is refused', array(_m("The listing doesn't belong to you"), true), array($ajax(null, $photo, 'ghi789', $live)['msg'] ?? null, $there($photo)));
pin('another user is refused', array(_m("The listing doesn't belong to you"), true), array($ajax($stranger, $photo, 'ghi789', $live)['msg'] ?? null, $there($photo)));
pin('the owner cannot take a photo of another listing through this one', array('false', true), array($ajax($owner, $other, 'def456', $live)['success'] ?? null, $there($other)));
pin('the owner deletes it', array('true', false), array($ajax($owner, $photo, 'ghi789', $live)['success'] ?? null, $there($photo)));

$result = harness_result();
ob_end_flush();
exit($result);
