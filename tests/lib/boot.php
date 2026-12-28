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
 * Core's real helpers, services and request values for a test, with no database: a temporary
 * site folder, and settings, languages and admins kept in memory. Require it first.
 *
 * Define a constant above the require to have another value, such as OC_ADMIN or WEB_PATH.
 * scratchdb.php after it puts the settings, languages and admins on the scratch database.
 * A table read without a database stops with "Undefined constant DB_HOST".
 * No e-mail leaves the machine: they are kept in TestMailer::$sent.
 *
 * TestPreference, TestLocales and TestAdmins repeat what the real models read from their tables, so
 * they can differ from them; the model tests run the real ones.
 */

require_once __DIR__ . '/cache-swap.php';
require_once __DIR__ . '/mode-notes.php';
require_once __DIR__ . '/temp-dir.php';

/**
 * A temporary site: links to the code, and an oc-content of its own with nothing in it. A file
 * core writes in the site root is not linked, or a test would change the checkout's. Modern is the only
 * admin theme, also when the checkout has another one.
 */
function test_site_root(?string $code = null): string
{
    $code ??= dirname(__DIR__, 2) . '/';
    $root = test_temp_dir('site');
    foreach (['uploads/temp', 'downloads/oc-temp', 'plugins', 'themes', 'languages'] as $dir) {
        mkdir($root . 'oc-content/' . $dir, 0777, true);
    }
    foreach (array_diff(scandir($code) ?: [], ['.', '..', '.git', '.htaccess', '.maintenance', 'config.php', 'oc-admin', 'oc-content', 'robots.txt']) as $entry) {
        symlink($code . $entry, $root . $entry);
    }
    mkdir($root . 'oc-admin/themes', 0777, true);
    foreach (array_diff(scandir($code . 'oc-admin') ?: [], ['.', '..', 'themes']) as $entry) {
        symlink($code . 'oc-admin/' . $entry, $root . 'oc-admin/' . $entry);
    }
    symlink($code . 'oc-admin/themes/modern', $root . 'oc-admin/themes/modern');

    return $root;
}

if (defined('ABS_PATH') && realpath(ABS_PATH) === dirname(__DIR__, 2)) {
    throw new LogicException('Do not define ABS_PATH as the checkout: the test could write to its oc-content. boot.php defines it.');
}
defined('ABS_PATH') || define('ABS_PATH', test_site_root());
foreach ([
    'WEB_PATH'        => 'http://localhost/',
    'REL_WEB_URL'     => '/',
    'DB_TABLE_PREFIX' => 'oc_',
    'OSC_CRYPT_KEY'   => 'test-crypt-key',
    'OSC_CSRF_SECRET' => 'test-csrf-secret',
    // A password hash at the live cost takes about 0.2 s.
    'BCRYPT_COST'     => 4,
] as $testName => $testValue) {
    defined($testName) || define($testName, $testValue);
}
require_once dirname(__DIR__, 2) . '/oc-includes/osclass/default-constants.php';
require_once dirname(__DIR__, 2) . '/oc-includes/vendor/autoload.php';

/**
 * The settings from the database, loaded on first use. A read of the site mode is noted.
 */
final class NotedPreference extends Preference
{
    private bool $loaded = false;

    public function __construct()
    {
        DAO::__construct();
        $this->setTableName('t_preference');
        $this->setFields(['s_section', 's_name', 's_value', 'e_type']);
    }

    public function isLoaded(): bool
    {
        return $this->loaded;
    }

    private function load(): void
    {
        if (!$this->loaded) {
            $this->loaded = true;
            parent::__construct();
        }
    }

    public function toArray()
    {
        $this->load();

        return parent::toArray();
    }

    public function get($key, $section = 'osclass')
    {
        if ($key === 'site_mode') {
            test_note_mode();
        }
        $this->load();

        return parent::get($key, $section);
    }

    public function getSection($section = 'osclass')
    {
        $this->load();

        return parent::getSection($section);
    }

