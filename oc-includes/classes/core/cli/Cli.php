<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later.
 * See LICENSE (GPL-3.0).
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace mindstellar\cli;

use Admin;
use mindstellar\admin\DatabaseTools;
use mindstellar\admin\SystemChecks;
use mindstellar\database\Connection;
use mindstellar\database\Db;
use mindstellar\install\SamplePhotos;
use mindstellar\install\ShopSetup;
use mindstellar\language\LanguageService;
use mindstellar\market\Catalog;
use mindstellar\market\Compatibility;
use mindstellar\market\Installer;
use mindstellar\market\PackageIndex;
use mindstellar\market\PackageReconciler;
use mindstellar\market\PluginDependencies;
use mindstellar\security\Demo;
use mindstellar\site\SiteMode;
use mindstellar\upgrade\BuildInfo;
use mindstellar\upgrade\Osclass;
use mindstellar\upgrade\ReleaseChannel;
use mindstellar\upgrade\Upgrade;
use mindstellar\utility\Formatting;
use Params;
use Plugins;
use Sitemap;
use WebThemes;

/**
 * Command-line router for maintenance tasks (cron, DB upgrade, cache, sitemap).
 *
 * Reached only through oc-cli.php, which refuses any non-CLI SAPI, so these
 * verbs are never HTTP-addressable — unlike index.php's `page` switch, they do
 * not share the web request dispatcher.
 */
class Cli
{
    /**
     * command name => [handler method, one-line summary]
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private array $commands = [
        'install'             => ['cmdInstall', 'Headless install from env/flags (--unattended)'],
        'cron'                => ['cmdCron', 'Run the scheduled tasks that are due (--type=hourly|daily|weekly|all forces them)'],
        'db:upgrade'          => ['cmdDbUpgrade', 'Run pending migrations'],
        'core:update'         => ['cmdCoreUpdate', 'Update Shopclass to the newest release of its own X.Y line, then migrate the database (--minor, --major, --reinstall)'],
        'db:doctor'           => ['cmdDbDoctor', 'Report schema differences and strict SQL mode readiness (--strict: readiness only); changes nothing'],
        'db:repair'           => ['cmdDbRepair', 'Bring the schema back in line with struct.sql; never drops anything (--dry-run)'],
        'search:reindex'      => ['cmdSearchReindex', 'Rebuild the listing filter index in the foreground ([--from=<id>])'],
        'package:reconcile'   => ['cmdPackageReconcile', 'Install/refresh bundled plugins & themes onto a persistent oc-content (no-op outside a container image)'],
        'cache:flush'         => ['cmdCacheFlush', 'Flush the object cache'],
        'jobs:work'           => ['cmdJobsWork', 'Drain the job queue and nothing else (--max-seconds=, --listen)'],
        'jobs:status'         => ['cmdJobsStatus', 'Show what is on the job queue per type, and what stopped retrying (--type=)'],
        'storage:work'        => ['cmdJobsWork', 'Deprecated alias for jobs:work'],
        'sitemap:warm'        => ['cmdSitemapWarm', 'Pre-generate the XML sitemap into the cache'],
        'backup:create'       => ['cmdBackupCreate', 'Make a backup ([--what=database|files|everything] [--to=server|s3|<folder>])'],
        'backup:list'         => ['cmdBackupList', 'List backups ([--to=server|s3|<folder>])'],
        'backup:restore'      => ['cmdBackupRestore', 'Restore a backup (<name|file.zip|file.sql> [--from=server|s3] [--only=database|files] [--yes])'],
        'backup:delete'       => ['cmdBackupDelete', 'Delete a backup (<name> [--from=server|s3] [--yes])'],
        'user:create-admin'   => ['cmdUserCreateAdmin', 'Create an admin (--user= --email= [--password=] [--name=])'],
        'user:reset-password' => ['cmdUserResetPassword', 'Reset an admin password (--user=|--email= [--password=])'],
        'user:2fa-off'        => ['cmdUserTwoFactorOff', 'Turn off an admin\'s two-step sign-in (--user=)'],
        'api:key:create'      => ['cmdApiKeyCreate', 'Make an API key and print it once (--admin=<username>|id:<n> --name= [--kind=admin|public] [--scopes=] [--expires=YYYY-MM-DD|90d])'],
        'api:key:list'        => ['cmdApiKeyList', 'List API keys'],
        'api:key:revoke'      => ['cmdApiKeyRevoke', 'Revoke an API key (<id>)'],
        'plugin:list'         => ['cmdPluginList', 'List plugins and their status'],
        'plugin:install'      => ['cmdPluginInstall', 'Install and enable a plugin already in oc-content/plugins (--plugin=<folder>)'],
        'plugin:activate'     => ['cmdPluginActivate', 'Enable an installed plugin (--plugin=<folder>)'],
        'plugin:deactivate'   => ['cmdPluginDeactivate', 'Disable an active plugin (--plugin=<folder>)'],
        'theme:list'          => ['cmdThemeList', 'List installed public themes'],
        'theme:activate'      => ['cmdThemeActivate', 'Set the active public theme (--theme=<name>)'],
        'market:refresh'      => ['cmdMarketRefresh', 'Refresh the package catalog (--type=plugin|theme)'],
        'market:search'       => ['cmdMarketSearch', 'Search the catalog (<query> [--type=plugin|theme])'],
        'market:info'         => ['cmdMarketInfo', 'Show catalog details for a package (<slug> [--type=plugin|theme])'],
        'market:install'      => ['cmdMarketInstall', 'Install a package from the catalog (<slug> [--type=plugin|theme])'],
        'market:update'       => ['cmdMarketUpdate', 'Update installed packages from the catalog (<slug>|--all [--type=plugin|theme])'],
        'location:status'     => ['cmdLocationStatus', 'Show installed location data against the published catalog'],
        'location:update'     => ['cmdLocationUpdate', 'Install or update country locations (--country=IN|--all) [--dry-run]'],
        'location:names'      => ['cmdLocationNames', 'Fill place names in another language (--locale=el_GR) [--country=GR] [--dry-run]'],
        'doctor'              => ['cmdDoctor', 'Run environment and health checks'],
        'version'             => ['cmdVersion', 'Print the installed Shopclass version'],
        'help'                => ['cmdHelp', 'Show this help'],
    ];

    /**
     * Commands a plugin added through the `cli_commands` filter.
     *
     * @var array<string, array{callback: callable, summary: string}>
     */
    private array $added = [];

    /**
     * Collect the commands plugins add. A plugin cannot take over a core command's name.
     */
    public function __construct()
    {
        $added = function_exists('osc_apply_filter') ? osc_apply_filter('cli_commands', array()) : array();
        foreach (is_array($added) ? $added : array() as $name => $spec) {
            if (is_string($name) && $name !== '' && !isset($this->commands[$name])
                && is_array($spec) && isset($spec['callback']) && is_callable($spec['callback'])
            ) {
                $this->added[$name] = array(
                    'callback' => $spec['callback'],
                    'summary'  => (string)($spec['summary'] ?? ''),
                );
            }
        }
    }

    /**
     * Entry point: dispatch one CLI invocation.
     *
     * @param array<int, string> $argv arguments after the script name
     *
     * @return int Process exit code
     */
    public static function run(array $argv): int
    {
        return (new self())->dispatch($argv);
    }

