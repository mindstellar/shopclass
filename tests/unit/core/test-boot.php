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
 * tests/lib/boot.php: the real helpers load with no database, each way a test sets its state works,
 * nothing reaches the checkout's oc-content, and the in-memory settings and key-value store answer
 * as the tables do. It makes a scratch database for the last part.
 *
 * Usage: php tests/unit/core/test-boot.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';
require_once __DIR__ . '/../../lib/harness.php';

$checkout = dirname(__DIR__, 3) . '/';
$lib      = $checkout . 'tests/lib/';

/** Run code in a PHP process of its own; returns its exit code and output. */
$child = static function (string $code): array {
    exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -d log_errors=0 -r ' . escapeshellarg($code) . ' 2>&1', $out, $exit);

    return array($exit, implode("\n", $out));
};
/** What the writes and deletes below would leave in the checkout. Other tests run at the same time, so only these. */
// Runs: nothing; only checks that no test file is left in the checkout.
$leaks = static fn (): array => array_merge(
    glob($checkout . 'oc-content/uploads/test-boot-*') ?: array(),
    glob($checkout . 'oc-content/plugins/test-boot-*') ?: array(),
    is_file($checkout . 'oc-content/languages/en_US/locale.json') ? array() : array('the languages are gone')
);

harness_section('What it loads');
$missing = array_filter(
    \mindstellar\boot\Boot::HELPERS,
    static fn (string $file): bool => !in_array($checkout . 'oc-includes/' . $file, get_included_files(), true)
);
pin('every helper file of a request', array(), $missing);
check('the admin helpers and the services', function_exists('osc_admin_field') && \mindstellar\container\Container::root()->has(\mindstellar\event\HookBridge::class));
// Runs: the boot settings are compared with what a new site gets.
$fresh = (string) file_get_contents($checkout . 'oc-includes/osclass/installer/basic_data.sql');
foreach (array('language', 'admin_language', 'dateFormat', 'timeFormat', 'theme', 'admin_theme') as $name) {
    preg_match("/\\('osclass',\\s*'$name',\\s*'([^']*)'/", $fresh, $m);
    pin("$name is what a new site has", $m[1] ?? null, osc_get_preference($name));
}
pin('the site mode is the one of this run', getenv('OSC_TEST_SITE_MODE') ?: 'classifieds', osc_get_preference('site_mode'));
pin('the first language is the English pack', array('English (US)', '{CURRENCY}{NUMBER}'), array(osc_get_locales()[0]['s_name'], osc_get_locales()[0]['s_currency_format']));

harness_section('How a test sets things');
check('a setting, in its section', osc_set_preference('color', 'red', 'mine') && osc_get_preference('color', 'mine') === 'red' && osc_get_preference('color') === '');
$_GET = array('q' => '<b>shoes</b><script>x</script>', 'n' => '7');
Params::init();
pin('request values, cleaned as the product does', array('shoes', 7), array(Params::getParam('q'), Params::getParamInt('n')));
$ran  = array();
$hook = static function (...$args) use (&$ran): void {
    $ran[] = $args;
};
osc_add_hook('test_boot', $hook);
osc_run_hook('test_boot', 1, 'two');
osc_add_filter('test_boot_text', static fn (string $text, string $more): string => $text . $more);
pin('a hook with all its arguments, and a filter', array(array(array(1, 'two')), 'ab'), array($ran, osc_apply_filter('test_boot_text', 'a', 'b')));
$address = static fn (string $url): string => str_replace('http://localhost/', 'https://shop.example.test/', $url);
osc_add_filter('base_url', $address);
pin('another site address', 'https://shop.example.test/index.php', osc_base_url(true));
osc_remove_filter('base_url', $address);
pin('and back', 'http://localhost/', osc_base_url());

test_locales(array('en_US', array('pk_c_code' => 'fr_FR', 's_name' => 'Français'), array('pk_c_code' => 'ar_SY', 'b_enabled' => '0')));
pin('installed languages', array('en_US', 'fr_FR'), array_column(osc_get_locales(), 'pk_c_code'));
pin('...the admin has its own switch', array('ar_SY', 'en_US', 'fr_FR'), array_column(OSCLocale::getInstance()->listAllEnabled(true), 'pk_c_code'));
pin('...and the settings screens see them', array('en_US' => 'English (US)', 'fr_FR' => 'Français'), osc_settings_locales());
test_locale('fr_FR');
pin('visitor language', 'fr_FR', osc_current_user_locale());
test_locale(null);
osc_set_preference('language', 'fr_FR');
pin('site language', 'fr_FR', osc_language());
test_locales(array('en_US'));
pin('a language that is gone is no longer the default', 'en_US', osc_language());

