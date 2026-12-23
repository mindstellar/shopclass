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
 * Scratch-database lifecycle and raw fixture seeding for the model tests.
 *
 * Two modes:
 *  - standalone: `php tests/models/<folder>/<model>.php` creates its own database,
 *    imports struct.sql, and drops the database on exit.
 *  - runner: tests/run-models.php defines MODELS_RUNNER, imports struct.sql
 *    ONCE into a shared database, and truncates between files. The import is
 *    the expensive step, so doing it once keeps a full run in the tens of
 *    seconds rather than repeating it per model.
 *
 * Every seed helper writes with RAW mysqli on the admin connection — never
 * through the code under test, which is the whole point of a characterization
 * fixture. Foreign-key checks are off on the ADMIN session only, so seeds need
 * no particular ordering; the singleton connection the models use keeps FK
 * enforcement intact.
 *
 * Env: DRIFT_DB_HOST / DRIFT_DB_PORT / DRIFT_DB_USER / DRIFT_DB_PASS
 * Defaults target the throwaway container on 127.0.0.1:33061 (root/root), NOT
 * the seeded dev harness on 3307.
 */

// Password hashes at the live cost take about 0.2 s each; tests only need them valid.
if (!defined('BCRYPT_COST')) {
    define('BCRYPT_COST', 4);
}

if (!function_exists('scratchdb_tag')) {
    /**
     * This checkout's database-name tag: OSC_TEST_DB_TAG when set (empty means none),
     * else the first six hex chars of sha1(repo root).
     */
    function scratchdb_tag(): string
    {
        $env = getenv('OSC_TEST_DB_TAG');
        if ($env !== false) {
            return (string)preg_replace('/[^A-Za-z0-9]/', '', $env);
        }
        $root = dirname(__DIR__, 2);

        return substr(sha1((string)(realpath($root) ?: $root)), 0, 6);
    }
}

if (!function_exists('scratchdb_name')) {
    /**
     * Tag a scratch database name with this checkout, so suites running from
     * two checkouts at once never share a database.
     *
     * The tag is the first six hex chars of sha1(repo root) and can be set with
     * OSC_TEST_DB_TAG (empty means no tag). A name that already carries the tag
     * comes back unchanged, so a name handed to a child process stays exact.
     *
     * @param string $base Test's base database name
     *
     * @return string Tagged name, at most 64 characters
     */
    function scratchdb_name(string $base): string
    {
        $tag = scratchdb_tag();
        if ($tag === '' || str_ends_with($base, '_' . $tag)) {
            return $base;
        }

        return substr($base, 0, 63 - strlen($tag)) . '_' . $tag;
    }
}

