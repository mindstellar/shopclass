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
 * The user's mails when a role request is answered: approved and refused, never for a cancel, a plain give
 * or taking an open role; sent after the commit, escaped, in the site's language.
 *
 * Usage:  php tests/models/user/role-mails.php       (standalone, own scratch database)
 *         php tests/run-models.php role-mails   (as part of the suite)
 */

defined('MODELS_RUNNER') || define('OC_ADMIN', true);
require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/seeds.php';
require_once __DIR__ . '/../../lib/api-admin-kit.php';

if (api_admin_isolated(__FILE__)) {
    return;
}
require_once __DIR__ . '/../../lib/mail-recorder.php';
require_once __DIR__ . '/../../lib/role-kit.php';

use mindstellar\auth\Actor;
use mindstellar\container\Container;
use mindstellar\database\Db;
use mindstellar\user\role\RoleService;
use mindstellar\user\role\RoleSettings;

$admin = api_admin_boot('osc_models_review_role_mails');
$p     = DB_TABLE_PREFIX;
seed_locale($admin);
seed_locale($admin, 'fr_FR', 'French');
$admin->query("DELETE FROM {$p}t_admin");
$bossId = seed_admin($admin, 'boss', ['s_email' => 'boss@example.test']);
foreach (['language' => 'en_US', 'version' => OSCLASS_VERSION, 'admin_theme' => 'modern', 'dateFormat' => 'j F Y', 'admin_language' => 'en_US'] as $k => $v) {
    Preference::getInstance()->set($k, $v);
}
$admin->query("DELETE FROM {$p}t_job_queue");
(require ABS_PATH . 'oc-includes/osclass/installer/migrations/0105_role_request_mails.php')->up(\mindstellar\database\Connection::getInstance());
scratchdb_forget_cache();
osc_reset_preferences();
$_SERVER['REMOTE_ADDR'] = '192.0.2.83';
test_sign_in_admin($bossId);
test_record_mail();
$boss = Actor::admin($bossId);

role_kit_load();
role_kit_mode('teacher', RoleSettings::ASK);
role_kit_mode('employer', RoleSettings::OPEN);
$service = static fn (): RoleService => Container::root()->get(RoleService::class);
$user    = static fn (string $name): int => seed_user($admin, $name, preg_replace('/\W/', '', $name) . '@example.test');
$asked   = static function (string $name, string $note = '') use ($user, $service): int {
    $id = $user($name);
    $service()->ask($id, 'teacher', $note, Actor::user($id));

    return $id;
};
$sent = static fn (): array => array_map(static fn (array $m): array => [$m['to'], $m['subject']], TestMailer::$sent);

harness_section('approved');
$ann = $asked('Ann');
test_record_mail();
$service()->approve($ann, 'teacher', $boss);
pin('one mail goes to the user', 1, count(TestMailer::$sent));
$mail = TestMailer::$sent[0];
pin('to their address', 'Ann@example.test', $mail['to']);
check('with the approved subject', str_contains($mail['subject'], 'Your request was approved'), $mail['subject']);
check('naming the role', str_contains($mail['body'], '<b>Teacher</b>'), $mail['body']);
check('and linking to the plugin\'s page with its label', str_contains($mail['body'], '<a href="https://example.test/teach">Go to Teaching</a>'), $mail['body']);
check('no word is left unfilled', !preg_match('/\{[A-Z_]+\}/', $mail['body'] . $mail['subject']), $mail['body']);

$bob = $asked('Bob');
test_record_mail();
$service()->give($bob, 'teacher', $boss);
pin('ticking the role on a waiting request sends the same mail', 1, count(TestMailer::$sent));

harness_section('approved, role without a link');
$bare = static function (): void {
    osc_register_user_role('guide', array('label' => fn () => 'Guide', 'about' => fn () => 'Guide.', 'plugin' => 'Tours'));
};
osc_add_hook(\mindstellar\user\role\UserRoles::HOOK, $bare);
role_kit_reset();
role_kit_mode('guide', RoleSettings::ASK);
$cy = $user('Cy');
$service()->ask($cy, 'guide', '', Actor::user($cy));
test_record_mail();
$service()->approve($cy, 'guide', $boss);
check('it links to My account', str_contains(TestMailer::$sent[0]['body'] ?? '', 'href="' . osc_esc_html(osc_user_dashboard_url()) . '">My account</a>'), TestMailer::$sent[0]['body'] ?? '');
osc_remove_hook(\mindstellar\user\role\UserRoles::HOOK, $bare);
role_kit_load();

harness_section('refused');
$dee = $asked('Dee');
test_record_mail();
$service()->refuse($dee, 'teacher', 'Send a certificate.', $boss);
pin('one mail goes to the user', 1, count(TestMailer::$sent));
$mail = TestMailer::$sent[0];
check('with the refused subject', str_contains($mail['subject'], 'Your request was not approved'), $mail['subject']);
check('the reason is in its own paragraph', str_contains($mail['body'], "answer:</p><p style=\"margin:0 0 14px;padding:12px 14px;background:#f4f5f7;border-left:3px solid #c22826;border-radius:4px;\">Send a certificate.</p>"), $mail['body']);
$on = date('Y-m-d', time() + \mindstellar\user\role\RolePolicy::WAIT_DAYS * 86400);
check('it gives the date they may ask again', str_contains($mail['body'], osc_format_date($on)), $mail['body']);
check('and links to My account', str_contains($mail['body'], '>My account</a>'), $mail['body']);