pin('nobody is signed in', array(false, false), array(osc_is_web_user_logged_in(), osc_is_admin_user_logged_in()));
test_sign_in_user(array('pk_i_id' => '5', 's_name' => 'Ann'));
pin('signed-in user', array(true, 5, 'Ann'), array(osc_is_web_user_logged_in(), osc_logged_user_id(), osc_logged_user_name()));
test_sign_in_user(array('b_enabled' => '0'));
pin('a blocked user is not', false, osc_is_web_user_logged_in());
test_sign_in_user(null);
pin('signed out', array(false, 0), array(osc_is_web_user_logged_in(), osc_logged_user_id()));
test_sign_in_admin(3);
pin('signed-in admin', array(true, 3, false, true), array(osc_is_admin_user_logged_in(), osc_logged_admin_id(), osc_is_moderator(), \mindstellar\auth\AdminBrowsing::present()));
test_sign_in_admin(4, moderator: true);
pin('a moderator', array(true, 4, true), array(osc_is_admin_user_logged_in(), osc_logged_admin_id(), osc_is_moderator()));
test_sign_in_admin(0);
pin('signed out', array(false, 0, false), array(osc_is_admin_user_logged_in(), osc_logged_admin_id(), \mindstellar\auth\AdminBrowsing::present()));

osc_add_flash_error_message('No', 'admin');
pin('flash messages', array(array('msg' => 'No', 'type' => 'error')), Session::getInstance()->_getMessage('admin'));
View::getInstance()->_exportVariableToView('item', array('pk_i_id' => '9', 's_contact_name' => 'Bo'));
pin("the page's listing", array(9, 'Bo'), array(osc_item_id(), osc_item_contact_name()));
$before = test_instance(Currency::class, new class () extends Currency {
    public function findByPrimaryKey($id)
    {
        return array('pk_c_code' => $id, 's_description' => '$');
    }
});
pin('one answer from a model', array('pk_c_code' => 'USD', 's_description' => '$'), Currency::getInstance()->findByPrimaryKey('USD'));
test_instance(Currency::class, $before);

osc_sendMail(array('from' => 'shop@example.test', 'to' => 'ann@example.test', 'to_name' => 'Ann', 'subject' => 'Hello', 'body' => 'Hi'));
pin('an e-mail is kept, not sent', array(array('ann@example.test', 'Hello')), array_map(static fn (array $mail): array => array($mail['to'], $mail['subject']), TestMailer::$sent));

harness_section('No database');
$error = '';
try {
    (new \mindstellar\model\KeyValue())->get('group', 'key');
} catch (Error $e) {
    $error = $e->getMessage();
}
check('a table read stops and says why', str_contains($error, 'DB_HOST'), $error);
$error = '';
try {
    Category::getInstance()->findByPrimaryKey(1);
} catch (Error $e) {
    $error = $e->getMessage();
}
check('also in a legacy model, which hides a failed query', str_contains($error, 'DB_HOST'), $error);

harness_section('The temporary site');
check('it has the code and an oc-content of its own', is_file(ABS_PATH . 'oc-includes/osclass/functions.php') && !is_link(ABS_PATH . 'oc-content') && !file_exists(ABS_PATH . 'config.php'));
pin('every folder for content is in it', array(), array_filter(
    array(osc_uploads_path(), osc_plugins_path(), osc_themes_path(), osc_translations_path(), osc_content_path()),
    static fn (string $path): bool => !str_starts_with($path, ABS_PATH . 'oc-content/') || !is_dir($path)
));
file_put_contents(osc_uploads_path() . 'test-boot-a', 'a');
mkdir(osc_plugins_path() . 'test-boot-b');
(new \mindstellar\utility\FileSystem())->remove(osc_translations_path());
check('a delete works in it', !is_dir(osc_translations_path()));
pin("the checkout's oc-content is as it was", array(), $leaks());

