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
 * Pins OSC_TRUSTED_PROXIES: forwarding headers are read only from a listed REMOTE_ADDR, the
 * client is the rightmost unlisted X-Forwarded-For address, CF-Connecting-IP only from a listed
 * Cloudflare address, and forged, malformed and IPv6 values. Also pins Utils::getClientIp(),
 * AddressBucket::ofRequest() and the proxy warning reading through the setting.
 *
 * DB-free. Usage:  php tests/unit/core/trusted-proxies.php
 */

define('ABS_PATH', dirname(__DIR__, 3) . '/');
define('OSC_TRUSTED_PROXIES', 'cloudflare, 10.0.0.0/8 2001:db8:f::/48, bad-entry, 999.1.1.1');

require_once ABS_PATH . 'oc-includes/vendor/autoload.php';
require_once __DIR__ . '/../../lib/harness.php';

use mindstellar\security\AddressBucket;
use mindstellar\security\ProxyIpMismatch;
use mindstellar\security\TrustedProxies;
use mindstellar\utility\Utils;

$log = (string) tempnam(sys_get_temp_dir(), 'osctrust_');
ini_set('error_log', $log);
register_shutdown_function(static function () use ($log): void {
    @unlink($log);
});

$lb = new TrustedProxies(TrustedProxies::parse('10.0.0.0/8, 2001:db8:f::/48'));
$cf = new TrustedProxies(TrustedProxies::parse('Cloudflare'));

harness_section('the list');

check('"cloudflare" is read as Cloudflare\'s ranges', $cf->trusts('104.16.1.1') && $cf->trusts('2606:4700::1'));
check('...and nothing else', !$cf->trusts('10.0.0.1') && !$cf->trusts('8.8.8.8'));
check('a listed IPv4 range', $lb->trusts('10.9.8.7'));
check('a listed IPv6 range', $lb->trusts('2001:db8:f:1::5'));
check('...its neighbour is not', !$lb->trusts('2001:db8:10::5'));
check('an IPv4 address written as IPv6 is matched as IPv4', $lb->trusts('::ffff:10.1.2.3'));
check('garbage is not trusted', !$lb->trusts('') && !$lb->trusts('10.0.0.1, 1.2.3.4') && !$lb->trusts('not-an-ip'));
pin('bad entries are left out', array('10.0.0.0/8'), TrustedProxies::parse('10.0.0.0/8, host.example, 10.0.0.0/33, 1.2.3'));

harness_section('spoofing from an untrusted address');

pin('X-Forwarded-For from an unlisted REMOTE_ADDR is ignored', '203.0.113.9', $lb->clientIp('203.0.113.9', '198.51.100.7', ''));
pin('CF-Connecting-IP from an unlisted REMOTE_ADDR is ignored', '203.0.113.9', $lb->clientIp('203.0.113.9', '', '198.51.100.7'));
pin('...even when it claims a listed address', '203.0.113.9', $lb->clientIp('203.0.113.9', '10.0.0.1', ''));
pin('CF-Connecting-IP from a listed address that is not Cloudflare is ignored', '10.0.0.5', $lb->clientIp('10.0.0.5', '', '198.51.100.7'));
pin('CF-Connecting-IP from a Cloudflare address that is not listed is ignored', '104.16.1.1', $lb->clientIp('104.16.1.1', '', '198.51.100.7'));

harness_section('X-Forwarded-For from a listed proxy');

pin('one hop', '198.51.100.7', $lb->clientIp('10.0.0.5', '198.51.100.7', ''));
pin('forged entries on the left are passed over', '198.51.100.7', $lb->clientIp('10.0.0.5', '1.1.1.1, 6.6.6.6,198.51.100.7', ''));
pin('listed hops on the right are walked past', '198.51.100.7', $lb->clientIp('10.0.0.5', '9.9.9.9, 198.51.100.7, 10.0.0.9, 10.2.0.1', ''));
pin('a forged listed address on the left does not hide the client', '198.51.100.7', $lb->clientIp('10.0.0.5', '10.0.0.1, 198.51.100.7', ''));
pin('every hop listed: the leftmost is the client', '10.0.0.1', $lb->clientIp('10.0.0.5', '10.0.0.1, 10.0.0.2', ''));
pin('a port on an entry is dropped', '198.51.100.7', $lb->clientIp('10.0.0.5', '198.51.100.7:4711', ''));
pin('no header: REMOTE_ADDR', '10.0.0.5', $lb->clientIp('10.0.0.5', '', ''));