    public function set($key, $value, $section = 'osclass')
    {
        $this->load();
        parent::set($key, $value, $section);
    }

    public function claim($key, $value, $section = 'osclass')
    {
        $this->load();

        return parent::claim($key, $value, $section);
    }

    public function delete($where)
    {
        $this->load();

        return parent::delete($where);
    }
}

/**
 * Settings in memory. As with the table, set() changes only this request, and a delete or a
 * claim shows in get() only on the next one.
 */
final class TestPreference extends Preference
{
    /** @var array<string,array<string,string>> section => name => value, as t_preference would hold them */
    private array $rows = [];

    public function __construct()
    {
        DAO::__construct();
        $this->setTableName('t_preference');
        $this->setFields(['s_section', 's_name', 's_value', 'e_type']);
    }

    public function toArray()
    {
        foreach ($this->rows as $section => $values) {
            foreach ($values as $name => $value) {
                $this->set($name, $value, $section);
            }
        }

        return $this->rows !== [];
    }

    public function get($key, $section = 'osclass')
    {
        if ($key === 'site_mode') {
            test_note_mode();
        }

        return parent::get($key, $section);
    }

    public function replace($key, $value, $section = 'osclass', $type = 'STRING')
    {
        $this->rows[$section][$key] = is_bool($value) ? (string) (int) $value : (string) $value;
        $this->set($key, $value, $section);

        return true;
    }

    public function claim($key, $value, $section = 'osclass')
    {
        $changed = ($this->rows[$section][$key] ?? '') !== (string) $value;
        $this->rows[$section][$key] = (string) $value;

        return $changed;
    }

    public function delete($where)
    {
        if (array_diff(array_keys($where), ['s_section', 's_name']) !== [] || !isset($where['s_section'])) {
            throw new LogicException('The test settings delete by section, or by section and name.');
        }
        $all  = $this->rows[$where['s_section']] ?? [];
        $gone = isset($where['s_name']) ? array_intersect_key($all, [$where['s_name'] => true]) : $all;
        $this->rows[$where['s_section']] = array_diff_key($all, $gone);

        return count($gone);
    }

    public function findValueByName($name)
    {
        foreach ($this->rows as $values) {
            if (isset($values[$name])) {
                return $values[$name];
            }
        }

        return false;
    }

    public function findBySection($name)
    {
        $rows = [];
        foreach ($this->rows[$name] ?? [] as $key => $value) {
            $rows[] = ['s_section' => $name, 's_name' => (string) $key, 's_value' => $value, 'e_type' => 'STRING'];
        }

        return $rows === [] ? false : $rows;
    }

    public function hasValue(string $value): bool
    {
        return array_filter($this->rows, static fn (array $values): bool => in_array($value, $values, true)) !== [];
    }
}

/** The installed languages, in memory; test_locales() sets them. */
final class TestLocales extends OSCLocale
{
    /** @var list<array<string,string>> t_locale rows */
    public array $rows = [];

    public function listAllEnabled($isBo = false, $indexedByPk = false)
    {
        $column = $isBo ? 'b_enabled_bo' : 'b_enabled';
        $rows   = array_values(array_filter($this->rows, static fn (array $row): bool => $row[$column] === '1'));
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['s_name'], $b['s_name']));

        return $indexedByPk ? array_column($rows, null, 'pk_c_code') : $rows;
    }

    public function listAllCodes()
    {
        return array_column($this->rows, 'pk_c_code');
    }

    public function findByCode($code)
    {
        return array_values(array_filter($this->rows, static fn (array $row): bool => $row['pk_c_code'] === $code));
    }

    public function findByPrimaryKey($value)
    {
        return $this->findByCode($value)[0] ?? false;
    }
}

/** The admins, in memory; test_sign_in_admin() adds them. */
final class TestAdmins extends Admin
{
    /** @var array<int,array<string,string>> id => t_admin row */
    public array $rows = [];