$says = 'require ' . var_export($lib . 'boot.php', true) . '; echo "dir=" . CONTENT_PATH . "\n"; ';
$dir  = static fn (array $done): string => preg_match('/^dir=(.*)$/m', $done[1], $m) === 1 ? dirname($m[1]) : '';
$done = $child($says . 'file_put_contents(osc_uploads_path() . "test-boot-c", "c"); $_GET = ["x" => "<b>"]; Params::init(); Params::getParam("x"); echo count(glob(osc_uploads_path() . "*"));');
check("the purifier's cache goes there too", $dir($done) !== '' && str_ends_with($done[1], "\n3"), $done[1]);
pin('it is gone when the test ends', array(0, false), array($done[0], is_dir($dir($done))));
$done = $child('define("ABS_PATH", ' . var_export($checkout, true) . '); ' . $says . 'file_put_contents(osc_uploads_path() . "test-boot-d", "d");');
check('a test that names the checkout as ABS_PATH is refused', $done[0] === 255 && str_contains($done[1], 'Do not define ABS_PATH as the checkout'), $done[1]);
pin('...and the checkout is left alone', array(), $leaks());
$code = test_temp_dir('code');
foreach (array('.htaccess', '.maintenance', 'config.php', 'index.php', 'robots.txt') as $file) {
    touch($code . $file);
}
foreach (array('modern', 'other') as $theme) {
    mkdir($code . 'oc-admin/themes/' . $theme, 0777, true);
}
$site = test_site_root($code);
pin('a file core writes in the site root is not a link to the one of the checkout', array('.', '..', 'index.php', 'oc-admin', 'oc-content'), scandir($site));
pin('Modern is the only admin theme', array('.', '..', 'modern'), scandir($site . 'oc-admin/themes'));
$done = $child($says . 'exit(3);');
pin('also after exit()', array(3, true, false), array($done[0], $dir($done) !== '', is_dir($dir($done))));
$done = $child($says . 'no_such_function();');
check('also after a fatal error', $done[0] === 255 && str_contains($done[1], 'no_such_function') && $dir($done) !== '' && !is_dir($dir($done)), $done[1]);
if (function_exists('pcntl_fork')) {
    $done = $child($says . '$pid = pcntl_fork(); if ($pid === 0) { exit(0); } pcntl_waitpid($pid, $status); echo is_dir(osc_uploads_path()) ? "kept" : "gone";');
    check('a child process does not remove it', str_ends_with($done[1], 'kept') && !is_dir($dir($done)), $done[1]);
} else {
    echo "SKIP  a child process does not remove it: no pcntl\n";
}
$target = test_temp_dir('target');
$links  = test_temp_dir('links');
file_put_contents($target . 'keep.txt', 'keep');
mkdir($links . 'sub');
symlink($target, $links . 'sub/link');
symlink($target . 'keep.txt', $links . 'file');
test_remove_dir($links);
test_remove_dir(ABS_PATH . 'oc-includes');
pin('a link is removed, never followed', array(false, true, true), array(is_dir($links), is_file($target . 'keep.txt'), is_file(ABS_PATH . 'oc-includes/osclass/functions.php')));

harness_section('The memory answers as the tables do');
/** What a run of settings calls returns; each step is a call the product makes. */
$settings = static function (): array {
    $p = Preference::getInstance();

    return array(
        'write'          => array($p->replace('a', '1', 'tb'), $p->get('a', 'tb'), $p->findValueByName('a')),
        'other types'    => array($p->replace('int', 5, 'tb'), $p->get('int', 'tb'), $p->findValueByName('int'), $p->replace('yes', true, 'tb'), $p->findValueByName('yes'), $p->replace('no', false, 'tb'), $p->findValueByName('no')),
        'unknown'        => array($p->get('x', 'tb'), $p->findValueByName('tb_x'), $p->findBySection('tb_none')),
        'in memory only' => array($p->set('a', '2', 'tb'), $p->get('a', 'tb'), $p->findValueByName('a'), osc_reset_preferences(), $p->get('a', 'tb')),
        'claim'          => array($p->claim('lock', 'me', 'tb'), $p->claim('lock', 'me', 'tb'), $p->claim('lock', 'you', 'tb'), $p->claim('empty', '', 'tb'), $p->get('lock', 'tb'), osc_reset_preferences(), $p->get('lock', 'tb')),
        'value'          => array($p->hasValue('you'), $p->hasValue('nobody has this')),
        'section'        => array($p->getSection('tb'), array_column($p->findBySection('tb'), 's_value', 's_name')),
        'delete'         => array(osc_delete_preference('a', 'tb'), osc_delete_preference('a', 'tb'), $p->findValueByName('a'), $p->get('a', 'tb')),
        'delete all'     => array($p->delete(array('s_section' => 'tb')), $p->findBySection('tb')),
    );
};
$sort = static function (array $steps): array {
    foreach ($steps['section'] as &$values) {
        ksort($values);
    }

    return $steps;
};
$memory = $sort($settings());