if (!function_exists('scratchdb_bootstrap')) {
    /**
     * Define the constants the DB classes need, load the autoloader and the
     * database helpers, and open the raw admin connection. Idempotent.
     *
     * @param string $scratch Database name to target
     *
     * @return mysqli Admin connection (no database selected yet)
     */
    function scratchdb_bootstrap(string $scratch): mysqli
    {
        static $admin = null;
        if ($admin instanceof mysqli) {
            return $admin;
        }

        error_reporting(E_ALL & ~E_DEPRECATED);
        ini_set('error_log', tempnam(sys_get_temp_dir(), 'models_')); // swallow error_log noise

        if (!defined('ABS_PATH')) {
            define('ABS_PATH', dirname(__DIR__, 2) . '/');
        }
        if (!defined('LIB_PATH')) {
            define('LIB_PATH', ABS_PATH . 'oc-includes/');
        }
        if (!defined('OSCLASS_VERSION')) {
            define('OSCLASS_VERSION', '5.3.0.dev');
        }
        if (!defined('OSC_DEBUG_DB')) {
            define('OSC_DEBUG_DB', false);
        }
        if (!defined('OSC_DEBUG_DB_EXPLAIN')) {
            define('OSC_DEBUG_DB_EXPLAIN', false);
        }
        if (!defined('OSC_DEBUG_DB_LOG')) {
            define('OSC_DEBUG_DB_LOG', false);
        }
        if (!defined('DB_TABLE_PREFIX')) {
            define('DB_TABLE_PREFIX', 'oc_');
        }

        $host = getenv('DRIFT_DB_HOST') ?: '127.0.0.1';
        $port = (int)(getenv('DRIFT_DB_PORT') ?: 33061);
        $user = getenv('DRIFT_DB_USER') ?: 'root';
        $pass = getenv('DRIFT_DB_PASS');
        if ($pass === false) {
            $pass = 'root'; // container default; DRIFT_DB_PASS='' still means empty
        }

        // DBConnectionClass builds its mysqli() without a port argument, so the
        // default TCP port has to point at the container.
        ini_set('mysqli.default_port', (string)$port);

        if (!defined('DB_HOST')) {
            define('DB_HOST', $host);
        }
        if (!defined('DB_USER')) {
            define('DB_USER', $user);
        }
        if (!defined('DB_PASSWORD')) {
            define('DB_PASSWORD', $pass);
        }
        if (!defined('DB_NAME')) {
            define('DB_NAME', $scratch);
        }

        require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
        // Helpers are loaded by oc-load.php at runtime, not by composer, so a
        // standalone script has to require them explicitly.
        require_once ABS_PATH . 'oc-includes/osclass/helpers/hDatabase.php';
        // Models consult preferences (ItemStats checks whether view counting is
        // on before it writes), and getPreference() reads t_preference through
        // the Preference model, so this works against the scratch schema —
        // an unset preference reads as '' and each helper falls back to its
        // documented default.
        require_once ABS_PATH . 'oc-includes/osclass/helpers/hPreference.php';
        // Search::getPremiums() asks osc_request_counts_as_view() (hUtils) whether
        // the caller is a reader before it counts anything, and that helper runs
        // its crawler list through osc_apply_filter() (hPlugins).
        require_once ABS_PATH . 'oc-includes/osclass/helpers/hPlugins.php';
        require_once ABS_PATH . 'oc-includes/osclass/helpers/hUtils.php';

        // Anything reaching Params::getServerParam()/getParam() lands in purify(),
        // which builds an HTMLPurifier whose constructor wants a cache directory
        // from osc_uploads_path(). hDefines.php declares that helper WITHOUT a
        // function_exists guard, so this stand-in belongs here and nowhere else:
        // a second definition in a test file would fatal the moment any test
        // loads the real helper file. A test that needs genuine hDefines.php
        // behaviour must require it instead of relying on this.
        if (!defined('UPLOADS_PATH')) {
            define('UPLOADS_PATH', sys_get_temp_dir() . '/');
        }
        if (!function_exists('osc_uploads_path')) {
            function osc_uploads_path()
            {
                return UPLOADS_PATH;
            }
        }

        mysqli_report(MYSQLI_REPORT_OFF); // admin errors are handled by hand
        $admin = new mysqli($host, $user, $pass, '', $port);
        if ($admin->connect_errno) {
            fwrite(STDERR, 'admin connect failed: ' . $admin->connect_error . "\n");
            fwrite(STDERR, "Is the test database up? Start it with: npm run test:db (see tests/README.md)\n");
            exit(2);
        }
        // boot.php ran first: from here the settings, languages and admins come from the tables.
        if (function_exists('test_use_database')) {
            test_use_database();
        }

        return $admin;
    }
}

if (!function_exists('scratchdb_create')) {
    /**
     * Drop and recreate $scratch, then import struct.sql into it.
     *
     * @param mysqli $admin
     * @param string $scratch
     */
    function scratchdb_create(mysqli $admin, string $scratch): void
    {
        $admin->query("DROP DATABASE IF EXISTS `$scratch`");
        if (!$admin->query("CREATE DATABASE `$scratch` DEFAULT CHARACTER SET utf8mb4")) {
            fwrite(STDERR, 'cannot create scratch db: ' . $admin->error . "\n");
            exit(2);
        }
        $admin->select_db($scratch);

        $struct = file_get_contents(ABS_PATH . 'oc-includes/osclass/installer/struct.sql');
        $struct = str_replace(
            array('/*TABLE_PREFIX*/', '/*OSCLASS_VERSION*/'),
            array(DB_TABLE_PREFIX, OSCLASS_VERSION),
            $struct
        );
        $struct = preg_replace('#/\*(?:[^*]*(?:\*(?!/))*)*\*/#', '', $struct); // strip block comments

        foreach (explode(';', $struct) as $q) {
            $q = trim($q);
            if ($q !== '' && !$admin->query($q)) {
                fwrite(STDERR, "schema import failed: {$admin->error}\n  on: " . substr($q, 0, 120) . "\n");
                exit(2);
            }
        }

        $admin->query('SET FOREIGN_KEY_CHECKS = 0');
        scratchdb_site_mode($admin);
    }
}