    public function __construct()
    {
        DAO::__construct();
        $this->setTableName('t_admin');
        $this->setPrimaryKey('pk_i_id');
    }

    public function findByPrimaryKey($id, $locale = null)
    {
        return $id == '' ? '' : ($this->rows[(int) $id] ?? false);
    }
}

/**
 * Install these languages, and only these: a code such as 'fr_FR', or a t_locale row of which
 * only pk_c_code is needed. The rest is as in the English language pack.
 *
 * @param list<string|array<string,string>> $locales
 */
function test_locales(array $locales): void
{
    $model = OSCLocale::getInstance();
    if (!$model instanceof TestLocales) {
        throw new LogicException('This test has a database: add a language with seed_locale().');
    }
    static $pack = null;
    $pack ??= json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/oc-content/languages/en_US/locale.json'), true);
    $english = ['b_enabled' => '1', 'b_enabled_bo' => '1', 'i_num_dec' => '2'];
    foreach (array_diff_key($pack, ['locale_code' => true]) as $name => $value) {
        $english['s_' . $name] = $value;
    }
    $model->rows = [];
    foreach ($locales as $locale) {
        $row           = is_array($locale) ? $locale : ['pk_c_code' => $locale];
        $name          = $row['s_name'] ?? ($row['pk_c_code'] === 'en_US' ? $english['s_name'] : $row['pk_c_code']);
        $model->rows[] = $row + ['s_name' => $name, 's_short_name' => $name] + $english;
    }
    View::getInstance()->_erase('locales');
    osc_invalidate_locale_cache();
}

/**
 * Browse in this language for the rest of the request, or back to the default with null.
 */
function test_locale(?string $code): void
{
    \mindstellar\language\RequestLocale::reset();
    if ($code !== null) {
        \mindstellar\language\RequestLocale::set($code);
    }
}

/**
 * Sign a user in for this request, or out with null. The row needs no t_user row behind it.
 *
 * @param array<string,mixed>|null $user fields of the t_user row; the rest is an active user with id 1
 */
function test_sign_in_user(?array $user): void
{
    if ($user === null) {
        View::getInstance()->_erase('_loggedUser');
        foreach (['userId', 'userName', 'userEmail', 'userPhone'] as $key) {
            Session::getInstance()->_dropEphemeral($key);
        }

        return;
    }
    osc_web_user_apply_identity($user + [
        'pk_i_id'        => '1',
        's_name'         => 'Test User',
        's_username'     => 'testuser',
        's_email'        => 'user@example.test',
        's_password'     => '',
        's_phone_land'   => '',
        's_phone_mobile' => '',
        'b_company'      => '0',
        'b_enabled'      => '1',
        'b_active'       => '1',
        'i_auth_stamp'   => '0',
    ]);
}

/**
 * Sign an admin in for this request, or out with 0. With a database the admin must be in
 * t_admin, and that row says whether it is a moderator.
 */
function test_sign_in_admin(int $id, bool $moderator = false): void
{
    $session = Session::getInstance();
    if ($id === 0) {
        foreach (['adminId', 'adminUserName', 'adminName', 'adminEmail', 'adminStamp', 'adminSince'] as $key) {
            $session->_dropEphemeral($key);
        }
        \mindstellar\auth\AdminBrowsing::clear();
        \mindstellar\auth\AdminReturnCookie::clear();

        return;
    }
    $admins = Admin::getInstance();
    if ($admins instanceof TestAdmins) {
        $admins->rows[$id] = [
            'pk_i_id'      => (string) $id,
            's_name'       => 'Test Admin',
            's_username'   => 'admin' . $id,
            's_password'   => '',
            's_email'      => 'admin' . $id . '@example.test',
            's_secret'     => '',
            'b_moderator'  => $moderator ? '1' : '0',
            'i_auth_stamp' => '0',
        ];
        // Signed in too long ago for a new return cookie, which reads the admin's row in the database.
        $session->_setEphemeral('adminSince', 1);
    }
    $row = $admins->findByPrimaryKey($id);
    if (!is_array($row)) {
        throw new LogicException('No admin ' . $id . ' in t_admin.');
    }
    $session->_setEphemeral('adminId', $row['pk_i_id']);
    $session->_setEphemeral('adminUserName', $row['s_username']);
    $session->_setEphemeral('adminName', $row['s_name']);
    $session->_setEphemeral('adminEmail', $row['s_email']);
    $session->_setEphemeral('adminStamp', $row['i_auth_stamp']);
    \mindstellar\auth\AdminBrowsing::issue($row);
}

