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
 * A member's edit held for the admin's approval mails the admins once; an edit that is not
 * held, or the admin's own edit, mails nobody. The listing page then repeats no second notice.
 *
 * Usage:  php tests/models/listing-held-edit-mail.php        (standalone, own scratch database)
 *         php tests/run-models.php listing-held-edit-mail    (as part of the suite)
 */

require_once __DIR__ . '/../lib/harness.php';
require_once __DIR__ . '/../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use PHPMailer\PHPMailer\PHPMailer;

$admin = api_admin_boot('osc_models_listing_held_edit_mail');
scratchdb_pin_site_mode($admin, 'classifieds');
$p  = DB_TABLE_PREFIX;
$en = seed_locale($admin);
seed_currency($admin);
seed_country($admin, 'US', 'United States');
$cat    = seed_category($admin, 'Cars', seed_category($admin, 'Vehicles', null, $en), $en);
$seller = seed_user($admin, 'sue', 'sue@example.test');
$admin->query("DELETE FROM {$p}t_admin");
seed_exec($admin, "INSERT INTO {$p}t_admin (s_name, s_username, s_password, s_email, b_moderator) VALUES ('Boss', 'boss', ?, 'boss@example.test', 0)", 's', array(str_repeat('x', 60)));
$bossId = (int) $admin->insert_id;
foreach (['moderate_items' => '-1', 'moderate_admin_post' => '0', 'items_wait_time' => '0', 'language' => 'en_US', 'enabled_users' => '1'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.72';

foreach (['osc_item_title' => 'helpers/hItems.php', 'osc_add_flash_ok_message' => 'helpers/hMessages.php', 'osc_sendMail' => 'utils.php', 'fn_email_admin_new_item' => 'emails.php'] as $fn => $file) {
    if (!function_exists($fn)) {
        require_once ABS_PATH . 'oc-includes/osclass/' . $file;
    }
}
foreach (['osc_get_domain' => 'shop.test', 'osc_mailserver_name_from' => '', 'osc_mailserver_mail_from' => 'noreply@shop.test', 'osc_themes_path' => ABS_PATH . 'oc-content/themes/', 'osc_theme' => ''] as $fn => $value) {
    if (!function_exists($fn)) {
        eval('function ' . $fn . '() { return ' . var_export($value, true) . '; }');
    }
}

if (!function_exists('osc_item_admin_edit_url')) {
    function osc_item_admin_edit_url($id)
    {
        return 'https://shop.test/oc-admin/index.php?page=items&action=item_edit&id=' . $id;
    }
}
if (!function_exists('osc_item_activate_url')) {
    function osc_item_activate_url($secret = '', $id = '')
    {
        return 'https://shop.test/index.php?page=item&action=activate&id=' . $id;
    }
}

/** A mailer that keeps what it would have sent. */
final class HeldEditMailRecorder extends PHPMailer
{
    /** @var array<int,array<string,string>> */
    public static array $sent = [];

    public function send()
    {
        $to           = $this->getToAddresses();
        self::$sent[] = ['to' => (string) ($to[0][0] ?? ''), 'subject' => $this->Subject, 'body' => $this->Body];

        return true;
    }
}
osc_add_filter('init_send_mail', static fn ($mail) => new HeldEditMailRecorder(true));

$migration = require ABS_PATH . 'oc-includes/osclass/installer/migrations/0101_admin_edited_item_mail.php';
$migration->up(\mindstellar\database\Connection::getInstance());
$migration->up(\mindstellar\database\Connection::getInstance());
$stored = $admin->query("SELECT d.s_title, d.s_text FROM {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id WHERE g.s_internal_name = 'email_admin_edited_item' AND d.fk_c_locale_code = 'en_US'")->fetch_row();
pin('the migration writes the text a new install gets', array_values(Page::bundledEmailTemplates()['email_admin_edited_item'] ?? []), $stored);
pin('the migration adds the template once', 1, (int) $admin->query("SELECT COUNT(*) FROM {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id WHERE g.s_internal_name = 'email_admin_edited_item' AND d.fk_c_locale_code = 'en_US'")->fetch_row()[0]);

$service = new ListingService();
$member  = Actor::user($seller, '192.0.2.72');
$boss    = Actor::admin($bossId, '192.0.2.72');
$form    = [
    'catId' => (string) $cat, 'countryId' => 'US', 'country' => 'United States', 'region' => 'Texas', 'city' => 'Austin',
    'address' => '1 Main Street', 'title' => ['en_US' => 'Blue sedan'],
    'description' => ['en_US' => 'A blue sedan with one owner and a full service history.'], 'price' => '900',
    'contactName' => 'Sue', 'contactEmail' => 'sue@example.test', 'contactPhone' => '5550199',
];
$id   = $service->create(ListingInput::fromArray($form, $member, true), $member)->id();
$edit = static function (Actor $actor, string $title) use ($service, $form, $id, $admin, $p): void {
    $admin->query("UPDATE {$p}t_item SET b_enabled = 1, b_active = 1 WHERE pk_i_id = $id");
    HeldEditMailRecorder::$sent = [];
    $service->update(ListingInput::fromArray(['id' => (string) $id, 'title' => ['en_US' => $title]] + $form, $actor, false), $actor);
};
$set = static function (string $name, string $value): void {
    osc_set_preference($name, $value, 'osclass', 'BOOLEAN');
    osc_reset_preferences();
};

harness_section('a held edit mails the admins');
$set('notify_new_item', '1');
$set('moderate_admin_edit', '1');
$edit($member, 'Blue sedan, new tyres');
pin('one mail goes out', 1, count(HeldEditMailRecorder::$sent));
$mail = HeldEditMailRecorder::$sent[0] ?? ['to' => '', 'subject' => '', 'body' => ''];
pin('to the admin', 'boss@example.test', $mail['to']);
check('saying it waits for approval', str_contains($mail['subject'], 'waits for your approval'));
check('with the edited title and the admin edit link', str_contains($mail['body'], 'Blue sedan, new tyres') && str_contains($mail['body'], 'page=items') && str_contains($mail['body'], 'id=' . $id));
pin('and the listing is hidden', '0', (string) $admin->query("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0]);

harness_section('no mail when the edit is not held');
$set('moderate_admin_edit', '0');
$edit($member, 'Blue sedan, sold soon');
pin('an edit that goes live sends nothing', 0, count(HeldEditMailRecorder::$sent));
$set('moderate_admin_edit', '1');
$edit($boss, 'Blue sedan, checked');
pin('the admin\'s own edit sends nothing', 0, count(HeldEditMailRecorder::$sent));
$set('notify_new_item', '0');
$edit($member, 'Blue sedan, quiet');
pin('with listing notices off a held edit sends nothing', 0, count(HeldEditMailRecorder::$sent));

harness_section('the listing page after a held edit');
$notice = static function (array $item): array {
    $web = (new ReflectionClass(CWebItem::class))->newInstanceWithoutConstructor();
    (new ReflectionMethod(CWebItem::class, 'flashStatusNotice'))->invoke($web, $item);
    $queued = Session::getInstance()->_getMessage('pubMessages');
    Session::getInstance()->_dropMessage('pubMessages');

    return is_array($queued) ? array_column($queued, 'msg') : [];
};
$held  = (array) Item::getInstance()->findByPrimaryKey($id);
$saved = _m('Your listing will be published after an admin approves the changes.');
Session::getInstance()->_dropMessage('pubMessages');
osc_add_flash_ok_message($saved);
pin('the save\'s message is the only one', [$saved], $notice($held));
pin('opened later, the page still says it waits', 1, count($notice($held)));

exit(harness_result());