if (!function_exists('scratchdb_site_mode')) {
    /**
     * Put the site in the mode OSC_TEST_SITE_MODE names (classifieds or shop), so CI can run
     * every test in both. Unset leaves the preference out, which reads as classifieds.
     *
     * @param mysqli $admin
     * @param bool   $memory Also set preferences already loaded, which are read from memory
     */
    function scratchdb_site_mode(mysqli $admin, bool $memory = true): void
    {
        $mode = (string) ($GLOBALS['scratchdbSiteMode'] ?? getenv('OSC_TEST_SITE_MODE'));
        if ($mode === '') {
            return;
        }
        if (!in_array($mode, array('classifieds', 'shop'), true)) {
            fwrite(STDERR, "OSC_TEST_SITE_MODE must be classifieds or shop, not '$mode'\n");
            exit(2);
        }
        $admin->query(
            'REPLACE INTO ' . DB_TABLE_PREFIX . "t_preference (s_section, s_name, s_value, e_type) VALUES ('osclass', 'site_mode', '$mode', 'STRING')"
        );
        $loaded = $memory && class_exists('Preference', false) ? (new ReflectionProperty('Preference', 'instance'))->getValue() : null;
        if ($loaded !== null && (!$loaded instanceof NotedPreference || $loaded->isLoaded())) {
            Preference::getInstance()->set('site_mode', $mode);
        }
    }
}

if (!function_exists('scratchdb_pin_site_mode')) {
    /**
     * Run the rest of this test file in $mode, whatever OSC_TEST_SITE_MODE says. For a test
     * whose checks only hold in one mode.
     *
     * @param mysqli $admin
     * @param string $mode  classifieds or shop
     */
    function scratchdb_pin_site_mode(mysqli $admin, string $mode): void
    {
        $GLOBALS['scratchdbSiteMode'] = $mode;
        scratchdb_site_mode($admin);
    }
}

if (!function_exists('scratchdb_install_sql')) {
    /**
     * basic_data.sql and pages.sql as a fresh install runs them, keeping the site mode the
     * harness set: its row is already in t_preference, so the installer's one is left out.
     */
    function scratchdb_install_sql(): string
    {
        $dir = ABS_PATH . 'oc-includes/osclass/installer/';
        $sql = str_replace(
            array('/*TABLE_PREFIX*/', '/*OSCLASS_VERSION*/'),
            array(DB_TABLE_PREFIX, OSCLASS_VERSION),
            file_get_contents($dir . 'basic_data.sql') . file_get_contents($dir . 'pages.sql')
        );
        if ((string) ($GLOBALS['scratchdbSiteMode'] ?? getenv('OSC_TEST_SITE_MODE')) !== '') {
            $sql = str_replace(",('osclass', 'site_mode', 'classifieds', 'STRING')", '', $sql);
        }

        return $sql;
    }
}

if (!function_exists('scratchdb_truncate_all')) {
    /**
     * Empty every table, restoring AUTO_INCREMENT counters, so the next test
     * file starts from the same state a fresh import would give it.
     *
     * @param mysqli $admin
     */
    function scratchdb_truncate_all(mysqli $admin): void
    {
        scratchdb_empty_tables($admin);
        // A test may have switched the mode in memory on purpose; the table is what it reset.
        scratchdb_site_mode($admin, false);
    }
}

