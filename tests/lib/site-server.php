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
 * The test's own site served by PHP's built-in server on a free port, on the test's database and
 * signing secret, so a test sends real requests through index.php and reads status and headers.
 * $setup runs in each request after oc-load.php and before index.php, to register test gateways
 * and stand-ins. Mails the site sends land in test_site_mails(), and $GLOBALS['testSiteBase'] is
 * its address. Load after api_admin_boot() and harness.php.
 */

/**
 * Start the server. When it does not come up the test fails with the server log and stops, so
 * the checks that need it can never pass by being skipped.
 *
 * @param string $setup a PHP file each request includes before index.php, '' for none
 *
 * @return Closure(string $path, array<string,mixed> $post = [], array<string,string> $headers = []): array{status:int, headers:array<string,string>, body:string}
 */
function test_site_server(string $setup = ''): Closure
{
    test_note_mode();
    $dir = test_temp_dir('site-server');
    $root = rtrim(ABS_PATH, '/');
    $probe = @stream_socket_server('tcp://127.0.0.1:0');
    if ($probe === false) {
        check('the local server started', false, 'no free port');
        exit(harness_result());
    }
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $GLOBALS['testSiteMails'] = $dir . 'mails.jsonl';
    file_put_contents($dir . 'router.php', '<?php
$path = (string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
if ($path !== "/" && $path !== "/index.php" && is_file(' . var_export($root, true) . ' . $path)) {
    return false;
}
define("ABS_PATH", ' . var_export(ABS_PATH, true) . ');
define("OSC_CSRF_SECRET", ' . var_export(OSC_CSRF_SECRET, true) . ');
if (isset($_SERVER["HTTP_X_TEST_IP"])) {
    $_SERVER["REMOTE_ADDR"] = $_SERVER["HTTP_X_TEST_IP"];
}
$_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = "/index.php";
$_SERVER["SCRIPT_FILENAME"] = ' . var_export($root . '/index.php', true) . ';
chdir(' . var_export($root, true) . ');
require_once ' . var_export($root . '/oc-load.php', true) . ';
require_once ' . var_export(__DIR__ . '/mail-recorder.php', true) . ';
test_record_mail();
// Registered from a shutdown function, so it runs after the jobs the request left for its end.
register_shutdown_function(static function (): void {
    register_shutdown_function(static function (): void {
        foreach (TestMailer::$sent as $mail) {
            file_put_contents(' . var_export($dir . 'mails.jsonl', true) . ', json_encode($mail) . "\n", FILE_APPEND);
        }
    });
});
' . ($setup === '' ? '' : 'require ' . var_export($setup, true) . ';') . '
require ' . var_export($root . '/index.php', true) . ';
');
    $base   = 'http://127.0.0.1:' . $port;
    $GLOBALS['testSiteBase'] = $base;
    $server = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $dir . 'server.log', '-d', 'opcache.jit=disable', '-d', 'sendmail_path=/bin/true', '-S', '127.0.0.1:' . $port, '-t', $root, $dir . 'router.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $dir . 'server.log', 'a'], 2 => ['file', $dir . 'server.log', 'a']],
        $pipes,
        $root,
        [
            'PATH'                   => (string) getenv('PATH'),
            'OSC_IGNORE_CONFIG_FILE' => '1',
            'DB_HOST'                => DB_HOST,
            'DB_PORT'                => (string) ini_get('mysqli.default_port'),
            'DB_NAME'                => DB_NAME,
            'DB_USER'                => DB_USER,
            'DB_PASSWORD'            => DB_PASSWORD,
            'DB_TABLE_PREFIX'        => DB_TABLE_PREFIX,
            'WEB_PATH'               => $base . '/',
            'REL_WEB_URL'            => '/',
        ]
    );
    register_shutdown_function(static function () use ($server): void {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
    });
    // Up to 15 s, as a busy runner with parallel jobs can be slow to start PHP.
    for ($i = 0; $i < 500; $i++) {
        usleep(30000);
        $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
        if ($sock !== false) {
            fclose($sock);

            return static function (string $path, array $post = [], array $headers = []) use ($base): array {
                $lines = [];
                foreach ($headers as $name => $value) {
                    $lines[] = $name . ': ' . $value;
                }
                $ch = curl_init($base . $path);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HEADER         => true,
                    CURLOPT_HTTPHEADER     => $lines,
                    CURLOPT_TIMEOUT        => 30,
                ] + ($post === [] ? [] : [CURLOPT_POSTFIELDS => http_build_query($post)]));
                $raw  = (string) curl_exec($ch);
                $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
                $got  = ['status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), 'headers' => [], 'body' => substr($raw, $size)];
                curl_close($ch);
                foreach (explode("\r\n", substr($raw, 0, $size)) as $line) {
                    if (str_contains($line, ':')) {
                        [$name, $value] = explode(':', $line, 2);
                        $got['headers'][strtolower(trim($name))] = trim($value);
                    }
                }

                return $got;
            };
        }
    }
    check('the local server started', false, implode("\n", array_slice(file($dir . 'server.log') ?: [], -20)));
    exit(harness_result());
}

/**
 * The mails the served site sent so far, oldest first.
 *
 * @return list<array{to:string, subject:string, body:string, text:string}>
 */
function test_site_mails(): array
{
    $file = (string) ($GLOBALS['testSiteMails'] ?? '');
    $rows = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

    return array_values(array_map(static fn (string $row): array => (array) json_decode($row, true), $rows ?: []));
}

/**
 * Forget the mails sent so far.
 */
function test_site_mails_clear(): void
{
    @unlink((string) ($GLOBALS['testSiteMails'] ?? ''));
}
