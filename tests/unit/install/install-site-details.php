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
 * Pins the installer's site details step (form half) and the server answers behind it.
 *
 * DB-free.  Usage: php tests/unit/install/install-site-details.php
 */

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';
require_once __DIR__ . '/../../lib/fake-key-value.php';
require_once __DIR__ . '/../../lib/install-page.php';

// The country list as it was fetched a moment ago.
$country = static fn (string $code, string $name): array => array(
    'code' => $code, 'name' => $name, 'json' => $code . '.json', 'data' => $code . '.ndjson', 'sha' => str_repeat('a', 64), 'rows' => 10, 'regions' => 2,
);
file_put_contents(osc_uploads_path() . 'location-catalog.json', (string) json_encode(array(
    'version' => '1', 'license' => '', 'countries' => array($country('GB', 'United Kingdom'), $country('IN', 'India')),
)));
osc_set_preference('location_catalog_source', md5(osc_get_locations_json_url()));
osc_update_check_save('location', array('checked' => time()));
$GLOBALS['install_nonce'] = 'nonce123';

$dir = ABS_PATH . 'oc-includes/osclass/installer/gui/';
ob_start();
include $dir . 'install-target.php';
$html = (string) ob_get_clean();

harness_section('form');
check('site name is labelled and has an error line', (bool) preg_match('/<label for="webtitle">Site name/', $html) && str_contains($html, 'id="webtitle-error"'));
check('old labels are gone', !str_contains($html, 'Web title') && !str_contains($html, 'Set up my site'));
check('same post names', str_contains($html, 'name="s_name"') && str_contains($html, 'name="webtitle"') && str_contains($html, 'name="email"') && str_contains($html, 'name="s_passwd"'));
check('password has reveal and generate', str_contains($html, 'data-reveal-target="s_passwd"') && str_contains($html, 'id="ins-gen-s_passwd"'));
check('username error id follows the input id', str_contains($html, 'id="admin_user-error"'));
check('country select keeps its name and the skip option', (bool) preg_match('/<select[^>]*name="location-json"/', $html) && str_contains($html, '<option value="skip"'));
check('countries are listed', str_contains($html, '<option value="IN">India</option>'));
check('Back goes to step 3', str_contains($html, 'href="install.php?step=3"'));
check('submit says Install Shopclass', str_contains($html, 'Install Shopclass'));
check('no overlay and no shop queue', !str_contains($html, 'ins-setup-overlay') && !str_contains($html, 'ins-overlay') && !str_contains($html, 'data-shop-queue'));

harness_section('error panels');
check('account error panel has an icon, title and the default text, hidden', (bool) preg_match('/<div id="ins-target-error" class="ins-panel ins-panel-danger" role="alert" tabindex="-1" hidden><svg class="ins-icon ins-panel-icon".*?<p class="ins-panel-title">We couldn&#039;t create your admin account<\/p><p class="ins-panel-text">The server didn&#039;t answer\. Your details are still here\. Press Install Shopclass to try again\.<\/p>/s', $html));
check('progress error panel is hidden with an empty text slot', (bool) preg_match('/<div id="ins-progress-error" class="ins-panel ins-panel-danger"[^>]*\shidden>.*?<p class="ins-panel-title">Setup stopped<\/p><p class="ins-panel-text"><\/p>/s', $html));
check('hidden reload link goes back to step 4', (bool) preg_match('/<a id="ins-progress-reload" class="ins-btn ins-btn-primary" href="install.php\?step=4" hidden>Reload<\/a>/', $html));
check('announcer is a polite status region', (bool) preg_match('/<div id="ins-progress-announcer"[^>]*role="status"[^>]*aria-live="polite"/', $html));
check('noscript warning uses the panel', (bool) preg_match('/<noscript>\s*<div class="ins-panel ins-panel-warning".*?JavaScript is required/s', $html));