    /**
     * Route the first argument to its command handler, reporting an unknown verb.
     *
     * @param array<int, string> $argv
     *
     * @return int Process exit code; 2 for an unknown command, 1 on a thrown error
     */
    public function dispatch(array $argv): int
    {
        $command = $argv[0] ?? 'help';
        if (in_array($command, ['-h', '--help', ''], true)) {
            $command = 'help';
        }

        if (!isset($this->commands[$command]) && !isset($this->added[$command])) {
            $this->err(sprintf("Unknown command: %s\n\n", $command));
            $this->cmdHelp([]);

            return 2;
        }

        // `<command> --help` prints the summary and never runs the command.
        if (array_intersect(array_slice($argv, 1), ['-h', '--help']) !== []) {
            $summary = isset($this->added[$command]) ? $this->added[$command]['summary'] : $this->commands[$command][1];
            $this->out(sprintf("Usage: php oc-cli.php %s [options]\n\n%s\n", $command, $summary));

            return 0;
        }

        $args = $this->parseOptions(array_slice($argv, 1));

        try {
            if (isset($this->added[$command])) {
                return (int) call_user_func($this->added[$command]['callback'], $args);
            }
            $method = $this->commands[$command][0];

            return (int) $this->$method($args);
        } catch (\Throwable $e) {
            $this->err('Error: ' . $e->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * Parse `--key=value` / `--flag` options; bare words collect under `_`.
     *
     * @param array<int, string> $args
     *
     * @return array<string, mixed>
     */
    private function parseOptions(array $args): array
    {
        $opts = [];
        foreach ($args as $arg) {
            if (strncmp($arg, '--', 2) === 0) {
                [$key, $value] = array_pad(explode('=', substr($arg, 2), 2), 2, true);
                $opts[$key]    = $value;
            } else {
                $opts['_'][] = $arg;
            }
        }

        return $opts;
    }

    /**
     * Headless install driven by the environment (or flags, which win). Reachable
     * before the app is installed because oc-cli.php loads the installer bootstrap
     * for this verb instead of oc-load.php. Idempotent: a no-op once installed.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdInstall(array $args): int
    {
        if (!array_key_exists('unattended', $args)) {
            $this->err(
                "Usage: install --unattended [options]\n"
                . "  Settings come from the environment; flags cover a no-config install and\n"
                . "  override env for site/admin. DB_*/WEB_PATH from env or config.php are authoritative.\n"
                . "  Database:  DB_NAME DB_USER [DB_PASSWORD] [DB_HOST=localhost] [DB_PORT] [DB_TABLE_PREFIX=oc_]\n"
                . "             --db-name= --db-user= --db-password= --db-host= --db-port= --db-prefix= [--create-db]\n"
                . "  Site:      WEB_PATH (e.g. https://example.com/)  [OSC_SITE_TITLE] [OSC_LOCALE=en_US]\n"
                . "             --web-url= --site-title= --locale=\n"
                . "  Admin:     OSC_ADMIN_EMAIL [OSC_ADMIN_USER=admin] [OSC_ADMIN_PASSWORD] [OSC_ADMIN_NAME]\n"
                . "             --admin-email= --admin-user= --admin-password= --admin-name=\n"
                . "  Content:   [--site-type=classifieds|shop] [--country=US] [--plugins=<slug,slug>] [--sample-data] [--sample-photos=<zip>]\n"
            );

            return 2;
        }

        // Idempotency: never re-run against a live install (struct.sql is not
        // re-runnable). Safe pre-config — returns false when nothing is configured.
        if (is_osclass_installed()) {
            $this->out("Shopclass is already installed; nothing to do.\n");

            return 0;
        }

        $env = static function (string $key): ?string {
            $value = getenv($key);

            return ($value !== false && $value !== '') ? $value : null;
        };
        $opt = static function (string $flag, ?string $envValue, ?string $default = null) use ($args) {
            if (array_key_exists($flag, $args) && is_string($args[$flag]) && $args[$flag] !== '') {
                return $args[$flag];
            }

            return $envValue ?? $default;
        };

        // DB settings and WEB_PATH: config-loader locks these into immutable
        // constants at bootstrap when the environment (or a config.php) provides
        // them, and oc_install() installs over those constants — so when defined,
        // mirror them (a flag can't override an already-defined constant, and the
        // probe must target the same database the install writes to). Otherwise
        // resolve from flags/env for a no-config install.
        if (defined('DB_NAME')) {
            $dbName   = DB_NAME;
            $dbHost   = defined('DB_HOST') ? DB_HOST : 'localhost';
            $dbUser   = defined('DB_USER') ? DB_USER : '';
            $dbPass   = defined('DB_PASSWORD') ? DB_PASSWORD : '';
            $dbPrefix = defined('DB_TABLE_PREFIX') ? DB_TABLE_PREFIX : 'oc_';
            if (defined('DB_PORT') && (string) DB_PORT !== '' && strpos((string) $dbHost, ':') === false) {
                $dbHost .= ':' . DB_PORT;
            }
        } else {
            $dbName   = $opt('db-name', $env('DB_NAME'));
            $dbHost   = $opt('db-host', $env('DB_HOST'), 'localhost');
            $dbUser   = $opt('db-user', $env('DB_USER'));
            $dbPass   = $opt('db-password', $env('DB_PASSWORD'), '');
            $dbPrefix = $opt('db-prefix', $env('DB_TABLE_PREFIX'), 'oc_');
            $dbPort   = $opt('db-port', $env('DB_PORT'));
            if ($dbPort !== null && strpos((string) $dbHost, ':') === false) {
                $dbHost .= ':' . $dbPort;
            }
        }
        $webUrl     = defined('WEB_PATH') ? WEB_PATH : $opt('web-url', $env('WEB_PATH'));
        $siteTitle  = $opt('site-title', $env('OSC_SITE_TITLE'), 'Shopclass');
        $locale     = $opt('locale', $env('OSC_LOCALE'), 'en_US');
        $adminUser  = $opt('admin-user', $env('OSC_ADMIN_USER'), 'admin');
        $adminEmail = $opt('admin-email', $env('OSC_ADMIN_EMAIL'));
        $adminName  = $opt('admin-name', $env('OSC_ADMIN_NAME'), 'Administrator');
        $createDb   = array_key_exists('create-db', $args);
        $siteType   = (string) $opt('site-type', $env('OSC_SITE_TYPE'), 'classifieds');
        $country    = strtoupper((string) $opt('country', $env('OSC_COUNTRY'), ''));
        $sampleData = array_key_exists('sample-data', $args) || $env('OSC_SAMPLE_DATA') === '1';
        $photosZip  = $opt('sample-photos', null);
        if (array_key_exists('sample-photos', $args) && $photosZip === null) {
            $this->err("--sample-photos needs a path: --sample-photos=/path/to/sample-photos.zip\n");

            return 2;
        }
        $plugins    = ShopSetup::defaultPlugins();
        if (array_key_exists('plugins', $args)) {
            $plugins = is_string($args['plugins']) ? array_values(array_filter(array_map('trim', explode(',', $args['plugins'])))) : array();
            $unknown = array_diff($plugins, array_keys(ShopSetup::PLUGINS));
            if ($unknown !== array()) {
                $this->err('Unknown --plugins entry: ' . implode(', ', $unknown) . '. Use any of: ' . implode(', ', array_keys(ShopSetup::PLUGINS)) . ".\n");

                return 2;
            }
        }

        $missing = [];
        foreach (['DB_NAME/--db-name' => $dbName, 'DB_USER/--db-user' => $dbUser,
                     'WEB_PATH/--web-url' => $webUrl, 'OSC_ADMIN_EMAIL/--admin-email' => $adminEmail] as $label => $value) {
            if ($value === null || $value === '') {
                $missing[] = $label;
            }
        }
        if ($missing) {
            $this->err('Missing required settings: ' . implode(', ', $missing) . "\n");

            return 2;
        }
        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            $this->err("Invalid admin email address.\n");

            return 2;
        }
        if (!SiteMode::isValid($siteType)) {
            $this->err("Invalid --site-type. Use classifieds or shop.\n");

            return 2;
        }
        if ($country !== '' && !preg_match('/^[A-Z]{2}$/', $country)) {
            $this->err("Invalid --country. Use a two-letter code such as US.\n");

            return 2;
        }
        if (!install_web_url_valid($webUrl)) {
            $this->err("Invalid site URL (an http:// or https:// address, with no query or fragment).\n");

            return 2;
        }
        if (!preg_match('/^[A-Za-z0-9_]+$/', (string) $dbPrefix)) {
            $this->err("Invalid table prefix (letters, numbers and underscore only).\n");

            return 2;
        }

        // Lock in WEB_PATH/REL_WEB_URL before oc_install() reaches
        // define_install_constants(), whose HTTP-derived fallback can't run under CLI.
        $webUrl = rtrim((string) $webUrl, '/') . '/';
        if (!defined('WEB_PATH')) {
            define('WEB_PATH', $webUrl);
        }
        if (!defined('REL_WEB_URL')) {
            $path = parse_url($webUrl, PHP_URL_PATH);
            define('REL_WEB_URL', ($path === null || $path === '') ? '/' : $path);
        }

        // A language that is not bundled is downloaded first, as the web installer does.
        if (!isset(osc_listLocales()[$locale])) {
            $published = preg_match(LanguageService::LOCALE_PATTERN, (string) $locale) ? LanguageService::published() : array();
            if (!isset($published[$locale])) {
                $this->err(sprintf(
                    "The language %s is not bundled and %s.\n",
                    $locale,
                    $published === null ? 'the translation repository could not be reached' : 'is not published in the translation repository'
                ));

                return 2;
            }
            if ($published[$locale]['blocked']) {
                $this->err(sprintf("The language %s cannot be installed. %s\n", $locale, $published[$locale]['reason']));

                return 2;
            }
            $this->out(sprintf("Downloading the %s language\n", $locale));
            if (LanguageService::downloadFiles($locale, null, (string) ($published[$locale]['path'] ?? '')) === null || !isset(osc_listLocales()[$locale])) {
                $this->err(sprintf("Could not download the %s language. Check that %s is writable.\n", $locale, osc_translations_path()));

                return 1;
            }
        }

        // Locale for the seeded site language and admin, mirroring the GUI installer.
        \Session::getInstance()->_set('userLocale', $locale);
        \Session::getInstance()->_set('adminLocale', $locale);

        // Feed oc_install() the settings it reads from the request in the GUI.
        Params::setParam('dbhost', $dbHost);
        Params::setParam('dbname', $dbName);
        Params::setParam('username', $dbUser);
        Params::setParam('password', $dbPass);
        Params::setParam('tableprefix', $dbPrefix);
        if ($createDb) {
            Params::setParam('createdb', '1');
            Params::setParam('admin_username', $dbUser);
            Params::setParam('admin_password', $dbPass);
        }

        $this->out(sprintf("Installing Shopclass at %s\n", WEB_PATH));

        // Schema + seed data + baseline migrations. Returns false on success, an
        // {error[, field]} array on failure.
        $result = oc_install();
        if (is_array($result)) {
            $message = isset($result['error']) ? \mindstellar\utility\Sanitize::stripTags((string) $result['error']) : 'installation failed';
            $this->err('Install failed: ' . $message . "\n");

            return 1;
        }

        // Admin account, mirroring the installer's own insert (osc_db_table, no
        // credential email). s_secret/b_moderator keep their column defaults.
        $adminPwArgs = [];
        if (array_key_exists('admin-password', $args) && is_string($args['admin-password']) && $args['admin-password'] !== '') {
            $adminPwArgs['password'] = $args['admin-password'];
        } elseif (($envAdminPw = $env('OSC_ADMIN_PASSWORD')) !== null) {
            $adminPwArgs['password'] = $envAdminPw;
        }
        [$adminPassword, $generated] = $this->resolvePassword($adminPwArgs);

        try {
            Db::table(DB_TABLE_PREFIX . 't_admin')->insert([
                's_name'     => $adminName,
                's_username' => $adminUser,
                's_password' => osc_hash_password($adminPassword),
                's_email'    => $adminEmail,
            ]);

            // Site identity, matching the GUI installer's basic_info().
            $prefTable = DB_TABLE_PREFIX . 't_preference';
            $replace   = "REPLACE INTO $prefTable (s_name, s_value, s_section, e_type) VALUES (?, ?, ?, ?)";
            install_site_title((string) $siteTitle);
            Db::execute($replace, ['contactEmail', $adminEmail, 'osclass', 'STRING']);
        } catch (\Throwable $e) {
            $this->err('Schema installed, but creating the admin account failed: ' . $e->getMessage() . "\n");

            return 1;
        }