$eve = $asked('Eve');
test_record_mail();
$service()->refuse($eve, 'teacher', '', $boss);
$body = TestMailer::$sent[0]['body'] ?? '';
check('without a reason there is no answer paragraph', !str_contains($body, 'answer') && !str_contains($body, 'border-left'), $body);
check('but the date and the role are there', str_contains($body, 'Teacher') && str_contains($body, osc_format_date($on)), $body);

harness_section('nothing to send');
$gus = $asked('Gus');
test_record_mail();
$service()->cancel($gus, 'teacher', Actor::user($gus));
pin('cancel sends nothing', [], $sent());
$hal = $user('Hal');
$service()->give($hal, 'teacher', $boss);
pin('a plain give with no request sends nothing', [], $sent());
$ivy = $user('Ivy');
$service()->takeOpen($ivy, 'employer', Actor::user($ivy));
pin('taking an open role sends nothing', [], $sent());
$jon = $asked('Jon');
test_record_mail();
$service()->takeOpen($jon, 'employer', Actor::user($jon));
pin('an unrelated open role leaves the waiting request alone', [], $sent());

harness_section('escaping');
$kim = $asked('<b>Kim</b>');
test_record_mail();
$service()->refuse($kim, 'teacher', '<script>alert(1)</script>', $boss);
$mail = TestMailer::$sent[0];
check('the reason arrives escaped', str_contains($mail['body'], '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($mail['body'], '<script>'), $mail['body']);
check('the name arrives escaped', str_contains($mail['body'], '&lt;b&gt;Kim&lt;/b&gt;') && !str_contains($mail['body'], 'Hi <b>Kim'), $mail['body']);

harness_section('sent after the commit');
$lee = $asked('Lee');
test_record_mail();
$heard = 0;
Container::root()->get(\mindstellar\event\DispatcherInterface::class)->listen(\mindstellar\user\role\event\RoleRequestDecided::class, static function () use (&$heard): void {
    $heard++;
});
try {
    Db::transaction(function () use ($service, $lee, $boss): void {
        $service()->approve($lee, 'teacher', $boss);
        throw new RuntimeException('rolled back');
    });
} catch (RuntimeException $e) {
}
pin('a rolled-back approve sends nothing', [], $sent());
pin('and tells no listener', 0, $heard);
pin('and the request is still waiting', 'asked', Container::root()->get(\mindstellar\user\role\UserRoleStore::class)->rowsOf($lee)['teacher'] ?? null);

harness_section('the language');
$admin->query("UPDATE {$p}t_pages_description d JOIN {$p}t_pages g ON g.pk_i_id = d.fk_i_pages_id SET d.s_title = 'Demande acceptee' WHERE g.s_internal_name = 'email_role_approved' AND d.fk_c_locale_code = 'fr_FR'");
Preference::getInstance()->set('language', 'fr_FR');
osc_reset_preferences();
$months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
osc_add_hook('translation_load_after', static function (Translation $translation, string $locale) use ($months): void {
    if ($locale !== 'fr_FR') {
        return;
    }
    $core = ['My account' => ['Mon compte'], "The site's answer:" => ['Réponse du site :']];
    foreach ($months as $i => $month) {
        $core[date('F', mktime(12, 0, 0, $i + 1, 1))] = [$month];
    }
    $translation->_get()->loadTranslations(['domain' => 'core', 'messages' => ['' => $core]]);
    $translation->_get()->loadTranslations(['domain' => 'tours', 'messages' => ['' => [
        'Tour guide' => ['Guide touristique'], 'Open tours' => ['Voir les visites'],
    ]]]);
});
osc_add_hook(\mindstellar\user\role\UserRoles::HOOK, static function (): void {
    osc_register_user_role('guide', [
        'label'      => fn () => __('Tour guide', 'tours'),
        'about'      => fn () => 'Guide.',
        'plugin'     => 'Tours',
        'link'       => fn () => 'https://example.test/tours',
        'link_label' => fn () => __('Open tours', 'tours'),
    ]);
});
role_kit_reset();
role_kit_mode('guide', RoleSettings::ASK);
$english = Translation::init();
pin('the admin uses English', 'en_US', osc_current_admin_locale());
$max = $user('Max');
$service()->ask($max, 'guide', '', Actor::user($max));
test_record_mail();
$service()->approve($max, 'guide', $boss);
pin('the mail is written in the site language', 'Demande acceptee', TestMailer::$sent[0]['subject'] ?? '');
$body = TestMailer::$sent[0]['body'] ?? '';
check('the approved role and link use the plugin translation', str_contains($body, '<b>Guide touristique</b>') && str_contains($body, '>Voir les visites</a>'), $body);
$mia = $user('Mia');
$service()->ask($mia, 'guide', '', Actor::user($mia));
test_record_mail();
$service()->refuse($mia, 'guide', 'Non.', $boss);
$body = TestMailer::$sent[0]['body'] ?? '';
check('the refused role uses the plugin translation', str_contains($body, '<b>Guide touristique</b>'), $body);
check('the answer heading and account link use the core translation', str_contains($body, 'Réponse du site :') && str_contains($body, '>Mon compte</a>'), $body);
$date = strtotime($on);
$frenchDate = date('j', $date) . ' ' . $months[date('n', $date) - 1] . ' ' . date('Y', $date);
check('the retry date uses the French month name', str_contains($body, $frenchDate), $body);
check('the original translator is restored', Translation::getInstance() === $english);
pin('the admin still sees English dates', date('j F Y', $date), osc_format_date($on));

if (!defined('MODELS_RUNNER')) {
    exit(harness_result());
}
