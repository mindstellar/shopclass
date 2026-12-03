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
 * OSC_CACHE_PREFIX, or 'prefix' in $_cache_config, starts every key core puts in the cache server.
 * With OSC_TEST_REDIS set it also signs in as a user limited to one prefix, as Cloudways sets up.
 */

define('ABS_PATH', dirname(__DIR__) . '/');
define('WEB_PATH', 'http://prefix.example/');

require ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/lib/harness.php';

use mindstellar\base\Cache;
use mindstellar\cache\RedisCache;
use mindstellar\cache\RedisClient;
use mindstellar\cache\RespClient;

if (!function_exists('__')) {
    function __($text)
    {
        return $text;
    }
}

/** Records every command and answers each the way a server would for an empty store. */
final class RecordingClient implements RedisClient
{
    /** @var list<list<string>> */
    public array $sent = array();

    public function command(string ...$args): mixed
    {
        $this->sent[] = $args;

        return match ($args[0]) {
            'SET', 'RENAME' => true,
            'INCRBY', 'HINCRBY', 'DEL', 'EXPIRE', 'LPUSH' => 1,
            'MGET' => array_fill(0, count($args) - 1, null),
            'HGETALL' => array('7', '1'),
            'SCAN' => array('0', array()),
            'BLPOP' => array('k', '1'),
            default => null,
        };
    }

    /** The key arguments of every command sent. */
    public function keys(): array
    {
        $keys = array();
        foreach ($this->sent as $args) {
            $keys = array_merge($keys, match ($args[0]) {
                'MGET', 'DEL' => array_slice($args, 1),
                'RENAME' => array($args[1], $args[2]),
                'SCAN' => array($args[array_search('MATCH', $args, true) + 1]),
                'INFO', 'PING' => array(),
                default => array($args[1]),
            });
        }

        return $keys;
    }
}

/** Run every RedisCache call that touches a key, through $client. */
$exercise = static function (RecordingClient $client): RedisCache {
    $cache  = new RedisCache($client);
    $waiter = new ReflectionProperty($cache, 'waiter');
    if (PHP_VERSION_ID < 80100) {
        $waiter->setAccessible(true);
    }
    $waiter->setValue($cache, $client);
    $cache->set('row', 1);
    $cache->add('lock', 1);
    $cache->get('miss');
    $cache->getMany(array('a', 'b'));
    $cache->get(Cache::SHARED . 'gen');
    $cache->increment('n');
    $cache->delete('row');
    $cache->signal('jobs');
    $cache->waitSignal('jobs', 1);
    $cache->counter('views', 1, 30);
    $cache->counters(array('views'));
    $cache->hashAdd('buf', '7', 1, 30);
    $cache->hashRead('buf');
    $cache->hashDelete('buf', array('7'));
    $cache->hashTake('buf');
    $cache->flush();

    return $cache;
};

