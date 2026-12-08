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
 * The "Your listing is approved" e-mail: an admin approving a listing that waited for
 * moderation mails its owner once; nothing else does.
 *
 * Usage:  php tests/models/listing/listing-approved-mail.php       (standalone, own scratch database)
 *         php tests/run-models.php listing-approved-mail   (as part of the suite)
 */

require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\mail\event\MailComposing;
use mindstellar\moderation\ListingModeration;
use PHPMailer\PHPMailer\PHPMailer;

$admin = api_admin_boot('osc_models_listing_approved_mail');
scratchdb_pin_site_mode($admin, 'classifieds');
if (!function_exists('osc_item_map_type')) {
    require_once ABS_PATH . 'oc-includes/osclass/helpers/hItems.php';
}
if (!function_exists('osc_item_url_from_item')) {
    function osc_item_url_from_item($item, $locale = '')
    {
        return 'https://shop.test/item/' . (int) $item['pk_i_id'];
    }
}
$p   = DB_TABLE_PREFIX;
$en  = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat = seed_category($admin, 'Cars', seed_category($admin, 'Vehicles', null, $en), $en);
$sue = seed_user($admin, 'sue', 'sue@example.test');
foreach (['moderate_items' => '0', 'moderate_admin_post' => '0', 'items_wait_time' => '0', 'language' => 'en_US', 'enabled_users' => '1',
    'contactEmail' => 'owner@shop.test', 'title_character_length' => '100', 'description_character_length' => '5000'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.72';
foreach (['osc_get_domain' => 'shop.test', 'osc_mailserver_name_from' => '', 'osc_mailserver_mail_from' => 'noreply@shop.test', 'osc_themes_path' => ABS_PATH . 'oc-content/themes/', 'osc_theme' => ''] as $fn => $value) {
    if (!function_exists($fn)) {
        eval('function ' . $fn . '() { return ' . var_export($value, true) . '; }');
    }
}
require_once ABS_PATH . 'oc-includes/osclass/functions.php';
(require ABS_PATH . 'oc-includes/osclass/installer/migrations/0095_item_approved_mail.php')->up(\mindstellar\database\Connection::getInstance());

/** A mailer that keeps the approval mails it would have sent. */
final class ApprovedMailRecorder extends PHPMailer
{
    /** @var array<int,array<string,string>> */
    public static array $sent = [];

    public function send()
    {
        if (str_contains($this->Subject, 'is approved')) {
            self::$sent[] = ['to' => (string) ($this->getToAddresses()[0][0] ?? ''), 'subject' => $this->Subject, 'body' => $this->Body];
        }

        return true;
    }
}
osc_add_filter('init_send_mail', static fn ($mail) => new ApprovedMailRecorder(true));
$hooked = 0;
osc_add_hook('item_approved', static function () use (&$hooked): void {
    $hooked++;
});

$service = new ListingService();
$post    = static function (Actor $a, string $email, string $title) use ($service, $cat): int {
    $form = [
        'catId'        => (string) $cat,
        'countryId'    => 'US',
        'country'      => 'United States',
        'region'       => 'Texas',
        'city'         => 'Austin',
        'title'        => ['en_US' => $title],
        'description'  => ['en_US' => 'A small red car, one owner, full service history.'],
        'price'        => '1500',
        'contactName'  => 'Guest Gil',
        'contactEmail' => $email,
    ];

    return $service->create(ListingInput::fromArray($form, $a, true), $a, false)->id();
};
$guest      = Actor::guest('192.0.2.72');
$moderation = ListingModeration::make();
$approve    = static fn (int $id, string $action = 'activate'): bool => $moderation->apply($action, $id, 1, '');
$state      = static fn (int $id): array => array_map('intval', array_values((array) $admin->query("SELECT b_enabled, b_active FROM {$p}t_item WHERE pk_i_id = $id")->fetch_assoc()));
$sent       = static function (): array {
    $mails                      = ApprovedMailRecorder::$sent;
    ApprovedMailRecorder::$sent = [];

    return $mails;
};
$setPref = static function (string $key, string $value): void {
    osc_set_preference($key, $value, 'osclass', $key === 'moderate_items' ? 'INTEGER' : 'BOOLEAN');
    osc_reset_preferences();
};

harness_section('an admin approves a guest listing');
$gil = $post($guest, 'gil@example.test', 'Red <b>hatchback</b>');
pin('it waits for moderation', [1, 0], $state($gil));
check('the approval changes it', $approve($gil));
$mails = $sent();
pin('one mail goes out', 1, count($mails));
pin('to the guest owner', 'gil@example.test', $mails[0]['to'] ?? '');
check('the subject names the site', str_contains($mails[0]['subject'] ?? '', 'is approved'));
check('the body has the escaped title, the name and the link', str_contains($mails[0]['body'] ?? '', '>Red hatchback</a>') && str_contains($mails[0]['body'] ?? '', 'Hi Guest Gil') && str_contains($mails[0]['body'] ?? '', 'https://shop.test/item/' . $gil), $mails[0]['body'] ?? '');
pin('item_approved fired once', 1, $hooked);

harness_section('once per approval');
$approve($gil, 'deactivate');
$approve($gil);
pin('re-activating a listing that was live sends nothing', 0, count($sent()));
pin('nor fires item_approved again', 1, $hooked);

harness_section('a registered owner');
$sueItem = $post(Actor::user($sue, '192.0.2.72'), 'sue@example.test', 'Blue van');
pin('waits too', [1, 0], $state($sueItem));
$approve($sueItem);
pin('and is told, the same way', ['sue@example.test'], array_column($sent(), 'to'));

harness_section('the owner confirms by e-mail');
$own = $post($guest, 'own@example.test', 'Green bike');
$secret = (string) $admin->query("SELECT s_secret FROM {$p}t_item WHERE pk_i_id = $own")->fetch_row()[0];
check('the owner activates it', $service->activate($own, $secret) === true);
pin('no approval mail', 0, count($sent()));
$approve($own, 'deactivate');
$approve($own);
pin('nor when an admin re-activates it later', 0, count($sent()));

harness_section('moderation off');
$off = $post($guest, 'off@example.test', 'Grey truck');
$setPref('moderate_items', '-1');
$approve($off);
pin('an approval sends nothing', 0, count($sent()));
$live = $post($guest, 'live@example.test', 'White car');
pin('a new listing is live at once', [1, 1], $state($live));
$approve($live, 'deactivate');
$approve($live);
pin('and its re-activation sends nothing', 0, count($sent()));
$setPref('moderate_items', '0');

harness_section('the owner switch off');
$quiet = $post($guest, 'quiet@example.test', 'Black car');
$setPref('notify_item_approved', '0');
check('the helper reads it', !osc_notify_item_approved());
$approve($quiet);
pin('with the switch off, an approval sends nothing', 0, count($sent()));
$setPref('notify_item_approved', '1');

harness_section('held for admin moderation');
$setPref('moderate_items', '-1');
$setPref('moderate_admin_post', '1');
$held = $post($guest, 'held@example.test', 'Yellow car');
pin('it is held: active, not enabled', [0, 1], $state($held));
$approve($held, 'enable');
pin('enabling it is the approval', ['held@example.test'], array_column($sent(), 'to'));
$approve($held, 'disable');
$approve($held, 'enable');
pin('a later unblock sends nothing', 0, count($sent()));

harness_section('waiting for both');
$setPref('moderate_items', '0');
$both = $post($guest, 'both@example.test', 'Pink car');
pin('held and not confirmed', [0, 0], $state($both));
$approve($both, 'enable');
pin('unblocking alone does not put it live: no mail', 0, count($sent()));
$approve($both);
pin('the activation that puts it live sends one', ['both@example.test'], array_column($sent(), 'to'));
$both2 = $post($guest, 'both2@example.test', 'Brown car');
$moderation->applyFlags($both2, ['blocked' => false, 'active' => true], 1, '');
pin('both flags at once, as the API sets them, send one', ['both2@example.test'], array_column($sent(), 'to'));

harness_section('the template');
pin('a mail kind with its old text hooks', true, in_array('email_item_approved_title', MailComposing::legacyNames(), true));
pin('the migration added the editable row once', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_pages WHERE s_internal_name = 'email_item_approved'")->fetch_row()[0]);
(require ABS_PATH . 'oc-includes/osclass/installer/migrations/0095_item_approved_mail.php')->up(\mindstellar\database\Connection::getInstance());
pin('and a re-run adds nothing', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id WHERE g.s_internal_name = 'email_item_approved' AND d.fk_c_locale_code = 'en_US'")->fetch_row()[0]);

exit(harness_result());