if (!function_exists('scratchdb_empty_tables')) {
    /**
     * @param mysqli $admin
     */
    function scratchdb_empty_tables(mysqli $admin): void
    {
        scratchdb_forget_cache();
        $admin->query('SET FOREIGN_KEY_CHECKS = 0');
        $res = $admin->query('SHOW TABLES');
        if (!$res) {
            return;
        }
        $tables = array();
        while ($row = $res->fetch_array(MYSQLI_NUM)) {
            $tables[] = (string) $row[0];
        }
        $res->free();
        if ($tables === array()) {
            return;
        }

        // Truncating every table is the slow part of this suite: a file calls this between
        // sections, and on InnoDB each TRUNCATE rebuilds a tablespace whether or not the
        // table held anything. A table is skipped only when it is both empty and still on
        // its first id, which is exactly the state a truncate would leave it in.
        $auto = array();
        $stat = $admin->query(
            'SELECT TABLE_NAME, AUTO_INCREMENT FROM information_schema.TABLES'
            . ' WHERE TABLE_SCHEMA = DATABASE()'
        );
        if ($stat) {
            while ($row = $stat->fetch_assoc()) {
                $auto[(string) $row['TABLE_NAME']] = $row['AUTO_INCREMENT'];
            }
            $stat->free();
        }

        // One round trip for all of them: an emptiness probe per table costs nothing on an
        // empty InnoDB table, and asking 59 times separately would undo the saving.
        $parts = array();
        foreach ($tables as $table) {
            $parts[] = 'SELECT ' . ($admin->real_escape_string($table) !== $table ? "''" : "'" . $table . "'")
                       . ' AS t, EXISTS(SELECT 1 FROM `' . $table . '` LIMIT 1) AS filled';
        }
        $probe = $admin->query(implode(' UNION ALL ', $parts));
        if (!$probe) {
            // The probe is an optimisation, never the contract. Fall back to emptying all.
            foreach ($tables as $table) {
                $admin->query('TRUNCATE TABLE `' . $table . '`');
            }

            return;
        }

        $filled = array();
        while ($row = $probe->fetch_assoc()) {
            if ((int) $row['filled'] === 1) {
                $filled[(string) $row['t']] = true;
            }
        }
        $probe->free();

        foreach ($tables as $table) {
            $reset = !array_key_exists($table, $auto)
                     || $auto[$table] === null
                     || (int) $auto[$table] <= 1;
            if (!isset($filled[$table]) && $reset) {
                continue;
            }
            $admin->query('TRUNCATE TABLE `' . $table . '`');
        }
    }
}

if (!function_exists('scratchdb_drop')) {
    /**
     * Drop the scratch database and close the admin connection.
     *
     * @param mysqli $admin
     * @param string $scratch
     */
    function scratchdb_drop(mysqli $admin, string $scratch): void
    {
        $admin->query("DROP DATABASE IF EXISTS `$scratch`");
        $admin->close();
    }
}

if (!function_exists('scratchdb_drop_on_exit')) {
    /**
     * Drop a database this process created when the process ends, also after a failure or exit().
     * Set OSC_TEST_KEEP_DB=1 to keep it for debugging. Child processes never call this.
     *
     * @param mysqli $admin
     * @param string $scratch
     */
    function scratchdb_drop_on_exit(mysqli $admin, string $scratch): void
    {
        if (getenv('OSC_TEST_KEEP_DB') !== false && getenv('OSC_TEST_KEEP_DB') !== '' && getenv('OSC_TEST_KEEP_DB') !== '0') {
            return;
        }
        register_shutdown_function(static function () use ($admin, $scratch) {
            @$admin->query("DROP DATABASE IF EXISTS `$scratch`");
        });
    }
}

if (!function_exists('scratchdb_register_services')) {
    /**
     * Listing code reads the place-name resolver from the site container, as the booted site has it.
     */
    function scratchdb_register_services(): void
    {
        $root = \mindstellar\container\Container::root();
        if (!$root->has(\mindstellar\location\LocationNames::class)) {
            $root->set(\mindstellar\location\LocationNames::class, static fn () => new \mindstellar\location\LocationNames(new \mindstellar\location\LocationNameStore()));
        }
    }
}