// The same for t_key_value, at a fixed time. The fake has the real one's name, so it runs in a child.
$kv = test_temp_dir('kv') . 'run.php';
file_put_contents($kv, <<<'CODE'
<?php
return static function (): array {
    $kv  = new \mindstellar\model\KeyValue();
    $now = 1700000000;
    $out = array();
    $kv->set('g', 'b', 'two', $now + 50, 'open', $now);
    $kv->set('g', 'a', 'one', null, null, $now);
    $kv->set('other', 'a', null, null, null, $now);
    $out['get']     = array($kv->get('g', 'b', $now), $kv->get('g', 'c', $now), $kv->get('other', 'a', $now));
    $out['expired'] = array($kv->get('g', 'b', $now + 50), $kv->get('g', 'b', $now + 49));
    $out['group']   = array($kv->group('g', 1000, $now), $kv->group('g', 1, $now), $kv->group('g', 1000, $now + 60), $kv->group('none', 1000, $now));
    $kv->set('g', 'a', 'new', $now + 9, 'x', $now + 5);
    $out['replace'] = $kv->get('g', 'a', $now);
    $out['claim']   = array($kv->claim('g', 'l', $now + 10, 'locked', 'me', $now), $kv->claim('g', 'l', $now + 20, 'locked', 'you', $now + 9), $kv->claim('g', 'l', $now + 20, 'locked', 'you', $now + 10), $kv->get('g', 'l', $now + 10));
    $out['stale']   = array($kv->claim('g', 'l', $now + 40, 'locked', 'he', $now + 12, $now + 10), $kv->claim('g', 'l', $now + 40, 'other', 'he', $now + 12, $now + 11), $kv->claim('g', 'l', $now + 40, 'locked', 'he', $now + 12, $now + 11), $kv->get('g', 'l', $now + 12));
    $out['delete']  = array($kv->delete('g', 'l', 'other'), $kv->delete('g', 'l', null, 'me'), $kv->delete('g', 'l', 'locked', 'he'), $kv->delete('g', 'l'));
    return $out;
};
CODE);
[, $fake] = $child('require ' . var_export($lib . 'fake-key-value.php', true) . '; echo json_encode((require ' . var_export($kv, true) . ')());');

require_once __DIR__ . '/../../lib/scratchdb.php';
test_sign_in_admin(1);
$admin = scratchdb_session('osc_test_boot');
pin('settings', $sort($settings()), $memory);
pin('key-value store', json_encode((require $kv)()), $fake);

harness_section('With scratchdb.php');
pin('the settings are those of the table', array('', false), array(osc_get_preference('dateFormat'), Preference::getInstance() instanceof TestPreference));
seed_exec($admin, 'REPLACE INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', 'dateFormat', 'd/m/Y', 'STRING')", '', array());
osc_reset_preferences();
pin('...also after a raw write', 'd/m/Y', osc_get_preference('dateFormat'));
osc_set_preference('timeFormat', 'H:i');
pin('a setting goes into the table', 'H:i', $admin->query('SELECT s_value FROM ' . DB_TABLE_PREFIX . "t_preference WHERE s_name = 'timeFormat'")->fetch_row()[0] ?? null);
seed_locale($admin, 'de_DE', 'Deutsch');
View::getInstance()->_erase('locales');
pin('so are the languages', array('de_DE'), array_column(osc_get_locales(), 'pk_c_code'));
pin('the admin from before is not in the table', false, osc_is_admin_user_logged_in());
$id = seed_exec($admin, 'INSERT INTO ' . DB_TABLE_PREFIX . "t_admin (pk_i_id, s_name, s_username, s_password, s_email, b_moderator) VALUES (7, 'Mo', 'mo', '', 'mo@example.test', 1)", '', array());
test_sign_in_admin($id);
pin('an admin of the table signs in, as the moderator it is', array(true, 'Mo', true), array(osc_is_admin_user_logged_in(), osc_logged_admin_name(), osc_is_moderator()));
$refused = array();
foreach (array(static fn () => test_locales(array('en_US')), static fn () => test_sign_in_admin(999)) as $call) {
    try {
        $call();
    } catch (LogicException $e) {
        $refused[] = $e->getMessage();
    }
}
pin('a language or admin that is not in the table is refused', array('This test has a database: add a language with seed_locale().', 'No admin 999 in t_admin.'), $refused);

exit(harness_result());