harness_section('malformed values');

pin('a malformed header leaves REMOTE_ADDR', '10.0.0.5', $lb->clientIp('10.0.0.5', 'unknown', ''));
pin('a malformed hop stops the walk at the last good one', '10.0.0.9', $lb->clientIp('10.0.0.5', '198.51.100.7, <script>, 10.0.0.9', ''));
pin('...it never reaches past to a forged left entry', '10.0.0.5', $lb->clientIp('10.0.0.5', '198.51.100.7, 999.1.1.1', ''));
pin('an empty entry stops it too', '10.0.0.5', $lb->clientIp('10.0.0.5', '198.51.100.7,', ''));
pin('a malformed CF-Connecting-IP keeps the Cloudflare hop, not X-Forwarded-For', '104.16.1.1', $cf->clientIp('104.16.1.1', '198.51.100.7', 'x.y.z.w'));
pin('a missing CF-Connecting-IP ignores X-Forwarded-For too', '104.16.1.1', $cf->clientIp('104.16.1.1', '198.51.100.7', ''));
pin('a list in CF-Connecting-IP is not an address', '104.16.1.1', $cf->clientIp('104.16.1.1', '', '1.1.1.1, 2.2.2.2'));
check('nothing malformed is ever returned', filter_var($lb->clientIp('10.0.0.5', "198.51.100.7\r\nX: y", ''), FILTER_VALIDATE_IP) !== false);

harness_section('Cloudflare');

pin('CF-Connecting-IP from a listed Cloudflare address', '198.51.100.7', $cf->clientIp('104.16.1.1', '6.6.6.6', '198.51.100.7'));
pin('...over IPv6', '2001:db8:abcd::7', $cf->clientIp('2606:4700::1', '', '2001:DB8:ABCD::7'));
pin('Cloudflare then a load balancer: X-Forwarded-For walks past both', '198.51.100.7', (new TrustedProxies(TrustedProxies::parse('cloudflare, 10.0.0.0/8')))->clientIp('10.0.0.5', '6.6.6.6, 198.51.100.7, 104.16.1.1', '198.51.100.7'));

harness_section('IPv6');

pin('an IPv6 client behind an IPv6 proxy', '2001:db8:1::42', $lb->clientIp('2001:db8:f::1', '2001:db8:1::42', ''));
pin('a bracketed IPv6 entry with a port', '2001:db8:1::42', $lb->clientIp('2001:db8:f::1', '[2001:db8:1::42]:443', ''));
pin('an unlisted IPv6 REMOTE_ADDR is kept', '2001:db8:1::1', $lb->clientIp('2001:db8:1::1', '198.51.100.7', ''));

harness_section('the request path, from config');

$request = static function (array $server): void {
    $_SERVER = $server;
    Params::init();
};

$request(array('REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.8'));
pin('Utils::getClientIp() ignores headers from an unlisted address', '203.0.113.9', Utils::getClientIp());

$request(array('REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 198.51.100.7'));
pin('Utils::getClientIp() reads a listed proxy', '198.51.100.7', Utils::getClientIp());
pin('...so does the rate-limit bucket', '198.51.100.7', AddressBucket::ofRequest());

$request(array('REMOTE_ADDR' => '104.16.1.1', 'HTTP_CF_CONNECTING_IP' => '2001:db8:1:2::9'));
pin('Utils::getClientIp() reads CF-Connecting-IP from Cloudflare', '2001:db8:1:2::9', Utils::getClientIp());
pin('...and an IPv6 client is bucketed as its /64', '2001:db8:1:2::/64', AddressBucket::ofRequest());
pin('a resolved client raises no proxy warning', null, ProxyIpMismatch::detect(Utils::getClientIp(), array('HTTP_CF_CONNECTING_IP' => '2001:db8:1:2::9')));

$request(array('REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7, 192.0.2.50', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7'));
pin('an unlisted proxy behind a listed one still warns', array('header' => 'CF-Connecting-IP', 'proxy' => '192.0.2.50'), ProxyIpMismatch::detect(Utils::getClientIp(), Params::getServerParamsAsArray()));
check('bad config entries are logged only with OSC_DEBUG', strpos((string) file_get_contents($log), 'OSC_TRUSTED_PROXIES') === false);

exit(harness_result());