if (!function_exists('scratchdb_session')) {
    /**
     * Entry point for a model test file.
     *
     * Under the runner the shared database is already imported, so this only
     * clears it. Standalone it creates and imports $scratch, and registers a
     * shutdown hook to drop it.
     *
     * @param string $scratch Database name to use when running standalone
     *
     * @return mysqli Admin connection with the database selected
     */
    function scratchdb_session(string $scratch): mysqli
    {
        if (defined('MODELS_RUNNER')) {
            $admin = scratchdb_bootstrap(MODELS_RUNNER_DB);
            scratchdb_register_services();
            $admin->select_db(MODELS_RUNNER_DB);
            unset($GLOBALS['scratchdbSiteMode']);
            scratchdb_truncate_all($admin);
            scratchdb_site_mode($admin);

            return $admin;
        }

        $scratch = scratchdb_name($scratch);
        $admin   = scratchdb_bootstrap($scratch);
        scratchdb_register_services();
        scratchdb_create($admin, $scratch);
        scratchdb_drop_on_exit($admin, $scratch);

        return $admin;
    }
}

/* ----------------------------------------------------------------------------
 * Raw fixture seeding. Each helper returns the id (or code) it inserted so a
 * test can build a graph without re-querying.
 * ------------------------------------------------------------------------- */

if (!function_exists('seed_exec')) {
    /**
     * Run a prepared write on the admin connection and return the insert id.
     *
     * @param mysqli $admin
     * @param string $sql
     * @param string $types mysqli bind_param type string
     * @param array  $vals
     *
     * @return int
     */
    /**
     * Forget cached model reads after a raw write the models did not see: emptied tables
     * reuse ids, and a seeded row would otherwise hide behind a cached list.
     */
    function scratchdb_forget_cache(): void
    {
        if (class_exists('mindstellar\\cache\\CacheManager')) {
            \mindstellar\cache\CacheManager::getInstance()->flush();
            \mindstellar\cache\CacheGroup::forgetGenerations();
        }
    }

    function seed_exec(mysqli $admin, string $sql, string $types, array $vals): int
    {
        $stmt = $admin->prepare($sql);
        if (!$stmt) {
            fwrite(STDERR, "seed prepare failed: {$admin->error}\n  on: $sql\n");
            exit(2);
        }
        if ($types !== '') {
            $stmt->bind_param($types, ...$vals);
        }
        if (!$stmt->execute()) {
            fwrite(STDERR, "seed execute failed: {$stmt->error}\n  on: $sql\n");
            exit(2);
        }
        $id = $admin->insert_id;
        $stmt->close();
        scratchdb_forget_cache();

        return $id;
    }
}

if (!function_exists('seed_locale')) {
    /**
     * @return string The locale code
     */
    function seed_locale(mysqli $admin, string $code = 'en_US', string $name = 'English'): string
    {
        seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_locale
             (pk_c_code, s_name, s_short_name, s_description, s_version, s_author_name,
              s_author_url, s_currency_format, s_date_format, b_enabled, b_enabled_bo)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, 1)',
            'sssssssss',
            array($code, $name, $name, $name, '1.0', 'Mindstellar', 'https://example.test', '{NUMBER} {CURRENCY}', 'd/m/Y')
        );

        return $code;
    }
}

if (!function_exists('seed_country')) {
    /**
     * @return string The country code
     */
    function seed_country(mysqli $admin, string $code = 'US', string $name = 'United States'): string
    {
        seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_country (pk_c_code, s_name, s_slug) VALUES (?, ?, ?)',
            'sss',
            array($code, $name, strtolower($code))
        );

        return $code;
    }
}

if (!function_exists('seed_currency')) {
    /**
     * @return string The currency code
     */
    function seed_currency(mysqli $admin, string $code = 'USD', string $name = 'US Dollar'): string
    {
        seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_currency
             (pk_c_code, s_name, s_description, b_enabled) VALUES (?, ?, ?, 1)',
            'sss',
            array($code, $name, $name)
        );

        return $code;
    }
}

if (!function_exists('seed_region')) {
    function seed_region(
        mysqli $admin,
        string $country = 'US',
        string $name = 'Alpha',
        int $active = 1
    ): int {
        return seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_region
             (fk_c_country_code, s_name, s_slug, b_active) VALUES (?, ?, ?, ?)',
            'sssi',
            array($country, $name, strtolower($name), $active)
        );
    }
}

