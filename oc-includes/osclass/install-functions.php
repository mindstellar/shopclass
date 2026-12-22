<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2014 Osclass (original work, licensed under the Apache License 2.0)
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. The original
 * Osclass code it derives from was licensed under the Apache License 2.0.
 * See LICENSE (GPL-3.0) and LICENSE-APACHE (Apache-2.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use mindstellar\admin\SystemChecks;
use mindstellar\site\SiteMode;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Strip every tag from a raw server value, unless the caller opted out.
 *
 * @param string $value
 * @param bool   $xss_check False returns the value untouched
 *
 * @return string
 */
function _purify($value, $xss_check)
{
    if (!$xss_check) {
        return $value;
    }

    // The same strip-every-tag purifier the request layer uses, so the installer cannot
    // sanitise to a different standard than the site it is installing.
    return Params::stripTags($value);
}

/**
 * Read one $_SERVER value, stripped and optionally HTML-encoded.
 *
 * @param string $param         Key to read; an empty key returns ''
 * @param bool   $htmlencode
 * @param bool   $xss_check
 * @param bool   $quotes_encode Encode quotes too when $htmlencode is on
 *
 * @return string Empty string when the key is missing
 */
function getServerParam($param, $htmlencode = false, $xss_check = true, $quotes_encode = true)
{
    if ($param == "") {
        return '';
    }
    if (!isset($_SERVER[$param])) {
        return '';
    }
    $value = _purify($_SERVER[$param], $xss_check);
    if ($htmlencode) {
        if ($quotes_encode) {
            return \mindstellar\utility\Escape::text($value, ENT_QUOTES);
        }

        return \mindstellar\utility\Escape::text($value, ENT_NOQUOTES);
    }

    return ($value);
}

/**
 * The url of the site
 *
 * @return string The url of the site
 * @since 1.2
 *
 */

function get_absolute_url()
{
    $protocol =
        (getServerParam('HTTPS') === 'on' || getServerParam('HTTP_X_FORWARDED_PROTO') === 'https')
        ? 'https' : 'http';
    $pos      = strpos(getServerParam('REQUEST_URI'), 'oc-includes');
    $URI      = rtrim(substr(getServerParam('REQUEST_URI'), 0, $pos), '/') . '/';

    return $protocol . '://' . osc_request_host() . $URI;
}

/**
 * The relative url on the domain url
 *
 * @return string The relative url on the domain url
 * @since 1.2
 *
 */
function get_relative_url()
{
    $url = Params::getServerParam('REQUEST_URI', false, false);

    return substr($url, 0, strpos($url, '/oc-includes')) . "/";
}

/**
 * Get the requirements to install Shopclass
 *
 * @return array Requirements
 * @since 1.2
 *
 */
function get_requirements()
{
    // Failure titles and fixes in hosting-panel words; the exact path stays in a code span.
    $code      = static fn (string $s): string => '<code>' . osc_esc_html($s) . '</code>';
    $chmod     = static fn (string $path, string $mode): string => sprintf(
        __('In your hosting file manager, right-click %1$s, choose Permissions and set them to %2$s. If this check still fails, ask your host to let the website write to it.'),
        $code($path),
        $mode
    );
    $extension = static fn (string $name): array => array(
        'problem'  => sprintf(__('The PHP %s extension is not turned on'), $name),
        'solution' => sprintf(__("In your hosting panel, open the PHP settings and turn on the %s extension. If you can't find it, ask your host."), $code(strtolower($name))),
    );
    $folder    = static fn (string $name): array => array(
        'Folder <code>oc-content/' . $name . '</code> exists' => array(
            'requirement' => sprintf(__('The %s folder exists'), $code('oc-content/' . $name)),
            'problem'     => sprintf(__('The %s folder is missing'), $code('oc-content/' . $name)),
            'fn'          => file_exists(ABS_PATH . 'oc-content/' . $name . '/'),
            'solution'    => sprintf(
                __('In your hosting file manager, create a folder named %1$s inside %2$s. If you can\'t, ask your host to create it.'),
                $code($name),
                $code(ABS_PATH . 'oc-content/')
            ),
        ),
        'Folder <code>oc-content/' . $name . '</code> is writable' => array(
            'requirement' => sprintf(__('The %s folder is writable'), $code('oc-content/' . $name)),
            'problem'     => sprintf(__("The %s folder can't be written to"), $code('oc-content/' . $name)),
            'fn'          => is_writable(ABS_PATH . 'oc-content/' . $name . '/'),
            'solution'    => $chmod(ABS_PATH . 'oc-content/' . $name . '/', '755'),
        ),
    );

    $array = array(
        'PHP version' => array(
            'requirement' => sprintf(__('PHP version >= %s'), SystemChecks::PHP_FLOOR),
            'fn'          => install_php_version_supported(PHP_VERSION),
            'problem'     => sprintf(__('This server runs PHP %1$s. ShopClass needs PHP %2$s or newer'), PHP_VERSION, SystemChecks::PHP_FLOOR),
            'solution'    => sprintf(__('At least PHP %s (PHP %s or higher recommended) is required to run ShopClass. '
                . 'You may talk with your hosting to upgrade your PHP version.'), SystemChecks::PHP_FLOOR, '8.4')
        ),

        'MySQLi extension for PHP' => array(
            'requirement' => __('MySQLi extension for PHP'),
            'fn'          => extension_loaded('mysqli'),
        ) + $extension('MySQLi'),
        'GD extension for PHP'   => array(
            'requirement' => __('GD extension for PHP'),
            'fn'          => extension_loaded('gd'),
        ) + $extension('GD'),
        'cURL extension for PHP' => array(
            'requirement' => __('cURL extension for PHP'),
            'fn'          => extension_loaded('curl'),
        ) + $extension('cURL'),
        'Zip extension for PHP' => array(
            'requirement' => __('Zip extension for PHP'),
            'fn'          => extension_loaded('zip'),
        ) + $extension('Zip'),
    )
        + $folder('uploads')
        + $folder('downloads')
        + $folder('languages');

    // Only when a database is already configured (config.php or environment); otherwise
    // there is nothing to connect to until step 2.
    $serverInfo = install_configured_server_info();
    if ($serverInfo !== '') {
        $array['Database server version'] = array(
            'requirement' => sprintf(__('MySQL 5.7.5+ or MariaDB 10.2+ (found %s)'), osc_esc_html($serverInfo)),
            'fn'          => install_db_version_supported($serverInfo),
            'solution'    => __('ShopClass needs MySQL 5.7.5 or newer, or MariaDB 10.2 or newer. '
                . 'Ask your hosting to upgrade the database server.')
        );
    }

    $config_writable = false;
    $root_writable   = false;
    $config_sample   = false;
    if (file_exists(ABS_PATH . 'config.php')) {
        if (is_writable(ABS_PATH . 'config.php')) {
            $config_writable = true;
        }
        $array['File <code>config.php</code> is writable'] = array(
            'requirement' => sprintf(__('The %s file is writable'), $code('config.php')),
            'problem'     => sprintf(__("The %s file can't be written to"), $code('config.php')),
            'fn'          => $config_writable,
            'solution'    => $chmod(ABS_PATH . 'config.php', '644'),
        );
    } else {
        if (is_writable(ABS_PATH)) {
            $root_writable = true;
        }
        $array['Root directory is writable'] = array(
            'requirement' => __('Root directory is writable'),
            'problem'     => __("ShopClass can't write to its own folder"),
            'fn'          => $root_writable,
            'solution'    => $chmod(ABS_PATH, '755'),
        );

        if (file_exists(ABS_PATH . 'config-sample.php')) {
            $config_sample = true;
        }
        $array['File <code>config-sample.php</code> exists'] = array(
            'requirement' => sprintf(__('The %s file exists'), $code('config-sample.php')),
            'problem'     => sprintf(__('The %s file is missing'), $code('config-sample.php')),
            'fn'          => $config_sample,
            'solution'    => sprintf(__('ShopClass needs the %s file. Download ShopClass again and upload all its files.'), $code('config-sample.php'))
        );
    }

    return $array;
}

/**
 * The server version string of the configured database, or '' when none is configured or
 * it cannot be reached.
 *
 * @return string
 * @since 6.4.0
 */
function install_configured_server_info(): string
{
    require_once LIB_PATH . 'osclass/config-loader.php';
    if (!osc_is_configured()) {
        return '';
    }

    try {
        $probe = new \mindstellar\database\ConnectionManager(DB_HOST, DB_USER, DB_PASSWORD, '');
        if ($probe->getErrorConnectionLevel() > 0 || !$probe->getHandle() instanceof mysqli) {
            return '';
        }

        return (new \mindstellar\database\Connection($probe->getHandle()))->serverInfo();
    } catch (\Throwable $e) {
        return '';
    }
}

/**
 * Whether a database server version string meets the floor: MySQL 5.7.5+ or MariaDB 10.2+.
 * 5.7.5 is where GET_LOCK() became reentrant per-connection, which the migration runner relies on.
 *
 * @param string $serverInfo as reported by the server, e.g. "8.0.36" or "5.5.5-10.11.6-MariaDB"
 *
 * @return bool
 * @since 6.4.0
 */
function install_db_version_supported(string $serverInfo): bool
{
    // Older MariaDB clients see a "5.5.5-" prefix in front of the real version.
    $info = preg_replace('/^5\.5\.5-/', '', trim($serverInfo));
    if (!preg_match('/^(\d+\.\d+(?:\.\d+)?)/', $info, $m)) {
        return false;
    }

    $floor = stripos($info, 'mariadb') !== false ? '10.2.0' : '5.7.5';

    return version_compare($m[1], $floor, '>=');
}

/**
 * Whether a PHP version meets the floor (SystemChecks::PHP_FLOOR).
 *
 * @param string $version e.g. PHP_VERSION
 *
 * @return bool
 * @since 7.1.0
 */
function install_php_version_supported(string $version): bool
{
    return version_compare($version, SystemChecks::PHP_FLOOR, '>=');
}

/**
 * Whether every requirement to install Shopclass is met.
 *
 * @param array<string,array{requirement:string,fn:bool,solution:string}> $array
 *
 * @return bool True when nothing is missing
 * @since 6.3.0
 */
function requirements_met($array)
{
    foreach ($array as $v) {
        if (!$v['fn']) {
            return false;
        }
    }

    return true;
}

/**
 * Check if some of the requirements to install Shopclass are correct or not
 *
 * @param array<string,array{requirement:string,fn:bool,solution:string}> $array
 *
 * @return bool True when at least one requirement is NOT met
 * @deprecated since 6.3.0 use requirements_met() instead, which answers the way its name reads
 * @see requirements_met()
 * @since 1.2
 */
function check_requirements($array)
{
    return !requirements_met($array);
}

/**
 * Turn a MySQL/mysqli error code into a plain-language message a non-technical
 * site owner can act on. Single source of truth shared by the install routine
 * and the "Test connection" endpoint so both speak the same words.
 *
 * The message answers, in order: what happened, whose side it is on, what to do
 * next — never a bare "Error number: N". Any host/database name folded in comes
 * from the installer form and MUST be escaped at render time (osc_esc_html for
 * HTML, json_encode for the JSON endpoint); it is left raw here so the caller
 * controls the context.
 *
 * @param int   $code Connection or query error number
 * @param array $ctx  Optional context: 'dbhost', 'dbname'
 *
 * @return array{error: string, field: ?string} Message plus the form field to
 *         flag, when the error points at one.
 */
function install_db_error_message($code, array $ctx = array())
{
    $host   = isset($ctx['dbhost']) ? $ctx['dbhost'] : '';
    $dbname = isset($ctx['dbname']) ? $ctx['dbname'] : '';

    switch ((int)$code) {
        case 2002:
        case 2003:
        case 2005:
            return array(
                'error' => sprintf(
                    __("We couldn't reach a database server at %s. If your site and database are on the "
                        . "same hosting, 'localhost' is usually the right host."),
                    $host
                ),
                'field' => 'dbhost',
            );
        case 1045:
            return array(
                'error' => __('The database server rejected that username and password. Re-copy them from '
                    . 'your hosting panel — passwords are easy to mistype.'),
                'field' => 'password',
            );
        case 1044:
            return array(
                'error' => sprintf(
                    __("That user connected, but the database %s does not exist or the user isn't allowed "
                        . 'to use it. In your hosting panel, create the database and give the user access to it.'),
                    $dbname
                ),
                'field' => 'dbname',
            );
        case 1049:
            return array(
                'error' => sprintf(
                    __("There's no database called %s yet. Open More options below and let ShopClass create "
                        . 'it for you, or create it in your hosting panel first.'),
                    $dbname
                ),
                'field' => 'dbname',
            );
        case 1006:
            return array(
                'error' => __("This user isn't allowed to create databases. Create the database in your "
                    . 'hosting panel first, then leave "Create the database" unchecked.'),
                'field' => 'createdb',
            );
        case 1050:
            return array(
                'error' => __('This database already has ShopClass tables in it. Choose a different table '
                    . 'prefix under More options, or point ShopClass at an empty database.'),
                'field' => 'tableprefix',
            );
        case 1142:
        case 1471:
            return array(
                'error' => __("The user connected, but isn't allowed to write to this database. Grant it "
                    . 'full privileges on the database and try again.'),
                'field' => 'username',
            );
        default:
            return array(
                'error' => sprintf(
                    __('The database returned an unexpected error (code %s). Your hosting support will '
                        . 'recognise this number.'),
                    (int)$code
                ),
                'field' => null,
            );
    }
}

/**
 * Whether the database already has Shopclass tables with this prefix. The prefix is escaped so
 * it cannot act as a LIKE wildcard.
 *
 * @param mysqli $db
 * @param string $prefix
 *
 * @return bool
 */
function install_prefix_in_use(mysqli $db, string $prefix): bool
{
    $count = (new \mindstellar\database\Connection($db))->scalar(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE BINARY ? ESCAPE \'!\'',
        array(\mindstellar\database\TablePrefix::like($prefix))
    );

    return (int) $count > 0;
}

/**
 * Whether the Shopclass tables under this prefix are an install that never finished: the
 * sentinel row the last step writes is missing.
 *
 * @param mysqli $db
 * @param string $prefix a validated table prefix
 *
 * @return bool
 */
function install_is_unfinished(mysqli $db, string $prefix): bool
{
    try {
        $res = $db->query('SELECT COUNT(*) FROM `' . $prefix . "t_preference` WHERE s_name = 'osclass_installed'");
    } catch (mysqli_sql_exception $e) {
        // Only a missing table means unfinished; a damaged or locked one may be a real site.
        return (int) $e->getCode() === 1146;
    }

    return $res instanceof mysqli_result && (int) $res->fetch_row()[0] === 0;
}

/**
 * Drop the tables of an unfinished install: only the tables the installer creates.
 *
 * @param mysqli $db
 * @param string $prefix a validated table prefix
 *
 * @return void
 */
function install_drop_unfinished(mysqli $db, string $prefix): void
{
    preg_match_all('/CREATE TABLE \/\*TABLE_PREFIX\*\/(\w+)/', (string) file_get_contents(ABS_PATH . 'oc-includes/osclass/installer/struct.sql'), $m);
    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    foreach (array_merge($m[1], array('t_migration')) as $table) {
        $db->query('DROP TABLE IF EXISTS `' . $prefix . $table . '`');
    }
    $db->query('SET FOREIGN_KEY_CHECKS = 1');
}

/**
 * @return array{error: string, field: string}
 */
function install_unfinished_message(): array
{
    return array(
        'error' => __('This database has a ShopClass install that did not finish. Turn on "Remove the '
            . 'unfinished install" under More options to start again.'),
        'field' => 'reset_unfinished',
    );
}

/**
 * Try the database settings entered on step 2 without committing to them, so the
 * owner can confirm the connection works before running the real install. This
 * is the installer's biggest fear-reducer.
 *
 * Uses only ad-hoc connections — it must NEVER establish the shared singleton,
 * or a wrong password typed here would poison the real install that follows.
 *
 * @return array{ok: bool, level: string, message: string, field: ?string}
 *         level is 'success' | 'warning' | 'error'; field names the form field
 *         to flag, when the result points at one.
 */
function install_test_db_connection()
{
    $dbhost      = Params::getParam('dbhost');
    $dbname      = Params::getParam('dbname');
    $username    = Params::getParam('username');
    $password    = Params::getParam('password', false, false);
    $tableprefix = Params::getParam('tableprefix');
    $createdb    = Params::getParam('createdb') != '';
    $ctx         = array('dbhost' => $dbhost, 'dbname' => $dbname);

    if ($tableprefix === '') {
        $tableprefix = 'oc_';
    }

    if ($dbhost === '' || $dbname === '' || $username === '') {
        return array(
            'ok'      => false,
            'level'   => 'error',
            'message' => __('Fill in the host, database name and username first.'),
            'field'   => $dbhost === '' ? 'dbhost' : ($dbname === '' ? 'dbname' : 'username'),
        );
    }
    if (!preg_match('/^[A-Za-z0-9_]+$/', $tableprefix)) {
        return array(
            'ok'      => false,
            'level'   => 'error',
            'message' => __('The table prefix can only contain letters, numbers and underscores.'),
            'field'   => 'tableprefix',
        );
    }

    // When asked to create the database, the meaningful test is whether the
    // admin credentials can reach the server at all.
    if ($createdb) {
        $adminUser = Params::getParam('admin_username');
        $adminPwd  = Params::getParam('admin_password', false, false);
        $probe     = new \mindstellar\database\ConnectionManager($dbhost, $adminUser, $adminPwd, '');
        $code      = $probe->getErrorConnectionLevel();
        if ($code > 0) {
            $msg = install_db_error_message($code, $ctx);

            return array('ok' => false, 'level' => 'error', 'message' => $msg['error'], 'field' => $msg['field']);
        }

        return array(
            'ok'      => true,
            'level'   => 'success',
            'message' => sprintf(
                __('Connected to the server. The database %s will be created during install.'),
                $dbname
            ),
            'field'   => null,
        );
    }

    // Otherwise connect as the real user, to the target database.
    $probe = new \mindstellar\database\ConnectionManager($dbhost, $username, $password, $dbname);
    $code  = $probe->getErrorConnectionLevel();
    if ($code === 0) {
        $code = $probe->getErrorLevel();
    }
    if ($code > 0) {
        $msg = install_db_error_message($code, $ctx);

        return array('ok' => false, 'level' => 'error', 'message' => $msg['error'], 'field' => $msg['field']);
    }

    // Connected. Warn early if this prefix already has Shopclass tables.
    $db = $probe->getHandle();
    if ($db instanceof mysqli) {
        $prefixInUse = install_prefix_in_use($db, $tableprefix);
        if ($prefixInUse && install_is_unfinished($db, $tableprefix)) {
            if (Params::getParam('reset_unfinished') == '') {
                $msg = install_unfinished_message();

                return array('ok' => false, 'level' => 'warning', 'message' => $msg['error'], 'field' => $msg['field']);
            }

            return array(
                'ok'      => true,
                'level'   => 'success',
                'message' => sprintf(__('Connected to %s. The unfinished install will be removed when you continue.'), $dbname),
                'field'   => null,
            );
        }
        if ($prefixInUse) {
            return array(
                'ok'      => false,
                'level'   => 'warning',
                'message' => __('Connected, but this database already has ShopClass tables with that '
                    . 'prefix. Choose a different table prefix under More options, or use an empty database.'),
                'field'   => 'tableprefix',
            );
        }
        // Connecting is not enough: the install creates tables, so try one.
        $table = '`' . $tableprefix . 'install_probe`';
        try {
            $db->query('CREATE TABLE ' . $table . ' (i INT)');
            $db->query('DROP TABLE ' . $table);
        } catch (mysqli_sql_exception $e) {
            $msg = install_db_error_message($e->getCode(), $ctx);

            return array('ok' => false, 'level' => 'error', 'message' => $msg['error'], 'field' => $msg['field']);
        }
    }

    return array(
        'ok'      => true,
        'level'   => 'success',
        'message' => sprintf(__('Connected to %s. Ready to install.'), $dbname),
        'field'   => null,
    );
}

/**
 * Per-session installer nonce. The installer runs before any preference exists
 * (so osc_csrf_check() cannot yet work), so state-changing installer requests
 * carry this token instead. Created on first render, stable for the session.
 *
 * @return string
 */
function install_nonce()
{
    $nonce = Session::getInstance()->_get('install_nonce');
    if (!$nonce) {
        $nonce = bin2hex(random_bytes(16));
        Session::getInstance()->_set('install_nonce', $nonce);
    }

    return $nonce;
}

/**
 * Verify the nonce submitted with a state-changing installer request against the
 * one stored in the session, in constant time.
 *
 * @return bool
 */
function install_nonce_check()
{
    $token   = (string)Params::getParam('install_nonce');
    $session = (string)Session::getInstance()->_get('install_nonce');

    return $token !== '' && $session !== '' && hash_equals($session, $token);
}

/**
 * insert/update preference allow_report_osclass
 *
 * @param int|string $value Boolean preference value, 1 or 0
 *
 * @return void
 */
function set_allow_report_osclass($value)
{
    $values = array(
        's_section' => 'osclass',
        's_name'    => 'allow_report_osclass',
        's_value'   => $value,
        'e_type'    => 'BOOLEAN'
    );

    Preference::getInstance()->insert($values);
}

/**
 * Install Shopclass database
 *
 * @return array{error:string,field?:string}|false False on success, an error payload otherwise
 * @since 1.2
 *
 */
function oc_install()
{
    $dbhost      = Params::getParam('dbhost');
    $dbname      = Params::getParam('dbname');
    $username    = Params::getParam('username');
    $password    = Params::getParam('password', false, false);
    $tableprefix = Params::getParam('tableprefix');
    $createdb    = false;
    require_once LIB_PATH . 'osclass/helpers/hSecurity.php';

    if (!$tableprefix) {
        $tableprefix = 'oc_';
    }

    // The table prefix becomes a SQL identifier: it is concatenated into the
    // table names every later query targets, and identifiers cannot be bound as
    // parameters. Whoever submits the installer form controls it, so validate it
    // strictly here — a stray backtick or comment must not be able to break out
    // of an identifier. Prefixes are code-facing and near-always [A-Za-z0-9_].
    if (!preg_match('/^[A-Za-z0-9_]+$/', $tableprefix)) {
        return array(
            'error' => __('The table prefix can only contain letters, numbers and underscores.'),
            'field' => 'tableprefix',
        );
    }

    // The site language row is built from the language's files, so a language that is not on
    // disk stops the install here, before any table is created.
    if (!isset(osc_listLocales()[osc_current_admin_locale()]['locale_code'])) {
        return array(
            'error' => sprintf(__('The language %s is not installed.'), osc_current_admin_locale()),
        );
    }

    // A site that already has database settings installs only into that database. Without
    // this, a visitor who reached the form on a live site could point config.php at theirs.
    if (osc_is_configured() && !(($dbhost === DB_HOST || (defined('DB_PORT') && $dbhost === DB_HOST . ':' . DB_PORT))
        && $dbname === DB_NAME && $username === DB_USER
        && $tableprefix === DB_TABLE_PREFIX && hash_equals((string)DB_PASSWORD, (string)$password))
    ) {
        return array(
            'error' => defined('OSC_CONFIG_FROM_ENV') && OSC_CONFIG_FROM_ENV
                ? __('Enter the database settings this site is configured with in its environment.')
                : __('This site already has database settings in config.php. Enter the same ones, or delete config.php to use a different database.'),
            'field' => 'dbname',
        );
    }

    if (Params::getParam('createdb') != '') {
        $createdb = true;
    }

    if ($createdb) {
        $adminuser = Params::getParam('admin_username');
        $adminpwd  = Params::getParam('admin_password', false, false);

        // Probe with an ad-hoc connection: it must never become the shared
        // singleton, so a wrong password here can't poison later queries.
        $adminInstance = new \mindstellar\database\ConnectionManager($dbhost, $adminuser, $adminpwd, '');
        $error_num   = $adminInstance->getErrorConnectionLevel();

        if ($error_num > 0) {
            return install_db_error_message($error_num, array('dbhost' => $dbhost, 'dbname' => $dbname));
        }

        // Bound to the admin handle rather than the shared one: the database this
        // statement creates does not exist yet, so there is nothing to connect to.
        $adminDb = new \mindstellar\database\Connection($adminInstance->getHandle());
        // Backtick-quote the database name (escaping any backtick) so a name with
        // a hyphen or other punctuation — common on shared hosting — is created
        // safely and can't break out of the identifier.
        $quotedDbName = '`' . str_replace('`', '``', $dbname) . '`';

        try {
            $adminDb->execute(sprintf(
                "CREATE DATABASE IF NOT EXISTS %s DEFAULT CHARACTER SET 'utf8mb4' COLLATE 'utf8mb4_general_ci'",
                $quotedDbName
            ));
        } catch (\mindstellar\database\DbException $e) {
            // MySQL reports a refused CREATE DATABASE as 1044, access denied to that database.
            $code = (int) $e->getCode() === 1044 ? 1006 : $e->getCode();

            return install_db_error_message($code, array('dbhost' => $dbhost, 'dbname' => $dbname));
        }

        unset($dbInstance, $adminDb, $adminInstance);
    }

    // Ad-hoc probe of the real Shopclass credentials (still not the singleton).
    $dbInstance      = new \mindstellar\database\ConnectionManager($dbhost, $username, $password, $dbname);
    $error_num = $dbInstance->getErrorConnectionLevel();

    if ($error_num == 0) {
        $error_num = $dbInstance->getErrorLevel();
    }

    if ($error_num > 0) {
        return install_db_error_message($error_num, array('dbhost' => $dbhost, 'dbname' => $dbname));
    }
    // Stop before anything is created, so an existing site's database is left as it was.
    $handle = $dbInstance->getHandle();
    if ($handle instanceof mysqli && install_prefix_in_use($handle, $tableprefix)) {
        if (!install_is_unfinished($handle, $tableprefix)) {
            return install_db_error_message(1050, array('dbhost' => $dbhost, 'dbname' => $dbname));
        }
        if (Params::getParam('reset_unfinished') == '') {
            return install_unfinished_message();
        }
        install_drop_unfinished($handle, $tableprefix);
    }

    // When the configuration comes from the environment there is no config.php
    // to write or check — the database settings are managed externally.
    //
    // So an env-only install does NOT get OSC_DB_STRICT_MODE, which a config.php
    // install has written into it below: there is no file to write it to, and
    // defaulting it on for every OSC_CONFIG_FROM_ENV deploy would flip existing
    // containers to strict on their next image pull. config-loader.php cannot tell
    // the two apart — it runs before the database is reachable, and config.php is
    // the only marker of a fresh install there is. Set OSC_DB_STRICT_MODE=1 in the
    // environment to opt a container in.
    $writesConfig = !(defined('OSC_CONFIG_FROM_ENV') && OSC_CONFIG_FROM_ENV);

    if ($writesConfig) {
        if (file_exists(ABS_PATH . 'config.php')) {
            if (!is_writable(ABS_PATH . 'config.php')) {
                return array('error' => __("Can't write in config.php file. Check if the file is writable."));
            }
            create_config_file($dbname, $username, $password, $dbhost, $tableprefix);
        } else {
            if (!file_exists(ABS_PATH . 'config-sample.php')) {
                return array(
                    'error' => __("config-sample.php doesn't exist. Check if everything is "
                        . 'decompressed correctly.')
                );
            }
            if (!is_writable(ABS_PATH)) {
                return array('error' => __('Can\'t copy config-sample.php. Check if the root directory is writable.'));
            }
        }
    }

    define_install_constants($dbhost, $dbname, $username, $password, $tableprefix);

    // Establish the shared singleton connection now. Every write below — the DAO
    // models, the migration ledger and the parameterized osc_db_* API — resolves
    // this same handle, so they all run over one connection to the new schema.
    $conn = \mindstellar\database\ConnectionManager::getInstance(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
    $c_db = $conn->getHandle();
    $db   = new \mindstellar\database\Connection($c_db);

    $sql = file_get_contents(ABS_PATH . 'oc-includes/osclass/installer/struct.sql');

    try {
        $db->executeScript($sql);
    } catch (\mindstellar\database\DbException $e) {
        return install_db_error_message($e->getCode(), array('dbhost' => $dbhost, 'dbname' => $dbname));
    }

    // Schema is already at target state; record every migration as applied without running it.
    $runner = new mindstellar\migration\MigrationRunner($db, ABS_PATH . 'oc-includes/osclass/installer/migrations');
    $runner->ensureLedger();
    $runner->baseline();

    $locales = osc_listLocales();
    $values  = array(
        'pk_c_code'         => osc_current_admin_locale(),
        's_name'            => $locales[osc_current_admin_locale()]['name'],
        's_short_name'      => $locales[osc_current_admin_locale()]['short_name'],
        's_description'     => $locales[osc_current_admin_locale()]['description'],
        's_version'         => $locales[osc_current_admin_locale()]['version'],
        's_direction'       => $locales[osc_current_admin_locale()]['direction'],
        's_author_name'     => $locales[osc_current_admin_locale()]['author_name'],
        's_author_url'      => $locales[osc_current_admin_locale()]['author_url'],
        's_currency_format' => $locales[osc_current_admin_locale()]['currency_format'],
        's_date_format'     => $locales[osc_current_admin_locale()]['date_format'],
        'b_enabled'         => 1,
        'b_enabled_bo'      => 1
    );

    if (isset($locales[osc_current_admin_locale()]['stop_words'])) {
        $values['s_stop_words'] = $locales[osc_current_admin_locale()]['stop_words'];
    }

    // The site language row must exist before the mail templates import: those
    // rows carry a foreign key to t_locale. Written through the parameterized
    // query builder (bound values, one prepared statement).
    try {
        \mindstellar\database\Db::table(DB_TABLE_PREFIX . 't_locale')->insert($values);
    } catch (\Throwable $e) {
        error_log('Shopclass install: could not save the site language row: ' . $e->getMessage());

        return array(
            'error' => __("Setup couldn't save the site language. The database user may not be able to "
                . 'write to the database — grant it full privileges and try again.')
        );
    }

    $required_files = array(
        ABS_PATH . 'oc-includes/osclass/installer/basic_data.sql',
        ABS_PATH . 'oc-includes/osclass/installer/pages.sql',

    );

    $sql = '';
    foreach ($required_files as $file) {
        if (!file_exists($file)) {
            return array('error' => sprintf(__('The file %s doesn\'t exist'), $file));
        }

        $sql .= file_get_contents($file);
    }

    try {
        $db->executeScript($sql);
        // ImageMagick keeps photo colours, so a new site uses it where it is loaded.
        if (extension_loaded('imagick')) {
            $db->execute('UPDATE ' . DB_TABLE_PREFIX . "t_preference SET s_value = '1' WHERE s_section = 'osclass' AND s_name = 'use_imagick'");
        }
    } catch (\mindstellar\database\DbException $e) {
        return install_db_error_message($e->getCode(), array('dbhost' => $dbhost, 'dbname' => $dbname));
    }

    // Email templates, after pages.sql has created the rows they describe. The
    // chosen language ships its own set; where it does not, the bundled English one
    // is imported under that language rather than under en_US, so the site still has
    // templates for the locale it actually runs in.
    $mail_json = ABS_PATH . 'oc-content/languages/' . osc_current_admin_locale() . '/mail.json';
    if (!file_exists($mail_json)) {
        $mail_json = ABS_PATH . 'oc-includes/osclass/installer/mail.json';
    }

    $mail_templates = @file_get_contents($mail_json);
    if ($mail_templates === false) {
        return array('error' => sprintf(__('The file %s doesn\'t exist'), $mail_json));
    }

    $decoded = json_decode($mail_templates, true);
    if (is_array($decoded)) {
        $decoded['language'] = osc_current_admin_locale();
        $mail_templates      = json_encode($decoded);
    }

    Page::getInstance()->importEmailJsonTemplates($mail_templates);

    // Seed the installer's own preference rows through the parameterized API,
    // grouped in one transaction so a mid-write failure leaves none of them
    // behind. REPLACE INTO (matching Preference::replace) keeps a retry
    // idempotent instead of hitting a duplicate key.
    try {
        $prefTable   = DB_TABLE_PREFIX . 't_preference';
        $adminLocale = osc_current_admin_locale();
        \mindstellar\database\Db::transaction(static function () use ($prefTable, $adminLocale) {
            $replace = "REPLACE INTO $prefTable (s_name, s_value, s_section, e_type) VALUES (?, ?, ?, ?)";
            \mindstellar\database\Db::execute($replace, array('language', $adminLocale, 'osclass', 'STRING'));
            \mindstellar\database\Db::execute($replace, array('admin_language', $adminLocale, 'osclass', 'STRING'));
            \mindstellar\database\Db::execute($replace, array('csrf_name', 'CSRF' . mt_rand(0, mt_getrandmax()), 'osclass', 'STRING'));
            \mindstellar\database\Db::execute($replace, array('csrf_secret', bin2hex(random_bytes(32)), 'osclass', 'STRING'));
        });
    } catch (\Throwable $e) {
        error_log('Shopclass install: seeding preferences failed: ' . $e->getMessage());

        return array(
            'error' => __('Setup could not finish writing its initial settings. Nothing partial was saved '
                . '— press the button to try again.')
        );
    }

    if ($writesConfig) {
        copy_config_file($dbname, $username, $password, $dbhost, $tableprefix);
    }
    // The site step creates the admin; it runs only after this session installed the database.
    Session::getInstance()->_set('install_db_done', 1);

    return false;
}

/**
 * Insert the starter category tree for a site type.
 *
 * @param string $type 'classifieds' or 'shop'
 *
 * @return int Number of categories written
 * @throws \InvalidArgumentException when the type is unknown
 */
function install_seed_categories(string $type): int
{
    if (!SiteMode::isValid($type)) {
        throw new \InvalidArgumentException('Unknown site type: ' . $type);
    }
    require_once LIB_PATH . 'osclass/formatting.php';

    if (!function_exists('osc_apply_filter')) {
        /**
         * Installer stand-in for the plugin filter helper: returns the value unchanged.
         *
         * @param string $dummyfilter Filter name, ignored
         * @param mixed  $str
         *
         * @return mixed The value it was given
         */
        // @phpstan-ignore function.inner (installer-only stand-in, declared once)
        function osc_apply_filter($dummyfilter, $str)
        {
            return $str;
        }
    }

    $rows      = require LIB_PATH . 'osclass/installer/data/categories-' . $type . '.php';
    $locale    = osc_current_admin_locale();
    $mCat      = Category::getInstance();
    $positions = array();
    foreach ($rows as $row) {
        $parent                    = $row['parent'];
        $key                       = (string) $parent;
        $positions[$key]           = ($positions[$key] ?? 0) + 1;
        $fields                    = array(
            'pk_i_id'            => $row['id'],
            'fk_i_parent_id'     => $parent,
            'i_position'         => $positions[$key],
            'i_expiration_days'  => 0,
            'b_enabled'          => 1,
        );
        $mCat->insert($fields, array($locale => array('s_name' => $row['name'])));
    }

    return count($rows);
}

/**
 * Add the sample custom fields and listings for a site type; see SampleData::install().
 *
 * @param string      $type     'classifieds' or 'shop'
 * @param string|null $imageDir folder of photos named like the sample's 'image' keys; no photos when null
 *
 * @return array{listings: int, failed: int, errors: string[]}
 * @throws \InvalidArgumentException when the type is unknown
 */
function install_seed_sample(string $type, ?string $imageDir = null): array
{
    require_once LIB_PATH . 'osclass/helpers/hKv.php';

    return (new \mindstellar\install\SampleData())->install($type, $imageDir, \mindstellar\install\SiteDetails::chosenCountry());
}

/**
 * Load the helpers the starter content and sample listings call; the installer's bootstrap leaves them out.
 *
 * @return void
 */
function install_load_seed_helpers(): void
{
    foreach (array('hSecurity', 'hValidate', 'hUsers', 'hItems', 'hFields', 'hKv', 'hTheme', 'hBilling') as $helper) {
        require_once LIB_PATH . 'osclass/helpers/' . $helper . '.php';
    }
}

/**
 * Write what the Your-site step chose: the category tree, the example page and, if asked, all the sample data.
 * Each part is skipped when it is there already, so a second call resumes. Non-fatal: a failure is
 * logged and flagged for the finish screen, and the site still installs.
 *
 * @param string                                  $type   'classifieds' or 'shop'
 * @param bool                                    $sample add sample custom fields and listings
 * @param \mindstellar\install\SamplePhotos|null $photos where the sample photos come from; the pinned download when null
 *
 * @return bool True when everything was written
 */
function install_seed_site(string $type, bool $sample, ?\mindstellar\install\SamplePhotos $photos = null): bool
{
    $ok = install_seed_starter($type);
    if ($sample && $ok) {
        $photos ??= new \mindstellar\install\SamplePhotos();
        try {
            $ok = install_sample_result((new \mindstellar\install\SampleData())->install($type, $photos->fetch(), \mindstellar\install\SiteDetails::chosenCountry()));
        } catch (\Throwable $e) {
            error_log('Shopclass install: sample data could not be added: ' . $e->getMessage());
            $ok = false;
        } finally {
            $photos->clean();
        }
    }
    if (!$ok) {
        Session::getInstance()->_set('install_sample_warning', 1);
    }

    return $ok;
}

/**
 * Write the category tree and the example page, unless a category exists already.
 *
 * @param string $type 'classifieds' or 'shop'
 *
 * @return bool false when they could not be written
 */
function install_seed_starter(string $type): bool
{
    if (\mindstellar\database\Db::selectOne('SELECT pk_i_id FROM ' . DB_TABLE_PREFIX . 't_category LIMIT 1') !== null) {
        return true;
    }
    try {
        install_seed_categories($type);
        install_seed_page();
    } catch (\Throwable $e) {
        error_log('Shopclass install: starter content could not be added: ' . $e->getMessage());

        return false;
    }

    return true;
}

/**
 * Log what went wrong while adding sample listings.
 *
 * @param array{listings: int, failed: int, errors: string[]} $result SampleData::install() or installBatch()
 *
 * @return bool false when a listing could not be saved
 */
function install_sample_result(array $result): bool
{
    if ($result['errors'] !== array()) {
        error_log('Shopclass install: sample data was added with errors: ' . implode('; ', $result['errors']));
    }

    return $result['failed'] === 0;
}

/**
 * One step of adding sample data in the browser, one request each so no request runs into a
 * shared host's time limit: sample_photos fetches the photo pack, sample_batch adds one batch of listings.
 * The photo folder is removed after the last batch.
 *
 * @param string                                  $action sample_photos or sample_batch
 * @param int                                     $batch  from 0 to SampleData::batches() - 1
 * @param \mindstellar\install\SamplePhotos|null $photos where the photos come from; the pinned download when null
 *
 * @return array{ok:bool}
 */
function install_sample_step(string $action, int $batch, ?\mindstellar\install\SamplePhotos $photos = null): array
{
    $choice  = install_site_choice();
    $session = Session::getInstance();
    $data    = new \mindstellar\install\SampleData();
    if (!$choice['sample']) {
        return array('ok' => false);
    }
    $photos ??= new \mindstellar\install\SamplePhotos();
    if ($action === 'sample_photos') {
        $folder = $photos->fetch();
        $session->_set('install_sample_photos', (string) $folder);
        if ($folder === null) {
            $session->_set('install_sample_photos_failed', 1);
        }

        return array('ok' => $folder !== null);
    }
    $last = $data->batches($choice['type']) - 1;
    if ($action !== 'sample_batch' || $batch < 0 || $batch > $last) {
        return array('ok' => false);
    }
    $folder = (string) $session->_get('install_sample_photos');
    try {
        $ok = install_sample_result($data->installBatch($choice['type'], $batch, $photos->owns($folder) ? $folder : null, \mindstellar\install\SiteDetails::chosenCountry()));
    } catch (\Throwable $e) {
        error_log('Shopclass install: sample data could not be added: ' . $e->getMessage());
        $ok = false;
    }
    if (!$ok) {
        $session->_set('install_sample_warning', 1);
    }
    if ($batch === $last) {
        install_discard_sample_photos($photos);
    }

    return array('ok' => $ok);
}

/**
 * Remove the photo folder the sample steps unpacked, if one is left.
 *
 * @param \mindstellar\install\SamplePhotos|null $photos the default work folder when null
 *
 * @return void
 */
function install_discard_sample_photos(?\mindstellar\install\SamplePhotos $photos = null): void
{
    $session = Session::getInstance();
    $folder  = (string) $session->_get('install_sample_photos');
    if ($folder !== '') {
        ($photos ?? new \mindstellar\install\SamplePhotos())->discard($folder);
        $session->_set('install_sample_photos', '');
    }
}

/**
 * Install Storefront from the catalogue when it is not on disk, as the newest release this core can run.
 * A release zip bundles it, so this matters for git checkouts. Failing leaves the site without a public theme.
 *
 * @param array<int, array<string,mixed>>|null            $versions Storefront's catalogue releases; read from the catalogue when null
 * @param callable(array<string,mixed>): array<string,mixed>|null $fetcher   installs a release and returns the Installer result
 *
 * @return bool True when Storefront is on disk
 */
function install_fallback_theme(?array $versions = null, ?callable $fetcher = null): bool
{
    if (is_dir(CONTENT_PATH . 'themes/storefront')) {
        return true;
    }
    $versions ??= \mindstellar\market\Catalog::forThemes()->updates(true)['storefront'] ?? array();
    $entry      = \mindstellar\market\Compatibility::pickBestVersion($versions);
    if ($entry === null) {
        return false;
    }
    $fetcher ??= static fn (array $release): array => \mindstellar\market\Installer::forThemes()->install('storefront', $release);
    $result    = $fetcher($entry);

    return !empty($result['ok']);
}

/**
 * Insert the default example page.
 *
 * @return void
 */
function install_seed_page(): void
{
    require LIB_PATH . 'osclass/installer/basic_data.php';
    /** @var array<string, mixed> $page */
    Page::getInstance()->insert(
        array(
            's_internal_name' => $page['s_internal_name'],
            'b_indelible'     => 0,
            's_meta'          => json_encode('')
        ),
        array(
            osc_current_admin_locale() => array(
                's_title' => $page['s_title'],
                's_text'  => $page['s_text']
            )
        )
    );
}

/**
 * Define the database and path constants the rest of the installer needs, if not already set.
 *
 * @param string $dbhost
 * @param string $dbname
 * @param string $username
 * @param string $password
 * @param string $tableprefix
 *
 * @return void
 */
function define_install_constants($dbhost, $dbname, $username, $password, $tableprefix)
{

    defined('DB_NAME') or define('DB_NAME', $dbname);
    defined('DB_USER') or define('DB_USER', $username);
    defined('DB_PASSWORD') or define('DB_PASSWORD', $password);
    defined('DB_HOST') or define('DB_HOST', $dbhost);
    defined('DB_TABLE_PREFIX') or define('DB_TABLE_PREFIX', $tableprefix);
    defined('REL_WEB_URL') or define('REL_WEB_URL', get_relative_url());
    defined('WEB_PATH') or define('WEB_PATH', get_absolute_url());
}

/**
 * Create config file from scratch
 *
 * @param string $dbname      Database name
 * @param string $username    User of the database
 * @param string $password    Password for user of the database
 * @param string $dbhost      Database host
 * @param string $tableprefix Prefix for table names
 *
 * @return void
 * @since 1.2
 *
 */
function create_config_file($dbname, $username, $password, $dbhost, $tableprefix)
{
    [$abs_url, $rel_url] = install_urls();
    [$dbname, $username, $password, $dbhost, $tableprefix, $abs_url, $rel_url] = array_map(
        'install_config_literal',
        [$dbname, $username, $password, $dbhost, $tableprefix, $abs_url, $rel_url]
    );
    $config_text = <<<CONFIG
<?php
/**
 * The base MySQL settings of Shopclass
 */

/** MySQL database name for Shopclass */
define('DB_NAME', getenv('DB_NAME') ?: '$dbname');

/** MySQL database username */
define('DB_USER', getenv('DB_USER') ?: '$username');

/** MySQL database password */
define('DB_PASSWORD', getenv('DB_PASSWORD') ?: '$password');

/** MySQL hostname (an environment variable, when set, overrides this) */
define('DB_HOST', getenv('DB_HOST') ?: '$dbhost');

/** Database Table prefix */
define('DB_TABLE_PREFIX', getenv('DB_TABLE_PREFIX') ?: '$tableprefix');

/**
 * Keep the server's own strict SQL modes instead of relaxing them.
 *
 * With this on, a value the column cannot hold is rejected rather than silently
 * cut short or clamped. Remove the line to go back to the relaxed modes.
 */
define('OSC_DB_STRICT_MODE', true);

define('REL_WEB_URL', '$rel_url');

defined('WEB_PATH') or define('WEB_PATH', '$abs_url');

CONFIG;

    if (file_put_contents(ABS_PATH . 'config.php', $config_text) !== false) {
        install_config_chmod(ABS_PATH . 'config.php');
    }
}

/**
 * Site URL and path for config.php. A CLI run has no request to derive them from,
 * so the CLI installer defines them up front.
 *
 * @return string[] [absolute URL, relative path]
 */
function install_urls()
{
    if (PHP_SAPI === 'cli' && defined('WEB_PATH') && defined('REL_WEB_URL')) {
        return [WEB_PATH, REL_WEB_URL];
    }

    return [get_absolute_url(), get_relative_url()];
}

/**
 * A value made safe to place inside a single-quoted PHP string in config.php.
 *
 * @param string $value
 *
 * @return string
 */
function install_config_literal($value)
{
    return addcslashes((string) $value, "'\\");
}

/**
 * Whether a site address is a plain http(s) URL that config.php can hold.
 *
 * @param string $url
 *
 * @return bool
 */
function install_web_url_valid($url)
{
    return filter_var($url, FILTER_VALIDATE_URL) !== false
        && preg_match('#^https?://[^\'\\\\?\#]+$#i', (string) $url) === 1;
}

/**
 * Make config.php readable by the web server but writable only by its owner.
 * Skipped when another user owns the file, where chmod() cannot work.
 *
 * @param string $path
 *
 * @return void
 */
function install_config_chmod($path)
{
    $owner = @fileowner($path);
    if ($owner !== false && (!function_exists('posix_geteuid') || $owner === posix_geteuid())) {
        @chmod($path, 0644);
    }
}

/**
 * Create config from config-sample.php file
 *
 * @param string $dbname
 * @param string $username
 * @param string $password
 * @param string $dbhost
 * @param string $tableprefix
 *
 * @return bool False when config-sample.php cannot be read or config.php cannot be written
 * @since 1.2
 */
function copy_config_file($dbname, $username, $password, $dbhost, $tableprefix)
{
    // Prepare variables
    [$abs_url, $rel_url] = install_urls();
    [$dbname, $username, $password, $dbhost, $tableprefix, $abs_url, $rel_url] = array_map(
        'install_config_literal',
        [$dbname, $username, $password, $dbhost, $tableprefix, $abs_url, $rel_url]
    );

    // Load config sample
    $config_sample_path = ABS_PATH . 'config-sample.php';
    $config_sample = file($config_sample_path);
    if (!$config_sample) {
        // Handle file loading error
        return false;
    }

    // Only the quoted placeholders, in one pass: the bare words also appear in the
    // sample's comments, and a value already written must not be replaced again.
    $config_text = strtr(implode('', $config_sample), array(
        "'database_name'" => "'$dbname'",
        "'username'"      => "'$username'",
        "'password'"      => "'$password'",
        "'db_host'"       => "'$dbhost'",
        "'oc_'"           => "'$tableprefix'",
        "'rel_here'"      => "'$rel_url'",
        "'web_path_here'" => "'$abs_url'",
    ));

    // Write to config.php
    $config_path = ABS_PATH . 'config.php';
    $write_success = file_put_contents($config_path, $config_text);
    if (!$write_success) {
        // Handle write error
        return false;
    }

    install_config_chmod($config_path);

    return true;
}

/**
 * Whether the site has database settings but its database cannot be used right now: the
 * server is down, the password is wrong, or a table is damaged. A missing database or
 * missing tables is a site to install, not an outage.
 *
 * @return bool
 */
function install_database_unreachable(): bool
{
    require_once LIB_PATH . 'osclass/config-loader.php';
    if (!osc_is_configured()) {
        return false;
    }

    try {
        $probe = new \mindstellar\database\ConnectionManager(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
        $code  = $probe->getErrorConnectionLevel() ?: $probe->getErrorLevel();
        if ($code > 0) {
            return $code !== 1049;
        }
        $probe->getHandle()->query('SELECT 1 FROM `' . DB_TABLE_PREFIX . 't_preference` LIMIT 1');
    } catch (mysqli_sql_exception $e) {
        return (int) $e->getCode() !== 1146;
    } catch (\Throwable $e) {
        return true;
    }

    return false;
}

/**
 * Whether a usable database configuration exists and carries the installed sentinel.
 * Any configuration, connection or query failure counts as not installed.
 *
 * @return bool
 */
function is_osclass_installed()
{
    // Resolve configuration from config.php or the environment.
    require_once LIB_PATH . 'osclass/config-loader.php';

    // No database configured at all: not installed — let the installer run.
    if (!osc_is_configured()) {
        return false;
    }

    try {
        // Its own connection, never the shared one: a failed check must not leave a broken
        // connection behind for the install that may follow. The prefix is a config constant.
        $probe = new \mindstellar\database\ConnectionManager(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
        if ($probe->getErrorConnectionLevel() > 0 || $probe->getErrorLevel() > 0) {
            return false;
        }
        $count = $probe->getHandle()->query(
            'SELECT COUNT(*) FROM `' . DB_TABLE_PREFIX . "t_preference` WHERE s_name = 'osclass_installed'"
        )->fetch_row()[0];
    } catch (\Throwable $e) {
        return false;
    }

    return (int)$count === 1;
}

/**
 * Commit the install sentinel and return the credentials for the finish screen.
 *
 * @param string $password Plain-text admin password, echoed back for display
 *
 * @return array{s_email:string,admin_user:string,password:string}
 */
function finish_installation($password)
{
    require_once LIB_PATH . 'osclass/helpers/hPlugins.php';

    // The ping_search_engines preference still records the old opt-in cookie.
    $pingEngines = isset($_COOKIE['osclass_ping_engines']) && (int)$_COOKIE['osclass_ping_engines'] === 1;

    // Finalize in one transaction. The osclass_installed sentinel is written
    // LAST, so the row that is_osclass_installed() and upgrades key off can never
    // land beside a half-written finalize. REPLACE keeps a step-4 page refresh
    // from tripping a duplicate key; the row values are byte-identical to before.
    \mindstellar\database\Db::transaction(static function () use ($pingEngines) {
        $prefTable = DB_TABLE_PREFIX . 't_preference';
        $replace   = "REPLACE INTO $prefTable (s_name, s_value, s_section, e_type) VALUES (?, ?, ?, ?)";
        \mindstellar\database\Db::execute($replace, array('ping_search_engines', $pingEngines ? '1' : '0', 'osclass', 'BOOLEAN'));
        \mindstellar\database\Db::execute($replace, array('osclass_installed', '1', 'osclass', 'BOOLEAN'));
    });

    // Admin account for the credentials shown on the finish screen.
    $admin = \mindstellar\database\Db::table(DB_TABLE_PREFIX . 't_admin')->where('pk_i_id', 1)->first();

    return array(
        's_email'    => $admin['s_email'] ?? '',
        'admin_user' => $admin['s_username'] ?? '',
        'password'   => $password,
    );
}

/**
 * Menus
 *
 * @param array<string,mixed>|null $form_data
 * @param string|null              $error
 *
 * @return void
 */
function display_database_config($form_data = null, $error = null)
{
    include_once 'installer/gui/install-database.php';
}

/**
 * The notice shown when a step arrives without a valid installer session.
 *
 * @return void
 */
function install_session_expired_panel()
{
    ?>
    <div class="ins-stage">
        <div class="ins-stage-body">
            <h1 class="ins-headline"><?php _e('Your session ended'); ?></h1>
            <p class="ins-body"><?php _e('Your session expired before setup finished. Please restart the installer to complete it.'); ?></p>
        </div>
        <div class="ins-actions">
            <a class="ins-btn ins-btn-primary" href="install.php"><?php _e('Restart the installer'); ?></a>
        </div>
    </div>
    <?php
}

/**
 * Render the "What kind of site?" step.
 *
 * @param array{available:bool, reason:string, plugins:list<array<string,mixed>>} $offer  ShopSetup::offer()
 * @param array{type:string, sample:bool, plugins:list<string>|null}             $chosen install_site_choice()
 *
 * @return void
 */
function display_site_type(array $offer, array $chosen)
{
    include 'installer/gui/install-site-type.php';
}

/**
 * What the visitor picked on the site-type step, as kept in the session.
 *
 * @return array{type:string, sample:bool, plugins:list<string>|null} plugins is null before the step was sent
 */
function install_site_choice(): array
{
    $session = Session::getInstance();
    $plugins = $session->_get('install_shop_plugins');

    return array(
        'type'    => SiteMode::normalize((string) $session->_get('install_site_type')),
        'sample'  => (bool) $session->_get('install_sample_data'),
        'plugins' => is_array($plugins) ? array_values(array_map('strval', $plugins)) : null,
    );
}

/**
 * Keep the site-type step's answer in the session. Shop is kept only when it was offered, and only
 * offered plugins are kept, so later steps install nothing else.
 *
 * @param array{available:bool, plugins:list<array<string,mixed>>} $offer ShopSetup::offer()
 *
 * @return void
 */
function install_save_site_choice(array $offer): void
{
    $shop    = Params::getParamString('site_type') === SiteMode::SHOP && $offer['available'];
    $offered = array_column($offer['plugins'], 'slug');
    $posted  = Params::getParamArray('shop_plugins');
    $plugins = $shop ? array_values(array_intersect($offered, array_filter($posted, 'is_string'))) : array();

    $session = Session::getInstance();
    $session->_set('install_site_type', $shop ? SiteMode::SHOP : SiteMode::CLASSIFIEDS);
    $session->_set('install_sample_data', Params::getParamString('sample_data') === '1' ? 1 : 0);
    $session->_set('install_shop_plugins', $plugins);
}

/**
 * Load every helper a normal request has and the core services; plugin install code expects them.
 *
 * @return void
 */
function install_load_app_helpers(): void
{
    foreach (\mindstellar\boot\Boot::HELPERS as $helper) {
        require_once LIB_PATH . $helper;
    }
    \mindstellar\boot\Boot::services();
}

/**
 * Whether a state-changing installer request may run: it carries the session's nonce and the
 * database step is done.
 *
 * @return bool
 */
function install_ajax_allowed(): bool
{
    return install_nonce_check() && (bool) Session::getInstance()->_get('install_db_done');
}

/**
 * One step of a shop install, one package per request: install_package (type theme or plugin)
 * or activate_theme. Only the steps ShopSetup::steps() lists for the plugins ticked on the
 * site-type step are accepted.
 *
 * @param string                              $action install_package or activate_theme
 * @param string                              $type   theme or plugin
 * @param string                              $slug
 * @param \mindstellar\install\ShopSetup|null $setup  the cached catalogue when null
 *
 * @return array{ok:bool, message:string}
 */
function install_shop_step(string $action, string $type, string $slug, ?\mindstellar\install\ShopSetup $setup = null): array
{
    $choice  = install_site_choice();
    $refused = array('ok' => false, 'message' => __('This package was not chosen for this site.'));
    if ($choice['type'] !== SiteMode::SHOP) {
        return $refused;
    }

    $step = null;
    try {
        $setup ??= \mindstellar\install\ShopSetup::fromCache();
        foreach ($setup->steps((array) $choice['plugins']) as $candidate) {
            if ($candidate['action'] === $action
                && ($action === 'activate_theme' || ($candidate['type'] === $type && $candidate['slug'] === $slug))
            ) {
                $step = $candidate;
                break;
            }
        }
        if ($step === null) {
            return $refused;
        }
        install_allow_long_unit(true);
        $result = $setup->run($step);
    } catch (\Throwable $e) {
        error_log('Shopclass install: setting up ' . $slug . ' failed: ' . $e->getMessage());
        $result = array('ok' => false, 'message' => __('Something went wrong while setting this up.'));
    }
    if ($step === null) {
        return $result;
    }

    $session = Session::getInstance();
    if ($step['action'] === 'activate_theme') {
        $session->_set('install_shop_activate_error', $result['ok'] ? '' : $result['message']);

        return $result;
    }
    $failed = (array) ($session->_get('install_shop_failed') ?: array());
    unset($failed[$step['slug']]);
    if (!$result['ok']) {
        $failed[$step['slug']] = array('type' => $step['type'], 'message' => $result['message']);
    }
    $session->_set('install_shop_failed', $failed);

    return $result;
}

/**
 * Run one unit of the install the browser asked for and say how it went. Each unit is one request,
 * so no request runs into a shared host's time limit; the caller has checked the nonce already.
 *
 * @param string $action account (or ''), starter, locations, storefront, install_package,
 *                       activate_theme, sample_photos or sample_batch
 *
 * @return array<string, mixed> the JSON answer: status plus message, or the account fields
 */
function install_run_unit(string $action): array
{
    if ($action === '' || $action === 'account') {
        return install_account_unit();
    }
    if ($action === 'install_package' || $action === 'activate_theme') {
        install_load_app_helpers();
        $result = install_shop_step($action, Params::getParamString('type'), Params::getParamString('slug'));

        return array('status' => $result['ok'], 'message' => $result['message']);
    }
    if ($action === 'sample_photos' || $action === 'sample_batch') {
        install_allow_long_unit(false);
        install_load_seed_helpers();
        $ok = install_sample_step($action, Params::getParamInt('batch'))['ok'];

        return array('status' => $ok, 'message' => $ok ? '' : ($action === 'sample_photos'
            ? __("The example photos couldn't be downloaded.")
            : __("Some example listings couldn't be added.")));
    }
    if (!in_array($action, array('starter', 'locations', 'storefront'), true)) {
        return array('status' => false, 'message' => __('This step is not part of this install.'));
    }
    if (!install_admin_exists()) {
        return array('status' => false, 'message' => __('Create the admin account first.'));
    }
    if ($action === 'starter') {
        return install_starter_unit();
    }
    if ($action === 'locations') {
        $location = Params::getParamString('location-json');

        $location = Params::getParam('skip-location-input') === 'skip' ? 'skip' : $location;
        $batch    = max(0, Params::getParamInt('batch'));
        if ($batch === 0) {
            Preference::getInstance()->replace('timezone', \mindstellar\install\SiteDetails::timezoneForCountry($location));
        }

        return install_locations_unit($location, $batch);
    }

    $result = install_storefront_unit();
    install_sync_menu_places();

    return $result;
}

/**
 * Seconds a package or sample unit may run: a whole download, then unpacking it.
 *
 * @return int
 */
function install_unit_time_limit(): int
{
    return \mindstellar\utility\FileSystem::DOWNLOAD_TIMEOUT_SECONDS + 120;
}

/**
 * Raise the time limit for a unit and say how many seconds it may now run; the host's limit
 * when it does not allow raising it.
 *
 * @return int
 */
function install_raise_time_limit(): int
{
    $want = install_unit_time_limit();
    if (function_exists('set_time_limit') && @set_time_limit($want)) {
        return $want;
    }
    $limit = (int) ini_get('max_execution_time');

    return $limit > 0 ? min($limit, $want) : $want;
}

/**
 * Milliseconds the browser waits for one unit: a minute longer than this server lets it run.
 *
 * @return int
 */
function install_unit_browser_timeout(): int
{
    return (install_raise_time_limit() + 60) * 1000;
}

/**
 * Let a unit that downloads run past the host's default time limit. A package unit also
 * finishes when the browser goes away, so no half-installed package is left.
 *
 * @param bool $finishOnAbort
 *
 * @return void
 */
function install_allow_long_unit(bool $finishOnAbort): void
{
    install_raise_time_limit();
    if ($finishOnAbort && function_exists('ignore_user_abort')) {
        ignore_user_abort(true);
    }
}

/**
 * Store the theme's menu places, so the REST API has the theme's default menus on a fresh site.
 *
 * @return void
 */
function install_sync_menu_places(): void
{
    try {
        install_load_app_helpers();
        \mindstellar\menu\MenuService::syncForTheme(osc_theme());
    } catch (\Throwable $e) {
        error_log('Shopclass install: menu places not stored: ' . $e->getMessage());
    }
}

/**
 * Check the site details and create (or update) the admin account. Nothing else runs here.
 *
 * @return array<string, mixed> {status, email_status, password}, or {status:false, error, field}
 */
function install_account_unit(): array
{
    // Re-validate on the server. The browser validates too, but never trust it.
    $problem = \mindstellar\install\SiteDetails::problem(
        (string) Params::getParam('s_name'),
        (string) Params::getParam('email'),
        (string) Params::getParam('webtitle')
    );
    if ($problem !== null) {
        return array('status' => false) + $problem;
    }
    try {
        $result = basic_info();
    } catch (\Throwable $e) {
        error_log('Shopclass install: creating the admin account failed: ' . $e->getMessage());

        return array(
            'status' => false,
            'error'  => __('The admin account could not be created. Nothing was saved — please try again.'),
            'field'  => '',
        );
    }

    return array('status' => true, 'email_status' => $result['email_status'], 'password' => $result['s_password']);
}

/**
 * Whether the account unit has saved the admin row; the other content units wait for it.
 *
 * @return bool
 */
function install_admin_exists(): bool
{
    return \mindstellar\database\Db::table(DB_TABLE_PREFIX . 't_admin')->where('pk_i_id', 1)->first() !== null;
}

/**
 * Add the starter categories and the example page for the chosen site type.
 *
 * @param callable(string): bool|null $seed writes them; install_seed_starter() when null
 *
 * @return array{status:bool, message:string}
 */
function install_starter_unit(?callable $seed = null): array
{
    if ($seed === null) {
        install_load_seed_helpers();
        $seed = 'install_seed_starter';
    }
    $ok = (bool) $seed(install_site_choice()['type']);
    Session::getInstance()->_set('install_starter_failed', $ok ? 0 : 1);

    return array('status' => $ok, 'message' => $ok ? '' : __("The starter categories couldn't be added."));
}

/**
 * Import one batch of the places of the country picked on the form. Batch 0 downloads the
 * country; the browser asks for the next batch while the answer says more. 'skip' or '' imports nothing.
 * Until the last batch is done the country code stays in the session for the done step.
 *
 * @param string                                                        $location a country code or catalogue file name, or 'skip'
 * @param int                                                           $batch    0 to start, then 1, 2, ...
 * @param callable(string, int): array{ok:bool, done:bool, progress:float}|null $import install_location_batch() when null
 *
 * @return array{status:bool, message:string, more?:bool, progress?:float}
 */
function install_locations_unit(string $location, int $batch = 0, ?callable $import = null): array
{
    $session = Session::getInstance();
    if ($location === '' || $location === 'skip') {
        $session->_set('install_location_failed', '');

        return array('status' => true, 'message' => '');
    }
    // Only a code or a file name reaches the catalogue download, never a path.
    $result = array('ok' => false, 'done' => true, 'progress' => 0.0);
    if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $location) === 1) {
        try {
            $result = ($import ?? 'install_location_batch')($location, $batch);
        } catch (\Throwable $e) {
            error_log('Shopclass install: importing locations failed: ' . $e->getMessage());
        }
    } else {
        $location = 'lost';
    }
    $ok = (bool) $result['ok'];
    if ($ok && !$result['done']) {
        $session->_set('install_location_failed', $location);

        return array('status' => true, 'message' => '', 'more' => true, 'progress' => (float) $result['progress']);
    }
    $session->_set('install_location_failed', $ok ? '' : $location);
    $session->_set('install_country', $ok ? (\mindstellar\install\SiteDetails::countryCode($location) ?? '') : '');

    return array('status' => $ok, 'message' => $ok ? '' : __("We couldn't download the places for this country."));
}

/**
 * Import all the places of one country in one go and set its timezone, for an install with no browser.
 *
 * @param string        $country a two-letter country code
 * @param callable|null $import  see install_locations_unit()
 *
 * @return array{status:bool, message:string}
 */
function install_country(string $country, ?callable $import = null): array
{
    Preference::getInstance()->replace('timezone', \mindstellar\install\SiteDetails::timezoneForCountry($country));
    $batch = 0;
    $same  = 0;
    $last  = -1.0;
    do {
        $result = install_locations_unit($country, $batch++, $import);
        $same   = ($result['progress'] ?? 0.0) === $last ? $same + 1 : 0;
        $last   = $result['progress'] ?? 0.0;
        // A server that refuses the import's lock answers "more" forever.
    } while (!empty($result['more']) && $same < 200);

    return array('status' => $result['status'] && empty($result['more']), 'message' => $result['message']);
}

/**
 * Start or continue the import of one catalogue country, a batch per request.
 *
 * @param string $location a country code or catalogue file name
 * @param int    $batch    0 downloads the country, later batches import it
 *
 * @return array{ok:bool, done:bool, progress:float}
 */
function install_location_batch(string $location, int $batch): array
{
    install_raise_time_limit();
    $entry = (new \mindstellar\location\LocationCatalog())->entry($location);

    return $entry === null
        ? array('ok' => false, 'done' => true, 'progress' => 0.0)
        : (new \mindstellar\location\LocationImportJob())->run($entry, $batch);
}

/**
 * Download Storefront when it is not on disk, as on a git checkout. A release zip bundles it.
 *
 * @param callable(): bool|null $fetch install_fallback_theme() when null
 *
 * @return array{status:bool, message:string}
 */
function install_storefront_unit(?callable $fetch = null): array
{
    try {
        if ($fetch === null) {
            install_load_app_helpers();
            $fetch = static fn (): bool => install_fallback_theme();
        }
        $ok = (bool) $fetch();
    } catch (\Throwable $e) {
        error_log('Shopclass install: downloading Storefront failed: ' . $e->getMessage());
        $ok = false;
    }
    Session::getInstance()->_set('install_storefront_failed', $ok ? 0 : 1);

    return array('status' => $ok, 'message' => $ok ? '' : __("The Storefront theme couldn't be downloaded."));
}

/**
 * Record the steps whose request the browser got no answer to, so the finish page lists them.
 * Only steps this install chose are kept.
 *
 * @param array<int, mixed> $tokens starter, locations, storefront, sample_photos, sample_batch, activate,
 *                                  theme:aisle or plugin:<slug>
 *
 * @return void
 */
function install_record_lost_steps(array $tokens): void
{
    $choice  = install_site_choice();
    $session = Session::getInstance();
    $failed  = (array) ($session->_get('install_shop_failed') ?: array());
    $message = __('The server did not answer in time, or the connection dropped.');
    $chosen  = array_merge(array('theme:' . \mindstellar\install\ShopSetup::THEME), array_map(
        static fn (string $slug): string => 'plugin:' . $slug,
        (array) $choice['plugins']
    ));
    foreach (array_filter($tokens, 'is_string') as $token) {
        if ($token === 'starter') {
            $session->_set('install_starter_failed', 1);
        } elseif ($token === 'locations') {
            // The posted country is not trusted here, so the done step only knows places are missing.
            $session->_set('install_location_failed', 'lost');
        } elseif ($token === 'storefront' && !is_dir(CONTENT_PATH . 'themes/storefront')) {
            $session->_set('install_storefront_failed', 1);
        } elseif ($choice['sample'] && $token === 'sample_photos') {
            $session->_set('install_sample_photos_failed', 1);
        } elseif ($choice['sample'] && $token === 'sample_batch') {
            $session->_set('install_sample_warning', 1);
        } elseif ($choice['type'] !== SiteMode::SHOP) {
            continue;
        } elseif ($token === 'activate') {
            $session->_set('install_shop_activate_error', $message);
        } elseif (in_array($token, $chosen, true)) {
            [$type, $slug] = explode(':', $token, 2);
            $failed[$slug] = array('type' => $type, 'message' => $message);
        }
    }
    $session->_set('install_shop_failed', $failed);
}

/**
 * What the finish page says about a shop install, or null on a classifieds install.
 *
 * @param string $siteMode the site mode now
 *
 * @return array{ok:bool, text:string}|null
 */
function install_shop_notice(string $siteMode): ?array
{
    if (install_site_choice()['type'] !== SiteMode::SHOP) {
        return null;
    }
    if ($siteMode === SiteMode::SHOP) {
        return array('ok' => true, 'text' => __('Shop mode is on, with the Aisle theme.'));
    }
    $session = Session::getInstance();
    $failed  = (array) ($session->_get('install_shop_failed') ?: array());
    $later   = __('The site stays a classifieds site with the shop categories. Install Aisle under Appearance, then switch to shop mode in Settings, General.');
    if (isset($failed[\mindstellar\install\ShopSetup::THEME])) {
        return array('ok' => false, 'text' => sprintf(
            /* translators: 1: why the theme failed, 2: what happens next */
            __('The Aisle theme could not be installed: %1$s %2$s'),
            (string) $failed[\mindstellar\install\ShopSetup::THEME]['message'],
            $later
        ));
    }

    return array('ok' => false, 'text' => sprintf(
        /* translators: 1: why shop mode is off, 2: what happens next */
        __('The Aisle theme was installed, but shop mode could not be turned on: %1$s %2$s'),
        (string) ($session->_get('install_shop_activate_error') ?: __('the last step did not finish.')),
        __('The site stays a classifieds site with the shop categories. Switch to shop mode in Settings, General once the problem is fixed.')
    ));
}

/**
 * Render the installer's target-directory step.
 *
 * @return void
 */
function display_target()
{
    include_once 'installer/gui/install-target.php';
}

/**
 * Render the installer's finish step: lock the installer, then show the login and what to finish later.
 *
 * @param string $password Plain-text admin password shown on the screen
 *
 * @return void
 */
function display_finish($password)
{
    $data      = finish_installation($password);
    $ins_later = install_finish_later();
    include_once 'installer/gui/install-finish.php';
}

/**
 * What the owner still has to do by hand, from the failures this install kept in the session.
 *
 * @return list<array{what:string, how:string}>
 */
function install_finish_later(): array
{
    $session = Session::getInstance();
    $flags   = array();
    foreach (array(
        'install_location_failed', 'install_starter_failed', 'install_storefront_failed', 'install_sample_photos_failed',
        'install_sample_warning', 'install_shop_failed', 'install_shop_activate_error',
    ) as $flag) {
        $flags[$flag] = $session->_get($flag);
    }
    $names  = array();
    $choice = install_site_choice();
    if ($choice['type'] === SiteMode::SHOP && !empty($flags['install_shop_failed'])) {
        try {
            foreach (\mindstellar\install\ShopSetup::fromCache()->steps((array) $choice['plugins']) as $step) {
                $names[$step['slug']] = $step['name'];
            }
        } catch (\Throwable $e) {
            $names = array();
        }
    }

    return (new \mindstellar\install\FinishLater($flags, $names, install_shop_notice(osc_site_mode())))->items();
}

/**
 * Store a new site's title for its default language and as the single value every other
 * language falls back to. Used by the web and command-line installers.
 */
function install_site_title(string $title): void
{
    $prefs  = DB_TABLE_PREFIX . 't_preference';
    $row    = \mindstellar\database\Db::table($prefs)->where('s_section', 'osclass')->where('s_name', 'language')->first();
    $locale = (string) ($row['s_value'] ?? '') ?: osc_current_admin_locale();
    $sql    = "REPLACE INTO $prefs (s_name, s_value, s_section, e_type) VALUES (?, ?, ?, ?)";
    \mindstellar\database\Db::execute($sql, array('pageTitle', $title, 'osclass', 'STRING'));
    \mindstellar\database\Db::execute($sql, array('pageTitle' . $locale, $title, 'osclass', 'STRING'));
}

/**
 * Create the admin account and the site's identity preferences, then mail the
 * credentials to the address given on the form.
 *
 * @return array{email_status:string,s_password:string} email_status carries the mailer error, or '' on success
 */
function basic_info()
{
    $admin = Params::getParam('s_name');
    if (!$admin) {
        $admin = 'admin';
    }

    $password = Params::getParam('s_passwd', false, false);
    if (!$password) {
        $password = osc_genRandomPassword();
    }
    Params::setParam('password', $password);

    $adminUser  = $admin;
    $adminEmail = Params::getParam('email');
    $adminHash  = osc_hash_password($password);
    $webTitle   = Params::getParam('webtitle');

    // The admin account and the site's identity preferences are written together
    // in one transaction through the parameterized API: either the site has an
    // owner and a title, or nothing is saved. Success is the returned insert id,
    // never affected-rows (which don't propagate on the shared handle).
    // A retry after a failed finish finds the account this step already made; it is
    // updated, not inserted again, because the username and e-mail are unique.
    \mindstellar\database\Db::transaction(static function () use ($adminUser, $adminEmail, $adminHash, $webTitle) {
        $adminRow = array(
            's_name'     => 'Administrator',
            's_username' => $adminUser,
            's_password' => $adminHash,
            's_email'    => $adminEmail,
        );
        if (\mindstellar\database\Db::table(DB_TABLE_PREFIX . 't_admin')->where('pk_i_id', 1)->first() !== null) {
            \mindstellar\database\Db::table(DB_TABLE_PREFIX . 't_admin')->where('pk_i_id', 1)->update($adminRow);
        } else {
            \mindstellar\database\Db::table(DB_TABLE_PREFIX . 't_admin')->insert($adminRow);
        }

        install_site_title((string) $webTitle);
        \mindstellar\database\Db::execute(
            'REPLACE INTO ' . DB_TABLE_PREFIX . 't_preference (s_name, s_value, s_section, e_type) VALUES (?, ?, ?, ?)',
            array('contactEmail', $adminEmail, 'osclass', 'STRING')
        );
    });

    $body = sprintf(__('Hi %s,'), Params::getParam('webtitle')) . '<br/>';
    $body .= sprintf(__('Your ShopClass installation at %s is up and running.'
        . ' ' . 'You can access the administration panel with these details:'), WEB_PATH);
    $body .= '<br/>';
    $body .= '<ul>';
    // The password is raw input and the username may carry "&" or "<"; escaped, both
    // read exactly as typed in the HTML and in the plain copy made from it.
    $body .= '<li>' . sprintf(__('username: %s'), \mindstellar\utility\Escape::text($admin, ENT_QUOTES, 'UTF-8', false)) . '</li>';
    $body .= '<li>' . sprintf(__('password: %s'), \mindstellar\utility\Escape::text($password, ENT_QUOTES, 'UTF-8')) . '</li>';
    $body .= '</ul>';
    $body .= sprintf(
        __('Remember that for any doubts you might have you can consult our <a href="%1$s">documentation</a>'),
        \mindstellar\utility\ProjectLinks::DOCS
    );
    $body .= __('Cheers,') . '<br/>';
    $body .= sprintf(__('The <a href="%s">ShopClass</a> team'), \mindstellar\utility\ProjectLinks::REPOSITORY);

    $mail           = new PHPMailer(true);
    $mail->CharSet  = 'utf-8';
    $mail->Host     = 'localhost';
    $mail->From     = \mindstellar\install\SiteDetails::mailFrom(Params::getParam('email'), Params::getServerParam('SERVER_NAME'), (string) WEB_PATH);
    $mail->FromName = 'ShopClass';
    $mail->Subject  = 'ShopClass successfully installed!';
    $mail->addAddress(Params::getParam('email'), 'ShopClass administrator');
    $mail->Body    = $body;
    $mail->AltBody = _osc_mail_text($body);

    try {
        $mail->send();

        return array('email_status' => '', 's_password' => $password);
    } catch (\PHPMailer\PHPMailer\Exception $exception) {
        return array(
            'email_status' => Params::getParam('email') . ': ' . $exception->getMessage(),
            's_password'   => $password
        );
    }
}