harness_section('progress view');
check('progress section starts hidden', (bool) preg_match('/<section id="ins-progress"[^>]*\shidden[\s>]/', $html));
check('track is a progressbar from 0 to 100', (bool) preg_match('/id="ins-track"[^>]*role="progressbar"[^>]*aria-valuemin="0"[^>]*aria-valuemax="100"[^>]*aria-valuenow="0"/', $html));
check('slow hint, task list, meter lines exist', str_contains($html, 'id="ins-slow"') && str_contains($html, 'id="ins-tasks"') && str_contains($html, 'id="ins-meter-now"') && str_contains($html, 'id="ins-meter-count"') && str_contains($html, 'id="ins-fill"'));
check('title carries a template for the site name', str_contains($html, 'id="ins-progress-title"') && str_contains($html, 'data-template="Setting up %s"'));
$plan = null;
if (preg_match('/data-install-plan="([^"]*)"/', $html, $m)) {
    $plan = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
}
check('install plan decodes to a list starting with the account task', is_array($plan) && ($plan[0]['id'] ?? '') === 'account' && !empty($plan[0]['stop']));
check('the form tells the browser how long to wait for a unit', str_contains($html, 'data-unit-timeout="480000"'));
check('plan has starter and places, no examples by default', is_array($plan) && array_column($plan, 'id') === array('account', 'starter', 'locations', 'storefront'));
Session::getInstance()->_setEphemeral('install_sample_data', 1);
ob_start();
include $dir . 'install-target.php';
$sampleHtml = (string) ob_get_clean();
preg_match('/data-install-plan="([^"]*)"/', $sampleHtml, $m2);
$samplePlan = json_decode(html_entity_decode($m2[1] ?? '', ENT_QUOTES), true);
check('examples add photos and listings tasks', is_array($samplePlan) && in_array('photos', array_column($samplePlan, 'id'), true) && in_array('examples', array_column($samplePlan, 'id'), true));

$x = test_install_xpath(test_install_page(4));
harness_section('rail');
$labels = array();
foreach ($x->query('//ol[@class="ins-steps"]/li//*[@class="ins-step-label"]') as $label) {
    $labels[] = $label->textContent;
}
pin('six labels with Install before Done', array('Check server', 'Database', 'Site type', 'Your site', 'Install', 'Done'), $labels);
pin('every stop has data-rail, a number and a check', array(6, 6, 6), array(
    $x->query('//li[@data-rail]')->length,
    $x->query('//li[@data-rail]//*[@class="ins-step-num"]')->length,
    $x->query('//li[@data-rail]//*[@class="ins-step-check"]')->length,
));
pin('phone label and count have ids', array('Your site', 'Step 4 of 6'), array(
    $x->query('//*[@id="ins-mstep-label"]')->item(0)?->textContent,
    $x->query('//*[@id="ins-mstep-count"]')->item(0)?->textContent,
));
$i18n = (array) json_decode((string) $x->query('//script[@id="ins-i18n"]')->item(0)?->textContent, true);
check('old progress strings are gone from the script texts', !isset($i18n['sampleBatch']) && !isset($i18n['shopMode']) && isset($i18n['doneCount']));
$x = test_install_xpath(test_install_page(5));
pin('step 5 shows rail stop 6', '6', $x->query('//li[@aria-current="step"]')->item(0)?->getAttribute('data-rail'));

harness_section('finish');
$finish = html_of(static function (): void {
    $data      = array('s_email' => 'owner@example.test', 'admin_user' => 'admin', 'password' => 'pw');
    $ins_later = array();
    $password  = 'pw';
    include LIB_PATH . 'osclass/installer/gui/install-finish.php';
});
$reveal = html_of(static fn () => install_reveal_button('ins-cred-password', 'ins-btn ins-btn-secondary ins-btn-icon'));
pin('finish uses the shared reveal button, once', 1, substr_count($finish, $reveal));

harness_section('site details check');
$problem = static fn (string $user, string $email, string $name): ?array => \mindstellar\install\SiteDetails::problem($user, $email, $name);
$nameError = array('error' => 'Give your site a name.', 'field' => 'webtitle');
check('empty site name is refused on webtitle', $problem('admin', 'a@example.com', '') === $nameError);
check('spaces-only site name is refused on webtitle', $problem('admin', 'a@example.com', "  \t ") === $nameError);
check('a valid name passes', $problem('admin', 'a@example.com', 'My site') === null);
check('bad username names admin_user', ($problem('ad min', 'a@example.com', 'My site')['field'] ?? '') === 'admin_user');
check('bad email names email', ($problem('admin', 'nope', 'My site')['field'] ?? '') === 'email');

exit(harness_result());