if (!function_exists('seed_city')) {
    function seed_city(
        mysqli $admin,
        int $regionId,
        string $name = 'Springfield',
        string $country = 'US',
        int $active = 1
    ): int {
        return seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_city
             (fk_i_region_id, s_name, s_slug, fk_c_country_code, b_active) VALUES (?, ?, ?, ?, ?)',
            'isssi',
            array($regionId, $name, strtolower($name), $country, $active)
        );
    }
}

if (!function_exists('seed_category')) {
    /**
     * Insert a category and its description row.
     *
     * @return int The category id
     */
    function seed_category(
        mysqli $admin,
        string $name = 'Motors',
        ?int $parentId = null,
        string $locale = 'en_US',
        int $enabled = 1,
        int $expirationDays = 0
    ): int {
        $id = seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_category
             (fk_i_parent_id, i_expiration_days, i_position, b_enabled, b_price_enabled)
             VALUES (?, ?, 0, ?, 1)',
            'iii',
            array($parentId, $expirationDays, $enabled)
        );

        seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_category_description
             (fk_i_category_id, fk_c_locale_code, s_name, s_description, s_slug)
             VALUES (?, ?, ?, ?, ?)',
            'issss',
            array($id, $locale, $name, $name . ' description', strtolower($name))
        );

        return $id;
    }
}

if (!function_exists('seed_user')) {
    function seed_user(
        mysqli $admin,
        string $username = 'tester',
        string $email = 'tester@example.test',
        int $active = 1,
        int $enabled = 1
    ): int {
        return seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_user
             (dt_reg_date, s_name, s_username, s_password, s_email, b_enabled, b_active,
              d_coord_lat, d_coord_long)
             VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?, ?)',
            'ssssiidd',
            array($username, $username, str_repeat('x', 60), $email, $enabled, $active, 40.712800, -74.006000)
        );
    }
}

if (!function_exists('seed_item')) {
    /**
     * Insert an item with its description, location and stats rows.
     *
     * f_price is a FLOAT and i_price a BIGINT, which is what makes this fixture
     * useful for the typed-row parity pins.
     *
     * @return int The item id
     */
    function seed_item(
        mysqli $admin,
        int $categoryId,
        ?int $userId = null,
        string $title = 'A listing',
        float $price = 19.50,
        int $active = 1,
        int $enabled = 1,
        string $locale = 'en_US',
        string $country = 'US'
    ): int {
        // dt_first_pub_date mirrors dt_pub_date, the same as a real ItemActions::add()
        // insert (and the migration's backfill for a row that predates the column) --
        // a fixture that left it NULL would make dt_first_pub_date's whole point
        // (surviving a bump that moves dt_pub_date) untestable.
        $id = seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_item
             (fk_i_user_id, fk_i_category_id, dt_pub_date, dt_first_pub_date, dt_mod_date, f_price, i_price,
              fk_c_currency_code, s_contact_name, s_contact_email, s_ip, b_premium,
              b_enabled, b_active, b_spam, s_secret, dt_expiration)
             VALUES (?, ?, NOW(), NOW(), NOW(), ?, ?, ?, ?, ?, ?, 0, ?, ?, 0, ?,
                     DATE_ADD(NOW(), INTERVAL 30 DAY))',
            'iidissssiis',
            array(
                $userId,
                $categoryId,
                $price,
                (int)round($price * 1000000),
                'USD',
                'Contact',
                'contact@example.test',
                '127.0.0.1',
                $enabled,
                $active,
                'secret' . $categoryId,
            )
        );

        seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_item_description
             (fk_i_item_id, fk_c_locale_code, s_title, s_description) VALUES (?, ?, ?, ?)',
            'isss',
            array($id, $locale, $title, $title . ' body text')
        );

        seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_item_location
             (fk_i_item_id, fk_c_country_code, s_country) VALUES (?, ?, ?)',
            'iss',
            array($id, $country, 'United States')
        );

        seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_item_stats (fk_i_item_id, dt_date) VALUES (?, CURDATE())',
            'i',
            array($id)
        );

        return $id;
    }
}