/** What a fresh PHP prints for $code, after $setup, with the vendor autoloader and WEB_PATH. */
$probe = static function (string $setup, string $code, array $env = array(), bool $webPath = true): string {
    $vars = array('OSC_IGNORE_CONFIG_FILE=1');
    foreach ($env as $k => $v) {
        $vars[] = $k . '=' . escapeshellarg($v);
    }
    $php = 'define("ABS_PATH", ' . var_export(ABS_PATH, true) . ');' . ($webPath ? ' define("WEB_PATH", "http://prefix.example/");' : '')
        . $setup . ' require ABS_PATH . "oc-includes/vendor/autoload.php";'
        . ' function __($t) { return $t; } ' . $code;

    return trim((string) shell_exec('env -u OSC_CACHE_PREFIX ' . implode(' ', $vars) . ' '
        . escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -d log_errors=0 -r ' . escapeshellarg($php) . ' 2>/dev/null'));
};

harness_section('which prefixes are refused');

foreach (array('app1:', 'a', 'Cw_123-abc.', '{tag}', str_repeat('p', Cache::PREFIX_MAX)) as $good) {
    check('"' . $good . '" is a prefix', Cache::validPrefix($good));
}
$bad = array('empty' => '', 'a space' => 'a b', 'a line break' => "a\nb", 'a tab' => "a\tb", 'too long' => str_repeat('p', Cache::PREFIX_MAX + 1),
    'a glob star' => 'app*', 'a question mark' => 'app?', 'a bracket' => 'app[1]', 'a backslash' => 'app\\', 'not ASCII' => 'appé');
foreach ($bad as $what => $value) {
    check('a prefix with ' . $what . ' is refused', !Cache::validPrefix($value));
}

harness_section('with no prefix the keys are what they always were');

$GLOBALS['_cache_config'] = array(array('default_host' => '127.0.0.1', 'default_port' => 6379));
$plain                    = new RecordingClient();
$cache                    = $exercise($plain);
$root                     = 'osc_' . substr(md5(WEB_PATH), 0, 12) . '_';
pin('the site part is osc_ and the address hash', $root, $cache->site_root);
pin('the key prefix adds the release hash', $root . substr(md5(''), 0, 6) . '_', $cache->site_prefix);
check('every key starts with osc_', array_filter($plain->keys(), static fn ($k) => !str_starts_with($k, 'osc_')) === array());
pin('Cache::keyPrefix() is empty', '', Cache::keyPrefix());

harness_section('a prefix in $_cache_config starts every Redis key');

$GLOBALS['_cache_config'][0]['prefix'] = 'cw42:';
$client                                = new RecordingClient();
$cache                                 = $exercise($client);
$keys                                  = $client->keys();
check('commands were sent', count($keys) > 20);
pin('no key is outside the prefix', array(), array_values(array_filter($keys, static fn ($k) => !str_starts_with($k, 'cw42:'))));
pin('and each is the old key with the prefix in front', array_values(array_map(static fn ($k) => 'cw42:' . $k, array_filter($plain->keys(), static fn ($k) => !str_contains($k, ':taking:')))),
    array_values(array_filter($keys, static fn ($k) => !str_contains($k, ':taking:'))));
pin('the flush matches only keys under the prefix', 'cw42:' . $root . '*', $client->keys()[count($keys) - 1]);
pin('the site part starts with it', 'cw42:' . $root, $cache->site_root);

harness_section('every driver uses it');

$key = new ReflectionMethod(Cache::class, '_key');
if (PHP_VERSION_ID < 80100) {
    $key->setAccessible(true);
}
$drivers = array('apcu' => \mindstellar\cache\ApcuCache::class);
if (class_exists('Memcached')) {
    $GLOBALS['_cache_config'][0]['default_weight'] = 1;
    $drivers['memcached'] = \mindstellar\cache\MemcachedCache::class;
} else {
    echo "  (memcached is not loaded: its driver was not checked)\n";
}
foreach ($drivers as $name => $class) {
    $driver = new $class();
    check($name . ': a site key starts with the prefix', str_starts_with($key->invoke($driver, 'row'), 'cw42:osc_'));
    check($name . ': a shared key does too', str_starts_with($key->invoke($driver, Cache::SHARED . 'gen'), 'cw42:osc_'));
    check($name . ': and so does what a flush clears', str_starts_with($driver->site_root, 'cw42:osc_'));
}

harness_section('OSC_CACHE_PREFIX');

$roots = 'echo (new mindstellar\cache\RedisCache(new class implements mindstellar\cache\RedisClient { public function command(string ...$a): mixed { return null; } }))->site_root;';
pin('the constant wins over $_cache_config', 'const:' . $root,
    $probe('define("OSC_CACHE_PREFIX", "const:"); $GLOBALS["_cache_config"] = [["prefix" => "cfg:"]];', $roots));
pin('it is read from the environment', 'env:',
    $probe('', 'require ABS_PATH . "oc-includes/osclass/config-loader.php"; echo defined("OSC_CACHE_PREFIX") ? OSC_CACHE_PREFIX : "unset";', array('OSC_CACHE_PREFIX' => 'env:')));
pin('and stays unset when the environment has none', 'unset',
    $probe('', 'require ABS_PATH . "oc-includes/osclass/config-loader.php"; echo defined("OSC_CACHE_PREFIX") ? OSC_CACHE_PREFIX : "unset";'));

$dir    = sys_get_temp_dir() . '/osc-prefix-' . bin2hex(random_bytes(4));
mkdir($dir);
$withConfig = static function (string $config, array $env = array()) use ($probe, $dir): string {
    file_put_contents($dir . '/config.php', "<?php\n" . $config);

    return $probe('', 'require ABS_PATH . "oc-includes/osclass/config-loader.php"; echo mindstellar\base\Cache::keyPrefix();',
        $env + array('OSC_IGNORE_CONFIG_FILE' => '0', 'OSC_CONFIG_FILE' => $dir . '/config.php'));
};
pin('config.php alone sets it with define()', 'site:', $withConfig('define("OSC_CACHE_PREFIX", "site:");'));
pin('or with prefix in $_cache_config', 'cfg:', $withConfig('$_cache_config = [["default_host" => "127.0.0.1", "default_port" => 6379, "prefix" => "cfg:"]];'));
pin('config.php wins over the environment', 'site:', $withConfig('define("OSC_CACHE_PREFIX", "site:");', array('OSC_CACHE_PREFIX' => 'env:')));
pin('the environment wins over prefix in $_cache_config', 'env:',
    $withConfig('$_cache_config = [["default_host" => "127.0.0.1", "default_port" => 6379, "prefix" => "cfg:"]];', array('OSC_CACHE_PREFIX' => 'env:')));
pin('with OSC_IGNORE_CONFIG_FILE only the environment counts', 'env:',
    $withConfig('define("OSC_CACHE_PREFIX", "site:");', array('OSC_CACHE_PREFIX' => 'env:', 'OSC_IGNORE_CONFIG_FILE' => '1')));
unlink($dir . '/config.php');
rmdir($dir);

$shared  = 'require ABS_PATH . "oc-includes/osclass/config-loader.php"; $c = new mindstellar\cache\RedisCache(new class implements mindstellar\cache\RedisClient { public function command(string ...$a): mixed { return null; } });'
    . ' $k = new ReflectionProperty($c, "shared_prefix"); if (PHP_VERSION_ID < 80100) { $k->setAccessible(true); } echo $k->getValue($c);';
$db      = array('DB_NAME' => 'shop', 'DB_HOST' => 'db', 'DB_USER' => 'u', 'OSC_CACHE_PREFIX' => 'env:');
$web     = $probe('', $shared, $db + array('WEB_PATH' => 'https://shop.example/'), false);
$cli     = $probe('', $shared, $db + array('WEB_PATH' => 'https://shop.example/', 'OSC_CLI_URL' => 'http://localhost/'), false);
check('web and the command line share the prefixed database keys', str_starts_with($web, 'env:osc_'));
pin('the command line reads the same keys as the web', $web, $cli);

$driver = 'echo get_class(mindstellar\cache\CacheManager::getInstance());';
pin('a valid prefix keeps the Redis driver', 'mindstellar\cache\RedisCache',
    $probe('define("OSC_CACHE", "redis"); define("OSC_CACHE_PREFIX", "ok:");', $driver));
pin('an invalid constant falls back to the in-request cache', 'mindstellar\cache\MemoryCache',
    $probe('define("OSC_CACHE", "redis"); define("OSC_CACHE_PREFIX", "bad prefix");', $driver));
pin('so does an invalid $_cache_config prefix', 'mindstellar\cache\MemoryCache',
    $probe('define("OSC_CACHE", "redis"); $GLOBALS["_cache_config"] = [["prefix" => "x*"]];', $driver));
pin('and a prefix that is not a string', 'mindstellar\cache\MemoryCache',
    $probe('define("OSC_CACHE", "redis"); $GLOBALS["_cache_config"] = [["prefix" => ["a"]]];', $driver));

$log = trim((string) shell_exec('env -u OSC_CACHE_PREFIX OSC_IGNORE_CONFIG_FILE=1 ' . escapeshellarg(PHP_BINARY)
    . ' -d display_errors=0 -d log_errors=1 -d error_log=/dev/stdout -r ' . escapeshellarg('define("ABS_PATH", ' . var_export(ABS_PATH, true) . ');'
    . ' require ABS_PATH . "oc-includes/vendor/autoload.php"; define("OSC_CACHE", "redis"); define("OSC_CACHE_PREFIX", "bad prefix");'
    . ' mindstellar\\cache\\CacheManager::getInstance();')));
check('an invalid prefix writes one line to the error log', substr_count($log, 'OSC_CACHE_PREFIX') === 1 && str_contains($log, 'not valid'));

$server = getenv('OSC_TEST_REDIS');
if (!$server) {
    echo "  (no OSC_TEST_REDIS server: the server checks were not run)\n";
    exit(harness_result());
}

harness_section('a server user limited to one prefix');

[$host, $port] = explode(':', $server) + array(1 => '6379');
$admin         = new RespClient(array('host' => $host, 'port' => (int) $port));
$user          = 'osc_prefix_test_' . bin2hex(random_bytes(4));
$secret        = bin2hex(random_bytes(12));
$prefix        = 'acl' . bin2hex(random_bytes(3)) . ':';
$admin->command('ACL', 'SETUSER', $user, 'on', '>' . $secret, 'resetkeys', '~' . $prefix . '*', 'resetchannels', '+@all');
$server = array('default_host' => $host, 'default_port' => (int) $port, 'username' => $user, 'password' => $secret);

try {
    try {
        (new RespClient(array('host' => $host, 'port' => (int) $port, 'username' => $user, 'password' => $secret)))->command('SET', 'osc_plain', '1');
        $refused = '';
    } catch (UnexpectedValueException $e) {
        $refused = $e->getMessage();
    }
    check('the user may not write a key outside its prefix', str_contains($refused, 'NOPERM'));

    $GLOBALS['_cache_config'] = array($server);
    $without                  = new RedisCache();
    pin('without the prefix a set fails', false, $without->set('row', 'v'));

    $GLOBALS['_cache_config'] = array($server + array('prefix' => $prefix));
    $with                     = new RedisCache();
    check('with it a set works', $with->set('row', 'v', 30));
    pin('and a later request reads it back', 'v', (new RedisCache())->get('row'));
    pin('a counter counts', 2, $with->counter('views', 2, 30));
    $with->hashAdd('buf', '7', 1, 30);
    pin('a hash hands its counts over', array('7' => 1), (new RedisCache())->hashTake('buf'));
    $with->signal('jobs');
    pin('a waiting worker gets a signal', true, (new RedisCache())->waitSignal('jobs', 1));
    check('the keys are under the prefix', $admin->command('KEYS', $prefix . '*') !== array());
    $admin->command('SET', 'osc_neighbour', 'theirs');
    check('flush works', $with->flush());
    pin('and empties the prefix', array(), $admin->command('KEYS', $prefix . '*'));
    pin('but leaves other keys alone', 'theirs', $admin->command('GET', 'osc_neighbour'));
} finally {
    $admin->command('DEL', 'osc_neighbour', 'osc_plain');
    $left = $admin->command('KEYS', $prefix . '*');
    if (is_array($left) && $left !== array()) {
        $admin->command('DEL', ...$left);
    }
    $admin->command('ACL', 'DELUSER', $user);
}
pin('the test user is gone', null, $admin->command('ACL', 'GETUSER', $user));

exit(harness_result());