        install_load_seed_helpers();
        if ($country !== '') {
            $this->out(sprintf("Adding the places of %s\n", $country));
            if (!install_country($country)['status']) {
                $this->err(sprintf("The places could not be added. Try again with: location:update --country=%s\n", $country));
            }
        } elseif ($siteType === SiteMode::SHOP) {
            $this->err("No country was given. Buyers cannot enter a delivery address until you add one: location:update --country=<code>\n");
        }
        $photos = new SamplePhotos($photosZip);
        if (!install_seed_site($siteType, $sampleData, $photos)) {
            $this->err("Starter categories or sample data could not be fully added; see the error log.\n");
        }
        if ($photos->missing()) {
            $this->err("Sample photos could not be downloaded, so the sample listings have no photos.\n");
        }
        if ($siteType === SiteMode::SHOP) {
            $this->installShop($plugins);
        }

        // Finalize: writes the osclass_installed sentinel LAST.
        finish_installation($adminPassword);

        $this->out("Shopclass installed successfully.\n");
        $this->out(sprintf("  Admin URL: %soc-admin/\n", WEB_PATH));
        $this->out(sprintf("  Username:  %s\n", $adminUser));
        if ($generated) {
            $this->out(sprintf("  Password:  %s\n", $adminPassword));
        }