if (!function_exists('seed_photo')) {
    /**
     * Insert a listing photo: an `item` row of t_resource.
     *
     * @param array<string,string> $overrides s_name, s_extension, s_content_type, s_path, s_storage
     *
     * @return int The photo id
     */
    function seed_photo(mysqli $admin, int $itemId, array $overrides = []): int
    {
        $row = array_merge(
            array(
                's_name'         => 'photo',
                's_extension'    => 'jpg',
                's_content_type' => 'image/jpeg',
                's_path'         => 'oc-content/uploads/0/',
                's_storage'      => 'local',
            ),
            $overrides
        );

        return seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . "t_resource
             (s_owner_type, i_owner_id, s_name, s_extension, s_content_type, s_path, s_storage, dt_created)
             VALUES ('item', ?, ?, ?, ?, ?, ?, NOW())",
            'isssss',
            array($itemId, $row['s_name'], $row['s_extension'], $row['s_content_type'], $row['s_path'], $row['s_storage'])
        );
    }
}

if (!function_exists('seed_page')) {
    /**
     * Insert a static page and its description row.
     *
     * @return int The page id
     */
    function seed_page(
        mysqli $admin,
        string $internalName = 'about',
        string $title = 'About us',
        int $link = 1,
        int $indelible = 0,
        string $locale = 'en_US'
    ): int {
        $id = seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_pages
             (s_internal_name, b_indelible, b_link, dt_pub_date, dt_mod_date, i_order)
             VALUES (?, ?, ?, NOW(), NOW(), 0)',
            'sii',
            array($internalName, $indelible, $link)
        );

        seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_pages_description
             (fk_i_pages_id, fk_c_locale_code, s_title, s_text) VALUES (?, ?, ?, ?)',
            'isss',
            array($id, $locale, $title, '<p>' . $title . '</p>')
        );

        return $id;
    }
}

if (!function_exists('seed_widget')) {
    function seed_widget(
        mysqli $admin,
        string $location = 'header',
        string $description = 'A widget',
        string $content = '<p>hi</p>',
        int $order = 0
    ): int {
        return seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_widget
             (s_description, s_location, e_kind, s_content, i_order) VALUES (?, ?, ?, ?, ?)',
            'ssssi',
            array($description, $location, 'HTML', $content, $order)
        );
    }
}

if (!function_exists('seed_cron')) {
    /**
     * One schedule's times in the `cron` group of t_key_value, replacing any there.
     *
     * @return int Always 0 — the table has no AUTO_INCREMENT column
     */
    function seed_cron(
        mysqli $admin,
        string $type = 'HOURLY',
        string $lastExec = '2026-01-01 00:00:00',
        string $nextExec = '2026-01-01 01:00:00'
    ): int {
        return seed_exec(
            $admin,
            'REPLACE INTO ' . DB_TABLE_PREFIX . "t_key_value (s_group, s_key, s_value, dt_created) VALUES ('cron', ?, ?, NOW())",
            'ss',
            array($type, (string) json_encode(array('last' => $lastExec, 'next' => $nextExec)))
        );
    }
}

if (!function_exists('seed_meta_field')) {
    /**
     * A searchable custom field, linked to $category when given.
     *
     * @return int The field id
     */
    function seed_meta_field(mysqli $admin, string $name, string $type, ?int $category = null, ?string $slug = null): int
    {
        $id = seed_exec(
            $admin,
            'INSERT INTO ' . DB_TABLE_PREFIX . 't_meta_fields (s_name, s_slug, e_type, b_required, b_searchable, i_position) VALUES (?, ?, ?, 0, 1, 0)',
            'sss',
            array($name, $slug ?? strtolower($name), $type)
        );
        if ($category !== null) {
            seed_exec($admin, 'INSERT INTO ' . DB_TABLE_PREFIX . 't_meta_categories (fk_i_category_id, fk_i_field_id) VALUES (?, ?)', 'ii', array($category, $id));
        }

        return $id;
    }
}

/* file end: ./tests/lib/scratchdb.php */
