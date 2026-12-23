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
 * Usage:  php tests/models/listing/listing-held-edit-mail.php   (standalone, own scratch database)
 *         php tests/run-models.php listing-held-edit-mail          (as part of the suite)
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';
require_once __DIR__ . '/../../lib/mail-recorder.php';

if (api_admin_isolated(__FILE__)) {
    return;
}

use mindstellar\auth\Actor;
use mindstellar\category\CategoryService;
use mindstellar\form\FormSettings;
use mindstellar\listing\form\ListingForm;
use mindstellar\listing\ListingInput;
use mindstellar\listing\ListingService;
use mindstellar\listing\PhotoService;
use mindstellar\moderation\ListingApproval;
use mindstellar\moderation\ListingModeration;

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

test_record_mail();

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
    TestMailer::$sent = [];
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
pin('one mail goes out', 1, count(TestMailer::$sent));
$mail = TestMailer::$sent[0] ?? ['to' => '', 'subject' => '', 'body' => ''];
pin('to the admin', 'boss@example.test', $mail['to']);
check('saying it waits for approval', str_contains($mail['subject'], 'waits for your approval'));
check('with the edited title and the admin edit link', str_contains($mail['body'], 'Blue sedan, new tyres') && str_contains($mail['body'], 'page=items') && str_contains($mail['body'], 'id=' . $id));
pin('and the listing is hidden', '0', (string) $admin->query("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0]);

harness_section('no mail when the edit is not held');
$set('moderate_admin_edit', '0');
$edit($member, 'Blue sedan, sold soon');
pin('an edit that goes live sends nothing', 0, count(TestMailer::$sent));
$set('moderate_admin_edit', '1');
$edit($boss, 'Blue sedan, checked');
pin('the admin\'s own edit sends nothing', 0, count(TestMailer::$sent));
$set('notify_new_item', '0');
$edit($member, 'Blue sedan, quiet');
pin('with listing notices off a held edit sends nothing', 0, count(TestMailer::$sent));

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
Session::getInstance()->_setMessage('pubMessages', $saved, 'ok', true, 'listing:' . $id);
pin('the save\'s message is the only one', [$saved], $notice($held));
pin('opened later, the page still says it waits', 1, count($notice($held)));

harness_section('the admin is mailed only when the listing waits');
ListingForm::declare();
(new FormSettings())->saveRules('listing', 'photos', ['mode' => 'optional']);
$set('notify_new_item', '1');
$text = static fn () => $service->update(ListingInput::fromArray(['id' => (string) $id, 'title' => ['en_US' => 'Blue sedan, once more']] + $form, $member, false), $member);
$photo = static function () use ($id, $member): void {
    $file = UPLOADS_PATH . 'temp/' . bin2hex(random_bytes(6)) . '.png';
    imagepng(imagecreatetruecolor(40, 30), $file);
    $files = ['name' => ['a.png'], 'type' => ['image/png'], 'tmp_name' => [$file], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($file)]];
    check('the photo is stored', count((new PhotoService())->add($id, $files, $member)) === 1);
};
foreach (['numImages@items' => '9', 'maxSizeKb' => '2048', 'allowedExt' => 'png,jpg', 'dimThumbnail' => '240x200', 'dimPreview' => '480x340', 'dimNormal' => '640x480'] as $name => $value) {
    osc_set_preference($name, $value);
}
osc_reset_preferences();
$state = static fn (): array => [(string) $admin->query("SELECT b_enabled FROM {$p}t_item WHERE pk_i_id = $id")->fetch_row()[0], ListingApproval::why($id), count(TestMailer::$sent)];
foreach (['a text edit' => $text, 'a new photo' => $photo] as $what => $change) {
    $admin->query("UPDATE {$p}t_item SET b_enabled = 1 WHERE pk_i_id = $id");
    ListingApproval::drop($id);
    TestMailer::$sent = [];
    $change();
    pin("$what on a live listing: it waits, with a mail", ['0', 'edit', 1], $state());
    TestMailer::$sent = [];
    $change();
    pin("$what on a waiting edit: the same", ['0', 'edit', 1], $state());
    ListingApproval::await($id);
    TestMailer::$sent = [];
    $change();
    pin("$what on a waiting new listing: it keeps its reason, with a mail", ['0', 'post', 1], $state());
    ListingModeration::make()->apply('disable', $id, $bossId, '');
    TestMailer::$sent = [];
    $change();
    pin("$what on a blocked listing: it stays blocked, no mail", ['0', null, 0], $state());
}

harness_section('a photo added while the category is off');
$switch = static fn (bool $on) => CategoryService::make()->setEnabled($cat, $on, (array) $admin->query("SELECT * FROM {$p}t_category WHERE pk_i_id = $cat")->fetch_assoc());
foreach (['live' => ['0', 'edit', 1], 'blocked' => ['0', null, 0]] as $was => $expected) {
    ListingModeration::make()->apply('enable', $id, $bossId, '');
    if ($was === 'blocked') {
        ListingModeration::make()->apply('disable', $id, $bossId, '');
    }
    $switch(false);
    TestMailer::$sent = [];
    $photo();
    $switch(true);
    pin("the category comes back: the $was listing stays off", $expected, $state());
}

exit(harness_result());