/**
 * The visitor opens index.php with this query: the request values, and the page the router finds.
 *
 * @param array<string,mixed> $query nothing is the home page
 */
function test_visit(array $query = []): void
{
    $_GET                   = $query;
    $_POST                  = [];
    $_SERVER['REQUEST_URI'] = REL_WEB_URL . ($query === [] ? '' : 'index.php?' . http_build_query($query));
    Params::init();
    test_instance(Rewrite::class, null);
    Rewrite::getInstance()->init();
}

/**
 * The CSRF fields a form posts, good for whoever is signed in now.
 *
 * @return array{CSRFName:string, CSRFToken:string}
 */
function test_csrf_fields(): array
{
    $csrf = new \mindstellar\security\Csrf();

    return ['CSRFName' => $csrf->getCsrfTokenName(), 'CSRFToken' => $csrf->getCsrfTokenValue()];
}

/** An XPath over a piece of drawn HTML, read as UTF-8 inside a body. */
function test_html_xpath(string $html): DOMXPath
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
    libxml_clear_errors();

    return new DOMXPath($doc);
}

/**
 * The CSRF fields a test sends: 'good' carries this session's token, 'bad' a token the site
 * never issued, 'none' no fields.
 *
 * @return array<string,string>
 */
function test_csrf_fields_for(string $token): array
{
    return match ($token) {
        'good' => test_csrf_fields(),
        'bad'  => ['CSRFName' => test_csrf_fields()['CSRFName'], 'CSRFToken' => 'not-the-token'],
        'none' => [],
    };
}

/** Make the next read of a setting load them from the database. */
function test_forget_settings(): void
{
    test_instance(Preference::class, getenv('OSC_TEST_MODE_NOTE') ? new NotedPreference() : null);
}

/**
 * Drop the in-memory settings, languages and admins, so the next read is from the database.
 * scratchdb_bootstrap() calls it.
 */
function test_use_database(): void
{
    // The helpers forget the language they worked out before.
    osc_reset_preferences();
    test_forget_settings();
    foreach ([OSCLocale::class, Admin::class] as $class) {
        test_instance($class, null);
    }
}

// What basic_data.sql gives a new site. The helpers read settings while they load.
test_instance(Preference::class, new TestPreference());
foreach ([
    'version'        => OSCLASS_VERSION,
    'language'       => 'en_US',
    'admin_language' => 'en_US',
    'dateFormat'     => 'F j, Y',
    'timeFormat'     => 'g:i a',
    'theme'          => 'storefront',
    'admin_theme'    => 'modern',
    'site_mode'      => getenv('OSC_TEST_SITE_MODE') ?: 'classifieds',
] as $testName => $testValue) {
    Preference::getInstance()->replace($testName, $testValue);
}
test_instance(OSCLocale::class, new TestLocales());
test_instance(Admin::class, new TestAdmins());

foreach (\mindstellar\boot\Boot::HELPERS as $testName) {
    require_once LIB_PATH . $testName;
}
require_once LIB_PATH . 'osclass/helpers/hAdminUi.php';
unset($testName, $testValue);

test_locales(['en_US']);
\mindstellar\boot\Boot::services();
Params::init();
require_once __DIR__ . '/mail-recorder.php';
test_record_mail();

/* file end: ./tests/lib/boot.php */