        return 0;
    }

    /**
     * Install Aisle and the chosen shop plugins, then turn on shop mode, in the order ShopSetup::steps()
     * gives. Any failure leaves the site a classifieds site or a plugin off, and is reported.
     *
     * @param list<string> $plugins
     *
     * @return void
     */
    private function installShop(array $plugins): void
    {
        install_load_app_helpers();
        $setup = ShopSetup::probe();
        if (!$setup->offer()['available']) {
            $this->err("The Aisle shop theme is not available (no internet, not in the market yet, or package installs are off). The site stays a classifieds site.\n");

            return;
        }
        foreach ($setup->steps($plugins) as $step) {
            if ($step['action'] === 'install_package') {
                $this->out(sprintf("Installing %s\n", $step['name']));
            }
            $result = $setup->run($step);
            if (!$result['ok']) {
                $this->err(sprintf("%s: %s\n", $step['name'], $result['message']));
            } elseif ($step['action'] === 'activate_theme') {
                $this->out($result['message'] . "\n");
            }
        }
    }

    /**
     * Run the scheduled tasks that are due, or force one or every cron type.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdCron(array $args): int
    {
        $type  = (string) ($args['type'] ?? 'due');
        $valid = ['hourly', 'daily', 'weekly'];

        if ($type !== 'all' && $type !== 'due' && !in_array($type, $valid, true)) {
            $this->err("Invalid --type. Use due, hourly, daily, weekly, or all.\n");

            return 2;
        }

        // During a restore only the restore's own jobs run; the schedule waits.
        if (\mindstellar\job\JobWorker::restoring()) {
            $ran = \mindstellar\job\JobWorker::run(50);
            $this->out(sprintf("A backup is being restored: ran %d of its jobs and nothing else.\n", $ran));

            return 0;
        }

        // Mirrors index.php's cron dispatch: mark the run so nested code never
        // tries to schedule another auto-cron pass.
        if (!defined('__FROM_CRON__')) {
            define('__FROM_CRON__', true);
        }

        if ($type === 'due') {
            Params::setParam('cron-type', '');
            require LIB_PATH . 'osclass/cron.php';
            $this->out("Ran the due scheduled tasks.\n");

            return 0;
        }

        $types = $type === 'all' ? $valid : [$type];
        foreach ($types as $t) {
            Params::setParam('cron-type', $t);
            // cron.php is procedural and gates each block on the cron-type param,
            // so requiring it once per type runs exactly that schedule.
            require LIB_PATH . 'osclass/cron.php';
            $this->out(sprintf("Ran %s cron.\n", $t));
        }

        return 0;
    }

    /**
     * Run the pending migrations. The --skip-db and --skip-reconcile flags are accepted and ignored.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdDbUpgrade(array $args): int
    {
        $result = DatabaseTools::upgrade();

        if ($result['error'] === 0) {
            $this->out($result['message'] . "\n");

            return 0;
        }

        $this->err($result['message'] . "\n");

        return 1;
    }

    /**
     * Update the core files from the newest release, then run the migrations. Runs as the
     * shell user, so it works where the web server user cannot write the files.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success or when already current
     */
    private function cmdCoreUpdate(array $args): int
    {
        if (Demo::active()) {
            $this->err("Disabled in demo mode.\n");

            return 1;
        }
        if (osc_self_update_disabled()) {
            $this->err("Self-update is disabled on this install. Deploy a newer image instead.\n");

            return 1;
        }

        $major = array_key_exists('major', $args);
        $minor = array_key_exists('minor', $args);
        if ($major && $minor) {
            $this->err("Use --minor or --major, not both.\n");

            return 1;
        }
        $info = Osclass::getPackageInfo(true, $isFresh, $major ? ReleaseChannel::ANY_LINE : ($minor ? ReleaseChannel::SAME_MAJOR : ReleaseChannel::OWN_LINE));
        $waiting = Osclass::lastWaiting();
        if ($waiting !== null) {
            $this->out(sprintf("Shopclass %s needs version %s or newer first.\n", $waiting['version'], $waiting['from']));
        }
        $reinstall = array_key_exists('reinstall', $args);
        if (!is_array($info) || empty($info['s_new_version'])) {
            if ($waiting !== null) {
                return $reinstall ? 1 : 0;
            }
            $this->err("Could not read the latest release from GitHub. Try again later.\n");

            return 1;
        }

        $package = new Osclass($info, $reinstall);
        $target    = (string) $package->getNewVersion();
        [$allowed, $line] = match (true) {
            $major  => array(true, ''),
            $minor  => array((int) $target === (int) OSCLASS_VERSION, (int) OSCLASS_VERSION . '.x '),
            default => array(!Osclass::newMinor(OSCLASS_VERSION, $target), implode('.', array_slice(explode('.', OSCLASS_VERSION), 0, 2)) . '.x '),
        };
        $open = array_column(array_filter(Osclass::newerLines($info), static fn (array $next): bool => $next['from'] === ''), 'version');
        foreach ($allowed ? $open : array($target, ...$open) as $newer) {
            if (version_compare(OSCLASS_VERSION, $newer, '<')) {
                $this->out(sprintf(
                    "Shopclass %s is available. To take it, run: php oc-cli.php core:update --%s\n",
                    $newer,
                    (int) $newer === (int) OSCLASS_VERSION ? 'minor' : 'major'
                ));
            }
        }
        if (!$reinstall && (!$allowed || !$package->isUpgradable()) && $this->updateUnfinished()) {
            return 1;
        }
        if (!$allowed || ($reinstall && version_compare(OSCLASS_VERSION, $target, '>'))) {
            $this->out(sprintf("There is no %srelease to %s. You have Shopclass %s.\n", $line, $reinstall ? 'reinstall' : 'update to', OSCLASS_VERSION));

            return $reinstall ? 1 : 0;
        }
        if (!$reinstall && !$package->isUpgradable()) {
            // The saved package says nothing about today; one a filter put in its place does.
            if (!$isFresh && $info === (osc_update_check_state('core')['package'] ?? null)) {
                $this->err("Could not read the latest release from GitHub. Try again later.\n");

                return 1;
            }
            $this->out(sprintf($waiting === null ? "Shopclass %s is already the newest %srelease.\n" : "Shopclass %s has no %supdate to take now.\n", OSCLASS_VERSION, $line));

            return 0;
        }

        $this->out(sprintf("Updating Shopclass %s to %s...\n", OSCLASS_VERSION, $package->getNewVersion()));
        (new Upgrade($package))->doUpgrade();
        if (Osclass::newVersionOnDisk() !== $package->getNewVersion()) {
            $this->err("The new files did not arrive. Nothing else was changed.\n");

            return 1;
        }

        $this->out("Files updated. Updating the database...\n");

        // A new process, so the migrations load the new files and not this process's class map.
        $code = function_exists('proc_open') ? $this->runChild(['db:upgrade']) : null;
        if ($code === null) {
            $this->err("Now run: php oc-cli.php db:upgrade\n");

            return 1;
        }

        return $code;
    }

    /**
     * Say how to finish an update that is half done, if there is one.
     *
     * @return bool
     */
    private function updateUnfinished(): bool
    {
        if (osc_maintenance_is_upgrading(ABS_PATH . '.maintenance')) {
            $this->err("An update is running, or it stopped. If it is not done in a few minutes, run: php oc-cli.php core:update --reinstall\n");

            return true;
        }
        if (Osclass::databaseBehind()) {
            $this->err("The database update is not done. Run: php oc-cli.php db:upgrade\n");

            return true;
        }

        return false;
    }

    /**
     * Run another oc-cli.php command in its own PHP process, sharing this one's terminal.
     *
     * @param array<string> $args
     *
     * @return int|null its exit code, or null when it could not start
     */
    private function runChild(array $args): ?int
    {
        $command = array_merge(array(PHP_BINARY, ABS_PATH . 'oc-cli.php'), $args);
        $process = proc_open($command, array(STDIN, STDOUT, STDERR), $pipes);
        if (!is_resource($process)) {
            $this->err('Could not start ' . implode(' ', $command) . "\n");

            return null;
        }

        return proc_close($process);
    }

    /**
     * Add what struct.sql declares and this database lacks. Refuses while a migration is
     * pending; --dry-run still runs, since it changes nothing either way.
     *
     * @param array<string, mixed> $args
     *
     * @return int 0 when nothing failed
     */
    private function cmdDbRepair(array $args): int
    {
        if (array_key_exists('dry-run', $args)) {
            $this->schemaReport();
            $this->out("\nDry run: nothing was changed.\n");

            return 0;
        }

        try {
            $runner = \mindstellar\migration\MigrationRunner::forCore();
            $runner->ensureLedger();
            $pending = $runner->pending();
        } catch (\Throwable $e) {
            $this->err('Could not check pending migrations: ' . $e->getMessage() . "\n");

            return 1;
        }
        if ($pending !== []) {
            $this->err("An upgrade is waiting. Run db:upgrade first: it fixes most of these safely.\n");

            return 1;
        }

        $result = DatabaseTools::repair();
        if ($result === null) {
            $this->err("An upgrade is running. Try again when it has finished.\n");

            return 1;
        }

        if ($result['ran'] === [] && $result['failed'] === []) {
            $this->out("Schema already matches struct.sql — nothing to repair.\n");

            return 0;
        }

        if ($result['ran'] !== []) {
            $this->out(sprintf("Ran %d statement(s):\n", count($result['ran'])));
            foreach ($result['ran'] as $query) {
                $this->out('  ' . trim(preg_replace('/\s+/', ' ', (string) $query)) . "\n");
            }
        }

        if ($result['failed'] !== []) {
            $this->err(sprintf("%d statement(s) failed:\n", count($result['failed'])));
            foreach ($result['failed'] as $query) {
                $this->err('  ' . trim(preg_replace('/\s+/', ' ', (string) $query)) . "\n");
            }

            return 1;
        }

        return 0;
    }

    /**
     * Rebuild the listing filter index in the foreground; --from=<id> resumes after that listing.
     *
     * @return int 0 when done, 1 when the database stopped it
     */
    private function cmdSearchReindex(array $args): int
    {
        $from = isset($args['from']) ? (int) $args['from'] : 0;
        try {
            \mindstellar\search\FacetJobs::reindex($from, function (string $text): void {
                $this->out($text . "\n");
            });
        } catch (\mindstellar\database\DbException $e) {
            $this->err('Reindex stopped: ' . trim((string) preg_replace('/\s+/', ' ', $e->getMessage())) . "\n");

            return 1;
        }

        return 0;
    }

    /**
     * Report where this database differs from struct.sql, then whether the site is ready for
     * strict SQL mode. --strict prints only the second part. Reads only; changes nothing.
     *
     * @return int 0 when the schema matches and the site is ready, 1 otherwise
     */
    private function cmdDbDoctor(array $args): int
    {
        if (array_key_exists('strict', $args)) {
            return $this->strictReport();
        }
        $schema = $this->schemaReport();
        $this->out("\n");

        return max($schema, $this->strictReport());
    }

    /**
     * Print whether the site is ready for strict SQL mode: the server's mode, the constant,
     * zero dates, length settings larger than their columns, and writes refused in the last 7 days.
     *
     * @return int 0 when ready, 1 when not
     */
    private function strictReport(): int
    {
        $report = \mindstellar\database\StrictModeReadiness::report(DB_TABLE_PREFIX, time());
        $line   = function (string $label, string $value): void {
            $this->out(sprintf("  %-20s %s\n", $label, $value));
        };
        $strict = [\mindstellar\database\StrictModeReadiness::class, 'isStrict'];

        $this->out("Strict SQL mode\n");
        if ($report['error'] !== '') {
            $this->err('Could not check strict SQL mode readiness: ' . $report['error'] . "\n");

            return 1;
        }
        $line('Server mode', ($strict($report['server_mode']) ? 'strict' : 'not strict')
            . ' (' . ($report['server_mode'] !== '' ? $report['server_mode'] : 'empty') . ')');
        $line('OSC_DB_STRICT_MODE', $report['constant']
            ? ($strict($report['session_mode']) ? 'set; the server\'s mode is kept' : 'set, but the server\'s mode is not strict')
            : 'not set; Shopclass turns the strict modes off');

        $zero = [];
        foreach ((array) $report['zero_dates'] as $column => $rows) {
            $zero[] = $column . ' (' . $rows . ' rows)';
        }
        $line('Zero dates', $zero === [] ? 'none' : implode(', ', $zero));
        $line('Zero-date defaults', $report['zero_defaults'] === [] ? 'none' : implode(', ', $report['zero_defaults']));

        $settings = [];
        foreach ($report['settings'] as $s) {
            $settings[] = sprintf('%s is %d, %s holds %d', $s['setting'], $s['value'], $s['column'], $s['width']);
        }
        $line('Length settings', $settings === [] ? 'fit their columns' : implode('; ', $settings));

        if (empty($report['log_enabled'])) {
            $line('Refused writes', 'unknown; not recorded while the activity log is off');
        } else {
            $total = array_sum(array_column($report['refused'], 'count'));
            $line('Refused writes', $total === 0 ? 'none in the last 7 days' : $total . ' in the last 7 days');
            foreach ($report['refused'] as $r) {
                $this->out(sprintf(
                    "    %-40s %-16s %d time(s), last %s\n",
                    $this->cliSafe($r['column'] !== '' ? $r['column'] : '(unknown column)'),
                    $this->cliSafe($r['kind']),
                    $r['count'],
                    $r['last']
                ));
            }
        }

        if (\mindstellar\database\StrictModeReadiness::ready($report)) {
            $this->out("Ready for strict SQL mode.\n");

            return 0;
        }
        $this->out("Not ready: fix the lines above first. Refused writes are listed in the admin activity log.\n");

        return 1;
    }

    /**
     * A database-sourced string, safe to print to a terminal: only letters, digits, `_.$ -`.
     *
     * @param string $text
     *
     * @return string
     */
    private function cliSafe(string $text): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_.$ -]/', '', $text);
    }

    /**
     * Report where this database differs from struct.sql. Reads only; changes nothing.
     *
     * db:repair fixes a missing table, column or index, and a column with the wrong type.
     * It cannot fix a nullability difference or an index with the wrong columns, and it
     * leaves an extra column or index alone on purpose. Those need a person to look at them.
     *
     * @return int 0 when the schema matches or has only extras, 1 otherwise
     */
    private function schemaReport(): int
    {
        try {
            $findings = (new \mindstellar\database\SchemaDoctor(Connection::getInstance()))->diagnose();
        } catch (\Throwable $e) {
            $this->err('Could not read the schema: ' . $e->getMessage() . "\n");

            return 1;
        }

        if ($findings === []) {
            $this->out("Schema matches struct.sql — nothing to report.\n");

            return 0;
        }

        $labels = [
            \mindstellar\database\SchemaDoctor::MISSING_TABLE  => 'missing table',
            \mindstellar\database\SchemaDoctor::MISSING_COLUMN => 'missing column',
            \mindstellar\database\SchemaDoctor::MISSING_INDEX  => 'missing index',
            \mindstellar\database\SchemaDoctor::COLUMN_TYPE    => 'column has a different type',
            \mindstellar\database\SchemaDoctor::EXTRA_COLUMN   => 'extra column',
            \mindstellar\database\SchemaDoctor::EXTRA_INDEX    => 'extra index',
            \mindstellar\database\SchemaDoctor::INDEX_COLUMNS  => 'index has different columns',
            \mindstellar\database\SchemaDoctor::NULLABILITY    => 'column differs in whether it can be empty',
        ];

        $byTable = [];
        foreach ($findings as $f) {
            $byTable[$f['table']][] = $f;
        }
        ksort($byTable);

        $this->out(sprintf(
            "%d difference(s) in %d table(s), against struct.sql for %s:\n\n",
            count($findings),
            count($byTable),
            OSCLASS_VERSION
        ));

        foreach ($byTable as $table => $rows) {
            $this->out($table . "\n");
            foreach ($rows as $f) {
                $this->out(sprintf("  %-30s %s\n", $f['name'], $labels[$f['kind']] ?? $f['kind']));
                if (in_array($f['kind'], DatabaseTools::EXTRA, true)) {
                    $this->out(sprintf("      this database has %s\n", $f['found']));
                    continue;
                }
                if ($f['found'] === 'absent') {
                    $this->out(sprintf("      core declares %s; this database has none\n", $f['declared']));
                    continue;
                }
                $this->out(sprintf(
                    "      core declares %s, this database has %s\n",
                    $f['declared'],
                    $f['found']
                ));
            }
            $this->out("\n");
        }

        $this->out("Nothing was changed, and not every line above is a problem.\n");
        $this->out("  db:repair fixes a missing table, column or index, and a column with the wrong type.\n");
        $this->out("  An extra column or index is usually something a plugin or your team added on\n");
        $this->out("  purpose; db:repair leaves it alone. Delete it only if you are sure nothing uses it.\n");
        $this->out("  db:repair does not change a nullability difference or an index with the wrong\n");
        $this->out("  columns. Ask for help before changing those by hand.\n");

        $problems = array_filter($findings, static fn (array $f): bool => !in_array($f['kind'], DatabaseTools::EXTRA, true));

        return $problems === [] ? 0 : 1;
    }

    /**
     * Container-only step: OSC_BUNDLED_CONTENT_PATH points at a pristine copy of
     * oc-content baked into the image, outside the persistent volume; when it
     * exists, install bundled plugins/themes missing from the live oc-content
     * and refresh ones this image ships a newer version of (PackageReconciler).
     * A no-op on every install that isn't running from that image layout.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdPackageReconcile(array $args): int
    {
        $pristineRoot = (string) (getenv('OSC_BUNDLED_CONTENT_PATH') ?: '');
        if ($pristineRoot === '' || !is_dir($pristineRoot)) {
            $this->out("No bundled content path configured for this install; nothing to reconcile.\n");

            return 0;
        }

        $actions = array_merge(
            PackageReconciler::reconcile($pristineRoot, PLUGINS_PATH, THEMES_PATH),
            PackageReconciler::reconcileLanguages(rtrim($pristineRoot, '/') . '/languages', osc_translations_path())
        );
        if ($actions === []) {
            $this->out("Bundled plugins, themes and languages already up to date.\n");

            return 0;
        }
        foreach ($actions as $line) {
            $this->out($line . "\n");
        }

        return 0;
    }

    /**
     * Flush the object cache.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdCacheFlush(array $args): int
    {
        // The default per-request driver has nothing to flush and returns false;
        // that is not a failure, so the exit code stays 0.
        $flushed = osc_cache_flush();
        $this->out($flushed ? "Object cache flushed.\n" : "Nothing to flush (no persistent cache backend active).\n");

        return 0;
    }

    /**
     * Turn the job queue crank, and nothing else.
     *
     * The queue is otherwise drained only from the generic `cron` hook, which means
     * `cron --type=hourly` -- and that runs the whole hourly schedule: expiry mail,
     * purges, stats. Nobody can safely run that every two minutes, so the queue got at
     * most one 20-second pass an hour, which does not keep up with a busy site and never
     * clears a backlog. Auto-cron cannot help either: it reaches the site over HTTP at
     * its own public URL, which an origin behind a proxy cannot hairpin back to.
     *
     * This runs the worker alone, so it is safe on a tight schedule:
     *
     *     * * * * * php oc-cli.php jobs:work --max-seconds=50
     *
     * With --listen it keeps running (an hour by default) and starts a fresh worker as soon
     * as a job is due: at once with a Redis or Valkey cache, within seconds without one.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 1 when a job has stopped retrying
     */
    private function cmdJobsWork(array $args): int
    {
        $listen     = !empty($args['listen']);
        $maxSeconds = (int) ($args['max-seconds'] ?? ($listen ? 3600 : 20));
        if ($maxSeconds < 1) {
            $this->err("--max-seconds must be 1 or more.\n");

            return 2;
        }
        if ($listen && !function_exists('proc_open')) {
            $this->err("--listen needs proc_open, which this PHP has turned off.\n");

            return 2;
        }
        if ($listen) {
            // Each pass is its own process, so no cached data or memory outlives it.
            $spawn = function (string ...$args): void {
                $this->runChild($args);
            };
            \mindstellar\job\JobWorker::listen(
                $maxSeconds,
                static fn () => $spawn('jobs:work', '--max-seconds=50'),
                null,
                static fn () => $spawn('cron', '--type=due')
            );

            return 0;
        }

        $queue   = \mindstellar\job\JobQueue::getInstance();
        $started = time();

        $ran = \mindstellar\job\JobWorker::run($maxSeconds);

        $after   = $queue->count(\mindstellar\job\JobQueue::STATUS_PENDING);
        $stuck   = $queue->count(\mindstellar\job\JobQueue::STATUS_ERROR);
        $elapsed = time() - $started;

        $this->out(sprintf(
            "Ran %d job(s) in %ds — %d pending, %d gave up.\n",
            $ran,
            $elapsed,
            $after,
            $stuck
        ));

        // A backlog still draining is the normal case on a schedule, so it is not a
        // failure. Jobs the worker gave up on are, and they are what a cron log should
        // be able to notice.
        return $stuck > 0 ? 1 : 0;
    }

    /**
     * Report what is on the queue, and name anything that stopped retrying.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 1 when a job has stopped retrying
     */
    private function cmdJobsStatus(array $args): int
    {
        $queue = \mindstellar\job\JobQueue::getInstance();
        $only  = trim((string) ($args['type'] ?? ''));
        $all   = $queue->stats($only === '' ? null : $only);

        $this->out(sprintf(
            "pending %d (due %d)   running %d   gave up %d   oldest due %s\n",
            $all['pending'],
            $all['due'],
            $all['running'],
            $all['error'],
            $all['due_since'] ?? '-'
        ));

        \mindstellar\job\JobWorker::registerHandlers();
        $types = $only === '' ? $queue->queuedTypes() : array($only);
        if ($types !== array()) {
            $this->out(sprintf("\n  %-40s %8s %8s %8s  %s\n", 'type', 'pending', 'running', 'gave up', 'oldest due'));
        }
        foreach ($types as $type) {
            $stats = $queue->stats($type);
            $this->out(sprintf(
                "  %-40s %8d %8d %8d  %s%s\n",
                $type,
                $stats['pending'],
                $stats['running'],
                $stats['error'],
                $stats['due_since'] ?? '-',
                \mindstellar\job\JobRegistry::has($type) ? '' : '   [no handler registered]'
            ));
        }

        $dead = $queue->deadLetters(20);
        if ($only !== '') {
            $dead = array_values(array_filter($dead, static fn ($row) => $row['s_type'] === $only));
        }
        if ($dead !== array()) {
            $this->out("\nGave up:\n");
            foreach ($dead as $row) {
                $this->out(sprintf(
                    "  #%-8s %-30s %s\n",
                    $row['pk_i_id'],
                    $row['s_type'],
                    (string) $row['s_last_error']
                ));
            }
        }

        return $all['error'] > 0 ? 1 : 0;
    }

    /**
     * The backup:* commands, run by BackupCommands.
     *
     * @return BackupCommands
     */
    private function backups(): BackupCommands
    {
        return new BackupCommands(
            function (string $text): void {
                $this->out($text);
            },
            function (string $text): void {
                $this->err($text);
            }
        );
    }

    private function cmdBackupCreate(array $args): int
    {
        return $this->backups()->create($args);
    }

    private function cmdBackupList(array $args): int
    {
        return $this->backups()->list($args);
    }

    private function cmdBackupRestore(array $args): int
    {
        return $this->backups()->restore($args);
    }

    private function cmdBackupDelete(array $args): int
    {
        return $this->backups()->delete($args);
    }

    /**
     * The api:key:* commands, run by ApiKeyCommands.
     */
    private function apiKeys(): ApiKeyCommands
    {
        return new ApiKeyCommands(
            function (string $text): void {
                $this->out($text);
            },
            function (string $text): void {
                $this->err($text);
            }
        );
    }

    private function cmdApiKeyCreate(array $args): int
    {
        return $this->apiKeys()->create($args);
    }

    private function cmdApiKeyList(array $args): int
    {
        return $this->apiKeys()->list($args);
    }

    private function cmdApiKeyRevoke(array $args): int
    {
        return $this->apiKeys()->revoke($args);
    }

    /**
     * Pre-generate every sitemap document into the cache.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 1 when any document failed
     */
    private function cmdSitemapWarm(array $args): int
    {
        $map = Sitemap::getInstance()->warmCache();
        foreach ($map as $doc => $ok) {
            $this->out(sprintf("  %-12s %s\n", $doc, $ok ? 'ok' : 'FAILED'));
        }

        return in_array(false, $map, true) ? 1 : 0;
    }

    /**
     * Create an admin account, generating a password when none is given.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdUserCreateAdmin(array $args): int
    {
        $username = trim((string) ($args['user'] ?? ''));
        $email    = trim((string) ($args['email'] ?? ''));
        $name     = trim((string) ($args['name'] ?? 'Administrator'));

        if ($username === '' || $email === '') {
            $this->err("Usage: user:create-admin --user=<username> --email=<email> [--password=<pw>] [--name=<name>]\n");

            return 2;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->err("Invalid email address.\n");

            return 2;
        }
        if (Admin::getInstance()->findByUsername($username)) {
            $this->err(sprintf("An admin with username '%s' already exists.\n", $username));

            return 1;
        }
        if (Admin::getInstance()->findByEmail($email)) {
            $this->err(sprintf("An admin with email '%s' already exists.\n", $email));

            return 1;
        }

        [$password, $generated] = $this->resolvePassword($args);

        // Mirrors the installer's admin insert: s_secret and b_moderator are left
        // to their column defaults (empty secret, full admin).
        $inserted = Admin::getInstance()->insert([
            's_name'     => $name,
            's_username' => $username,
            's_password' => osc_hash_password($password),
            's_email'    => $email,
        ]);
        if (!$inserted) {
            $this->err("Could not create the admin account.\n");

            return 1;
        }

        $this->out(sprintf("Admin '%s' created.\n", $username));
        if ($generated) {
            $this->out(sprintf("Generated password: %s\n", $password));
        }

        return 0;
    }

    /**
     * Reset an admin password, generating one when none is given.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdUserResetPassword(array $args): int
    {
        $username = trim((string) ($args['user'] ?? ''));
        $email    = trim((string) ($args['email'] ?? ''));

        if ($username === '' && $email === '') {
            $this->err("Usage: user:reset-password --user=<username>|--email=<email> [--password=<pw>]\n");

            return 2;
        }

        $admin = $username !== ''
            ? Admin::getInstance()->findByUsername($username)
            : Admin::getInstance()->findByEmail($email);
        if (!$admin) {
            $this->err("No matching admin found.\n");

            return 1;
        }

        [$password, $generated] = $this->resolvePassword($args);

        if (!\mindstellar\auth\AdminPassword::set((int) $admin['pk_i_id'], $password)) {
            $this->err("Could not update the password.\n");

            return 1;
        }

        $this->out(sprintf("Password reset for admin '%s'; every sign-in of theirs has ended.\n", $admin['s_username']));
        if ($generated) {
            $this->out(sprintf("Generated password: %s\n", $password));
        }

        return 0;
    }

    /**
     * Turn off an admin's two-step sign-in, for one locked out of their app and backup codes.
     *
     * @param array<string, mixed> $args
     *
     * @return int
     */
    private function cmdUserTwoFactorOff(array $args): int
    {
        $admin = Admin::getInstance()->findByUsername(trim((string) ($args['user'] ?? '')));
        if (!$admin) {
            $this->err("Usage: user:2fa-off --user=<username>\nNo matching admin found.\n");

            return 1;
        }

        \mindstellar\security\AdminTwoFactor::disable((int) $admin['pk_i_id']);
        $this->out(sprintf("Two-step sign-in turned off for admin '%s'.\n", $admin['s_username']));

        return 0;
    }

    /**
     * Resolve a password from --password, or generate one.
     *
     * @param array<string, mixed> $args
     *
     * @return array{0: string, 1: bool} [plain password, was generated]
     */
    private function resolvePassword(array $args): array
    {
        $supplied = $args['password'] ?? null;
        if (is_string($supplied) && $supplied !== '') {
            return [$supplied, false];
        }

        return [osc_genRandomPassword(12), true];
    }

    /**
     * Normalise a plugin reference to the `folder/index.php` form the Plugins
     * registry stores, so the CLI can accept the bare folder name.
     *
     * @param string $plugin Folder name, or an existing folder/index.php path
     *
     * @return string
     */
    private function normalisePluginPath(string $plugin): string
    {
        $plugin = trim($plugin, "/ \t\n\r\0\x0B");

        return str_ends_with($plugin, '.php') ? $plugin : $plugin . '/index.php';
    }

    /**
     * List every plugin found on disk with its status and version.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdPluginList(array $args): int
    {
        $plugins = Plugins::listAll();
        if ($plugins === array()) {
            $this->out("No plugins found.\n");

            return 0;
        }

        $this->out(sprintf("  %-8s %-30s %-10s %s\n", 'STATUS', 'PLUGIN', 'VERSION', 'FOLDER'));
        foreach ($plugins as $path) {
            $info   = Plugins::getInfo($path);
            $status = Plugins::isEnabled($path) ? 'enabled'
                : (Plugins::isInstalled($path) ? 'disabled' : '-');
            $folder = str_replace('/index.php', '', $path);
            $this->out(sprintf(
                "  %-8s %-30s %-10s %s\n",
                $status,
                $info['plugin_name'],
                $info['version'] !== '' ? $info['version'] : '?',
                $folder
            ));
        }

        return 0;
    }

    /**
     * Install and enable a plugin whose files are in place, as the admin's Install button does.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdPluginInstall(array $args): int
    {
        $plugin = trim((string) ($args['plugin'] ?? ''));
        if ($plugin === '') {
            $this->err("Usage: plugin:install --plugin=<folder>\n");

            return 2;
        }
        if (str_contains($plugin, '..')) {
            $this->err("Give the plugin's folder in oc-content/plugins, not a path outside it.\n");

            return 2;
        }

        $blocked = PluginDependencies::refuseActivation($this->normalisePluginPath($plugin));
        if ($blocked !== null) {
            $this->err(sprintf("Plugin '%s': %s\n", $plugin, $blocked));

            return 1;
        }

        // Plugins::install() treats any output as a failure, so it must land in a buffer.
        $level = ob_get_level();
        ob_start();
        $result = Plugins::install($this->normalisePluginPath($plugin));
        while (ob_get_level() > $level) {
            ob_end_clean();
        }

        if ($result === true) {
            $this->out(sprintf("Plugin '%s' installed and enabled.\n", $plugin));

            return 0;
        }

        $this->err(sprintf("Plugin '%s': %s\n", $plugin, Plugins::installError($result)));

        return 1;
    }

    /**
     * Enable an installed plugin.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdPluginActivate(array $args): int
    {
        $plugin = trim((string) ($args['plugin'] ?? ''));
        if ($plugin === '') {
            $this->err("Usage: plugin:activate --plugin=<folder>\n");

            return 2;
        }

        $path = $this->normalisePluginPath($plugin);
        if (!Plugins::isInstalled($path)) {
            $this->err(sprintf("Plugin '%s' is not installed. Run plugin:install first.\n", $plugin));

            return 1;
        }
        if (Plugins::isEnabled($path)) {
            $this->err(sprintf("Plugin '%s' is already enabled.\n", $plugin));

            return 1;
        }

        $blocked = PluginDependencies::refuseActivation($path);
        if ($blocked !== null) {
            $this->err(sprintf("Plugin '%s': %s\n", $plugin, $blocked));

            return 1;
        }

        if (!Plugins::activate($path)) {
            $this->err(sprintf("Could not enable plugin '%s'.\n", $plugin));

            return 1;
        }

        $this->out(sprintf("Plugin '%s' enabled.\n", $plugin));

        return 0;
    }

    /**
     * Disable an active plugin.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdPluginDeactivate(array $args): int
    {
        $plugin = trim((string) ($args['plugin'] ?? ''));
        if ($plugin === '') {
            $this->err("Usage: plugin:deactivate --plugin=<folder>\n");

            return 2;
        }

        $path = $this->normalisePluginPath($plugin);
        if (!Plugins::isEnabled($path)) {
            $this->err(sprintf("Plugin '%s' is not enabled.\n", $plugin));

            return 1;
        }

        if (!Plugins::deactivate($path)) {
            $this->err(sprintf("Could not disable plugin '%s'.\n", $plugin));

            return 1;
        }

        $this->out(sprintf("Plugin '%s' disabled.\n", $plugin));

        return 0;
    }

    /**
     * List the installed public themes, marking the active one.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdThemeList(array $args): int
    {
        $themes  = WebThemes::getInstance()->getListThemes();
        $current = osc_theme();
        if ($themes === array()) {
            $this->out("No themes found.\n");

            return 0;
        }

        foreach ($themes as $theme) {
            $this->out(sprintf("  %s %s\n", $theme === $current ? '*' : ' ', $theme));
        }
        $this->out("\n* = active theme\n");

        return 0;
    }

    /**
     * Set the active public theme.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdThemeActivate(array $args): int
    {
        $theme = trim((string) ($args['theme'] ?? ''));
        if ($theme === '') {
            $this->err("Usage: theme:activate --theme=<name>\n");

            return 2;
        }

        if (!in_array($theme, WebThemes::getInstance()->getListThemes(), true)) {
            $this->err(sprintf("Theme '%s' is not installed. Run theme:list to see available themes.\n", $theme));

            return 1;
        }
        if ($theme === osc_theme()) {
            $this->out(sprintf("Theme '%s' is already active.\n", $theme));

            return 0;
        }

        $incompatible = PluginDependencies::refuseTheme($theme)
            ?? PluginDependencies::themeModeProblem(WebThemes::getInstance()->loadThemeInfo($theme));
        if ($incompatible !== null) {
            $this->err(sprintf("Theme '%s': %s\n", $theme, $incompatible));

            return 1;
        }

        $deps     = PluginDependencies::forSite();
        $requires = PluginDependencies::themeRequirements($theme) ?? [];
        if ($deps->activateTheme($theme, $requires, true) === 'held') {
            $this->err(sprintf("Theme '%s' needs these plugins installed and enabled first:\n", $theme));
            foreach ($deps->missingRequired($requires) as $row) {
                $this->err(sprintf("  %s %s (%s)\n", $row['slug'], $row['constraint'], $row['status']));
            }
            $this->err("Get them with market:install <slug> or plugin:activate --plugin=<folder>, then try again.\n");

            return 1;
        }

        $this->out(sprintf("Theme '%s' activated.\n", $theme));

        return 0;
    }

    /**
     * Resolve --type into the plugin/theme catalog namespace, erroring on
     * anything else since those are the only two registries.
     *
     * @param array<string, mixed> $args
     *
     * @return string|null 'plugin' or 'theme'; null when --type was something else
     */
    private function marketType(array $args): ?string
    {
        $type = (string) ($args['type'] ?? 'plugin');
        if (!in_array($type, ['plugin', 'theme'], true)) {
            $this->err("Invalid --type. Use plugin or theme.\n");

            return null;
        }

        return $type;
    }

    /**
     * Refuses state-changing market operations under DEMO or when package
     * installs are disabled for this deployment.
     *
     * @return int 0 when the operation may proceed, 1 when it is refused
     */
    private function marketWriteGuard(): int
    {
        if (Demo::active()) {
            $this->err("Disabled in demo mode.\n");

            return 1;
        }
        if (osc_package_installs_disabled()) {
            $this->err("Package installs are disabled for this install (OSC_DISABLE_PACKAGE_INSTALLS).\n");

            return 1;
        }

        return 0;
    }

    /**
     * A byte count as a human-readable size.
     *
     * @param int $bytes
     *
     * @return string 'unknown size' for a non-positive count
     */
    private function formatBytes(int $bytes): string
    {
        return $bytes > 0 ? Formatting::bytes($bytes) : 'unknown size';
    }

    /**
     * Prints slug, target version, size, and source host before an install/update
     * actually touches disk, per the market's "say what you're about to do" contract.
     *
     * @param string               $slug
     * @param array<string, mixed> $target   a versionEntry: version, url, size, ...
     * @param bool                 $isUpdate Word it as an update rather than an install
     */
    private function printInstallPlan(string $slug, array $target, bool $isUpdate = false): void
    {
        $host = parse_url((string) ($target['url'] ?? ''), PHP_URL_HOST);
        $this->out(sprintf(
            "%s %s -> %s  (%s, from %s)\n",
            $isUpdate ? 'Updating' : 'Installing',
            $slug,
            (string) ($target['version'] ?? '?'),
            $this->formatBytes((int) ($target['size'] ?? 0)),
            $host !== null && $host !== '' ? $host : 'unknown host'
        ));
    }

    /**
     * Print the outcome of an installer run and turn it into an exit code.
     *
     * @param array<string, mixed> $result Installer::install()/update() return shape
     *
     * @return int 0 on success, 1 on failure
     */
    private function reportInstallerResult(array $result): int
    {
        if (!empty($result['ok'])) {
            $message = (string) ($result['message'] ?? '');
            $this->out(sprintf(
                "  OK: %s %s installed.%s\n",
                (string) ($result['slug'] ?? ''),
                (string) ($result['version'] ?? ''),
                $message !== '' ? ' ' . $message : ''
            ));

            return 0;
        }

        $message = (string) ($result['message'] ?? 'unknown error');
        $this->err(sprintf(
            "  FAILED: %s%s\n",
            $message,
            !empty($result['rolled_back']) ? ' (rolled back)' : ''
        ));

        return 1;
    }

    /**
     * Refetch the package catalog for one registry.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdMarketRefresh(array $args): int
    {
        $type = $this->marketType($args);
        if ($type === null) {
            return 2;
        }

        $catalog = $type === 'plugin' ? Catalog::forPlugins() : Catalog::forThemes();

        $this->out(sprintf("Refreshing %s catalog...\n", $type));
        $index   = $catalog->index(true);
        $updates = $catalog->updates(true);

        // The catalog writes its check timestamp/error straight to the DB without
        // updating Preference's in-process cache; reload it so lastChecked()/lastError()
        // reflect the fetch that just happened instead of whatever was cached at boot.
        osc_reset_preferences();

        if ($catalog->lastError() !== null) {
            $this->err('Refresh failed: ' . $catalog->lastError() . "\n");

            return 1;
        }

        $this->out(sprintf(
            "  %d package(s) in the index, %d with published versions. Last checked: %s\n",
            count($index),
            count($updates),
            date('Y-m-d H:i:s', $catalog->lastChecked())
        ));

        return 0;
    }

    /**
     * Search the package catalog.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdMarketSearch(array $args): int
    {
        $type = $this->marketType($args);
        if ($type === null) {
            return 2;
        }

        $query = trim((string) ($args['_'][0] ?? ''));
        if ($query === '') {
            $this->err("Usage: market:search <query> [--type=plugin|theme]\n");

            return 2;
        }

        $catalog = $type === 'plugin' ? Catalog::forPlugins() : Catalog::forThemes();
        $needle  = mb_strtolower($query);

        $matches = array_filter($catalog->index(), static function (array $entry) use ($needle): bool {
            $haystack = mb_strtolower(implode(' ', [
                (string) ($entry['slug'] ?? ''),
                (string) ($entry['name'] ?? ''),
                (string) ($entry['short_description'] ?? ''),
                implode(' ', (array) ($entry['tags'] ?? [])),
            ]));

            return str_contains($haystack, $needle);
        });

        if ($matches === []) {
            $this->out("No matches.\n");

            return 0;
        }

        $this->out(sprintf("  %-24s %-10s %s\n", 'SLUG', 'VERSION', 'DESCRIPTION'));
        foreach ($matches as $entry) {
            $this->out(sprintf(
                "  %-24s %-10s %s\n",
                (string) ($entry['slug'] ?? ''),
                (string) ($entry['version'] ?? ($entry['latest_version'] ?? '?')),
                (string) ($entry['short_description'] ?? '')
            ));
        }

        return 0;
    }

    /**
     * Print the catalog entry for one package.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdMarketInfo(array $args): int
    {
        $type = $this->marketType($args);
        if ($type === null) {
            return 2;
        }

        $slug = trim((string) ($args['_'][0] ?? ''));
        if ($slug === '') {
            $this->err("Usage: market:info <slug> [--type=plugin|theme]\n");

            return 2;
        }

        $catalog = $type === 'plugin' ? Catalog::forPlugins() : Catalog::forThemes();
        $detail  = $catalog->detail($slug);
        if ($detail === null) {
            $this->err(sprintf("No such %s in the catalog: %s\n", $type, $slug));

            return 1;
        }

        $this->out(sprintf("%s (%s)\n", (string) ($detail['name'] ?? $slug), $slug));
        if (!empty($detail['short_description'])) {
            $this->out('  ' . $detail['short_description'] . "\n");
        }
        if (!empty($detail['author'])) {
            $this->out('  Author: ' . $detail['author'] . "\n");
        }

        $versions = $catalog->updates()[$slug] ?? ($detail['versions'] ?? []);
        $best     = Compatibility::pickBestVersion($versions);
        if ($best !== null) {
            $this->out(sprintf(
                "  Best compatible version: %s (requires Shopclass %s, PHP %s)\n",
                (string) $best['version'],
                (string) ($best['requires'] ?? 'any'),
                (string) ($best['requires_php'] ?? 'any')
            ));
        } else {
            $this->out("  No published version is compatible with this install.\n");
        }
        $this->out(sprintf("  %d version(s) published.\n", count($versions)));

        return 0;
    }

    /**
     * Install one package from the catalog.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdMarketInstall(array $args): int
    {
        $type = $this->marketType($args);
        if ($type === null) {
            return 2;
        }

        $slug = trim((string) ($args['_'][0] ?? ''));
        if ($slug === '') {
            $this->err("Usage: market:install <slug> [--type=plugin|theme]\n");

            return 2;
        }

        $guard = $this->marketWriteGuard();
        if ($guard !== 0) {
            return $guard;
        }

        $catalog  = $type === 'plugin' ? Catalog::forPlugins() : Catalog::forThemes();
        $versions = $catalog->updates()[$slug] ?? null;
        if ($versions === null) {
            $this->err(sprintf("No such %s in the catalog: %s\n", $type, $slug));

            return 1;
        }

        $target = Compatibility::pickBestVersion($versions);
        if ($target === null) {
            $this->err(sprintf("No version of '%s' is compatible with this Shopclass/PHP install.\n", $slug));

            return 1;
        }

        $this->printInstallPlan($slug, $target);

        $installer = $type === 'plugin' ? Installer::forPlugins() : Installer::forThemes();

        return $this->reportInstallerResult($installer->install($slug, $target));
    }

    /**
     * Update one package, or every installed one, from the catalog.
     *
     * @param array<string, mixed> $args
     *
     * @return int The worst exit code of the packages attempted
     */
    private function cmdMarketUpdate(array $args): int
    {
        $type = $this->marketType($args);
        if ($type === null) {
            return 2;
        }

        $all  = array_key_exists('all', $args);
        $slug = trim((string) ($args['_'][0] ?? ''));
        if (!$all && $slug === '') {
            $this->err("Usage: market:update <slug>|--all [--type=plugin|theme]\n");

            return 2;
        }

        $guard = $this->marketWriteGuard();
        if ($guard !== 0) {
            return $guard;
        }

        $index   = $type === 'plugin' ? PackageIndex::forPlugins() : PackageIndex::forThemes();
        $pending = $index->pendingUpdates();

        $slugs = $all ? array_keys($pending) : [$slug];
        if ($slugs === []) {
            $this->out("Nothing to update.\n");

            return 0;
        }

        $installer = $type === 'plugin' ? Installer::forPlugins() : Installer::forThemes();
        $worst     = 0;
        foreach ($slugs as $s) {
            $target = $pending[$s] ?? null;
            if ($target === null) {
                $this->err(sprintf("'%s' has no pending update.\n", $s));
                $worst = max($worst, 1);
                continue;
            }

            $this->printInstallPlan($s, $target, true);
            $worst = max($worst, $this->reportInstallerResult($installer->update($s, $target)));
        }

        return $worst;
    }

    /**
     * Run the environment and health checks.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 1 when any check failed
     */
    private function cmdDoctor(array $args): int
    {
        $worst = 'ok';
        $check = function (string $level, string $label, string $detail = '') use (&$worst): void {
            $rank  = ['ok' => 0, 'warn' => 1, 'fail' => 2];
            $mark  = ['ok' => '[ OK ]', 'warn' => '[WARN]', 'fail' => '[FAIL]'];
            if ($rank[$level] > $rank[$worst]) {
                $worst = $level;
            }
            $line = sprintf('%s %s', $mark[$level], $label);
            if ($detail !== '') {
                $line .= ' — ' . $detail;
            }
            $this->out($line . "\n");
        };

        if (version_compare(PHP_VERSION, SystemChecks::PHP_FLOOR, '>=')) {
            $check('ok', 'PHP version', PHP_VERSION);
        } else {
            $check('fail', 'PHP version', PHP_VERSION . ' — too old, PHP ' . SystemChecks::PHP_FLOOR . '+ required');
        }

        // Required extensions.
        foreach (SystemChecks::EXTENSIONS as $ext) {
            extension_loaded($ext)
                ? $check('ok', 'Extension ' . $ext, 'installed')
                : $check('fail', 'Extension ' . $ext, 'missing');
        }

        // Image processing — Imagick preferred, GD acceptable.
        if (extension_loaded('imagick') || extension_loaded('gd')) {
            $check('ok', 'Image processing', extension_loaded('imagick') ? 'imagick' : 'gd');
        } else {
            $check('fail', 'Image processing', 'neither imagick nor gd is available');
        }

        // Database connectivity.
        try {
            $check('ok', 'Database', 'connected, server ' . Connection::getInstance()->serverInfo());
        } catch (\Throwable $e) {
            $check('fail', 'Database', $e->getMessage());
        }

        // Strict SQL mode — new installs run it; an upgraded one can opt in once `db:doctor --strict` says ready.
        $strict = \mindstellar\database\StrictModeReadiness::report(DB_TABLE_PREFIX, time());
        $on     = defined('OSC_DB_STRICT_MODE') && OSC_DB_STRICT_MODE;
        if ($strict['error'] !== '') {
            $check('warn', 'Strict SQL mode', ($on ? 'on' : 'off') . '; could not check: ' . $strict['error']);
        } elseif (\mindstellar\database\StrictModeReadiness::ready($strict)) {
            $check('ok', 'Strict SQL mode', $on ? 'on' : "off; the site is ready. Add define('OSC_DB_STRICT_MODE', true);"
                . ' to config.php, then test your plugins');
        } else {
            $check('warn', 'Strict SQL mode', ($on ? 'on' : 'off') . '; not ready. Run db:doctor --strict for the list');
        }

        // Base URL resolution — CLI cannot fall back to the Host header.
        defined('WEB_PATH') && WEB_PATH
            ? $check('ok', 'WEB_PATH', (string) WEB_PATH)
            : $check('fail', 'WEB_PATH', 'undefined — set it in config.php or the environment');

        // Uploads directory must be writable for image/attachment handling.
        $uploads = osc_uploads_path();
        @is_writable($uploads)
            ? $check('ok', 'Uploads writable', $uploads)
            : $check('fail', 'Uploads writable', $uploads . ' is not writable');

        // Cron freshness — the daily schedule should have run within ~25h.
        $cronLast = osc_cron_last_run();
        if ($cronLast === 0) {
            $check('warn', 'Cron', 'no run recorded yet');
        } elseif ((time() - $cronLast) > SystemChecks::CRON_MAX_AGE) {
            $check('warn', 'Cron', 'last run ' . date('Y-m-d H:i', $cronLast) . ' — not firing regularly?');
        } else {
            $check('ok', 'Cron', 'last run ' . date('Y-m-d H:i', $cronLast));
        }

        // Job queue: jobs that stopped retrying, and work left waiting.
        $jobs     = \mindstellar\job\JobQueue::getInstance()->stats();
        $dueSince = $jobs['due_since'] !== null ? strtotime((string) $jobs['due_since']) : false;
        if ($jobs['error'] > 0) {
            $check('warn', 'Job queue', $jobs['error'] . ' job(s) stopped retrying; run jobs:status');
        } elseif ($dueSince !== false && time() - $dueSince > 3600) {
            $check('warn', 'Job queue', $jobs['due'] . ' due, the oldest since ' . date('Y-m-d H:i', $dueSince) . '; is cron running?');
        } else {
            $check('ok', 'Job queue', $jobs['pending'] . ' waiting');
        }

        // Object cache backend.
        $driver = defined('OSC_CACHE') ? (string) OSC_CACHE : 'default';
        $driver === 'default'
            ? $check('warn', 'Object cache', 'per-request only (no persistent backend)')
            : $check('ok', 'Object cache', $driver . ((string) \mindstellar\base\Cache::keyPrefix() !== '' ? ', key prefix ' . \mindstellar\base\Cache::keyPrefix() : ''));

        // Apache hides the Authorization header from PHP unless .htaccess passes it on.
        $htaccess = osc_base_path() . '.htaccess';
        if (osc_rewrite_enabled() && is_file($htaccess)) {
            \mindstellar\routing\ServerRules::passesAuthorization($htaccess)
                ? $check('ok', 'API Authorization header', '.htaccess passes it to PHP')
                : $check('warn', 'API Authorization header', '.htaccess does not pass it to PHP; add after RewriteEngine On: ' . \mindstellar\routing\ServerRules::AUTHORIZATION);
        }

        // /api/ is the REST API's, so a page or category slugged api cannot be reached.
        try {
            $reserved = \mindstellar\routing\ReservedSlugs::conflicts();
            $taken    = array_merge($reserved['pages'], $reserved['categories']);
            $taken === []
                ? $check('ok', 'Reserved slugs', 'no page or category uses /api/')
                : $check('warn', 'Reserved slugs', 'rename these, /api/ belongs to the API: ' . implode(', ', $taken));
        } catch (\Throwable $e) {
            $check('warn', 'Reserved slugs', 'could not check: ' . $e->getMessage());
        }

        $this->out(sprintf("\nShopclass %s — %s\n", BuildInfo::label((string) osc_version()), strtoupper($worst) === 'OK' ? 'healthy' : 'issues found'));

        return $worst === 'fail' ? 1 : 0;
    }

    /**
     * Print the installed Shopclass version.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdVersion(array $args): int
    {
        $this->out(BuildInfo::label((string) osc_version()) . "\n");

        return 0;
    }

    /**
     * Print the command list.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdHelp(array $args): int
    {
        $this->out("Shopclass CLI\n\n");
        $this->out("Usage: php oc-cli.php <command> [options]\n\n");
        $this->out("Commands:\n");
        foreach ($this->commands as $name => [, $summary]) {
            $this->out(sprintf("  %-20s %s\n", $name, $summary));
        }
        if ($this->added !== array()) {
            $this->out("\nAdded by plugins:\n");
            foreach ($this->added as $name => $spec) {
                $this->out(sprintf("  %-20s %s\n", $name, $spec['summary']));
            }
        }

        return 0;
    }

    /**
     * Compare the installed location data against the published catalog.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 0 on success
     */
    private function cmdLocationStatus(array $args): int
    {
        $catalog = new \mindstellar\location\LocationCatalog();
        $rows    = $catalog->status(array_key_exists('refresh', $args));
        if ($rows === array()) {
            $this->err("Could not read the location catalog.\n");

            return 1;
        }

        $installed = array_values(array_filter($rows, static function ($row) {
            return $row['installed'];
        }));

        $this->out(sprintf("%d countries in the catalog, %d installed here.\n\n", count($rows), count($installed)));
        if ($installed === array()) {
            $this->out("Install one with: location:update --country=<ISO2>\n");

            return 0;
        }

        $stale = 0;
        foreach ($installed as $row) {
            $state = $row['current'] ? 'current' : 'update available';
            $stale += $row['current'] ? 0 : 1;
            $this->out(sprintf("  %-4s %-34s %-16s %7d cities\n", $row['code'], $row['name'], $state, $row['rows']));
        }
        if ($stale > 0) {
            $this->out(sprintf(
                "\n%d with an update available. Preview one with:"
                . "\n  location:update --country=<ISO2> --dry-run\n",
                $stale
            ));
        }

        return 0;
    }

    /**
     * Install or update the location data for one country, or for every stale one.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 1 when any country failed
     */
    private function cmdLocationUpdate(array $args): int
    {
        $all     = array_key_exists('all', $args);
        $country = isset($args['country']) && is_string($args['country']) ? strtoupper($args['country']) : '';
        if (!$all && $country === '') {
            $this->err("Usage: location:update (--country=IN | --all) [--dry-run]\n");

            return 2;
        }

        $dryRun  = array_key_exists('dry-run', $args);
        $catalog = new \mindstellar\location\LocationCatalog();
        $rows    = $catalog->status();
        if ($rows === array()) {
            $this->err("Could not read the location catalog.\n");

            return 1;
        }

        // --all means every country already installed here, never all 250 in the catalog:
        // this command updates what a site has, it does not decide what it should have.
        $targets = array();
        foreach ($rows as $row) {
            if ($all ? $row['installed'] : $row['code'] === $country) {
                $targets[] = $row;
            }
        }
        if ($targets === array()) {
            $this->err($all
                ? "No countries are installed yet.\n"
                : sprintf("The catalog has no country '%s'.\n", $country));

            return 1;
        }

        if ($dryRun) {
            $this->out("Dry run: every change is computed and then rolled back.\n\n");
        }

        $failed = 0;
        foreach ($targets as $row) {
            $this->out(sprintf("%s (%s)\n", $row['name'], $row['code']));
            $report = (new \mindstellar\location\LocationImporter($dryRun))->importCountry($catalog, $row);
            if (isset($report['error'])) {
                $this->err(sprintf("  %s\n", $report['error']));
                $failed++;
                continue;
            }

            $this->out('  regions  ' . $this->locationCounts($report['regions']) . "\n");
            $this->out('  cities   ' . $this->locationCounts($report['cities']) . "\n");
            foreach (array_slice($report['renames'], 0, 10) as $rename) {
                $this->out(sprintf("  renamed  %-6s %s -> %s\n", $rename['type'], $rename['from'], $rename['to']));
            }
            if (count($report['renames']) > 10) {
                $this->out(sprintf("  ... and %d more renames\n", count($report['renames']) - 10));
            }
            if ($report['regions']['kept_stale'] > 0 || $report['cities']['kept_stale'] > 0) {
                $this->out(sprintf(
                    "  kept live though dropped upstream (they hold listings): %d region(s), %d cities\n",
                    $report['regions']['kept_stale'],
                    $report['cities']['kept_stale']
                ));
            }

            if (!$dryRun && $row['sha'] !== '') {
                $catalog->markInstalled($row['code'], $row['sha']);
            }
            if (!$dryRun) {
                $names = (new \mindstellar\location\LocationNamesRun($catalog))->afterImport(array($row['code']));
                if (array_sum($names) > 0) {
                    $this->out('  names    ' . $this->nameCounts($names) . "\n");
                }
            }
        }

        if ($dryRun) {
            $this->out("\nNothing was written. Re-run without --dry-run to apply.\n");
        }

        return $failed > 0 ? 1 : 0;
    }

    /**
     * Fill the place names of one language from the catalog, for every installed country or one.
     *
     * @param array<string, mixed> $args
     *
     * @return int Exit code; 1 when any country failed
     */
    private function cmdLocationNames(array $args): int
    {
        $locale = isset($args['locale']) && is_string($args['locale']) ? $args['locale'] : '';
        if ($locale === '') {
            $this->err("Usage: location:names --locale=el_GR [--country=GR] [--dry-run]\n");

            return 2;
        }
        if (!in_array($locale, \OSCLocale::getInstance()->listAllCodes(), true)) {
            $this->err(sprintf("The language '%s' is not installed.\n", $locale));

            return 1;
        }
        $catalog = new \mindstellar\location\LocationCatalog();
        if ($catalog->namesLanguage($locale) === null) {
            $this->err(sprintf("The catalog has no place names for '%s'.\n", $locale));

            return 1;
        }
        $country   = isset($args['country']) && is_string($args['country']) ? strtoupper($args['country']) : '';
        $installed = array_map('strtoupper', array_keys((new \mindstellar\location\LocationQuery())->countriesWithRegions()));
        $codes     = $country === '' ? $installed : array_intersect($installed, array($country));
        if ($codes === array()) {
            $this->err($country === '' ? "No countries are installed yet.\n" : sprintf("The country '%s' is not installed.\n", $country));

            return 1;
        }
        $dryRun = array_key_exists('dry-run', $args);
        $run    = new \mindstellar\location\LocationNamesRun($catalog, $dryRun);
        $result = $run->step($run->start(array($locale), $codes));
        $this->out(sprintf("%s: %s\n", $locale, $this->nameCounts($result['report'])));
        if ($result['failed'] !== array()) {
            $this->err(sprintf("Could not be read: %s\n", implode(', ', $result['failed'])));
        }
        if ($dryRun) {
            $this->out("Nothing was written. Re-run without --dry-run to apply.\n");
        }

        return $result['failed'] === array() ? 0 : 1;
    }

    /**
     * @param array<string, int> $counts see LocationNameImporter::EMPTY_REPORT
     */
    private function nameCounts(array $counts): string
    {
        $message = sprintf(
            '%d filled, %d corrected, %d already set, %d skipped (same name twice in a region), %d not matched',
            $counts['filled'],
            $counts['updated'],
            $counts['already'],
            $counts['clash'],
            $counts['unmatched']
        );

        return ($counts['changed'] ?? 0) > 0 ? $message . ' ' . sprintf('catalog spelling changed for %d of your edits', $counts['changed']) : $message;
    }

    /**
     * Summarise a location import's row counts as one line.
     *
     * @param array<string, int> $counts
     *
     * @return string 'no changes' when every count is zero
     */
    private function locationCounts(array $counts): string
    {
        $parts = array();
        foreach ($counts as $label => $value) {
            if ($value > 0) {
                $parts[] = $value . ' ' . str_replace('_', ' ', $label);
            }
        }

        return $parts === array() ? 'no changes' : implode(', ', $parts);
    }

    /**
     * Write to standard output.
     *
     * @param string $text
     */
    private function out(string $text): void
    {
        fwrite(STDOUT, $text);
    }

    /**
     * Write to standard error.
     *
     * @param string $text
     */
    private function err(string $text): void
    {
        fwrite(STDERR, $text);
    }
}
