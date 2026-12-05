<?php
/*
 * This file is part of Shopclass (Mindstellar).
 * Copyright (c) 2021-2026 Navjot Tomer (Mindstellar) and contributors
 *
 * Distributed under the GNU General Public License v3.0 or later. See LICENSE.
 *
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace mindstellar\security;

/**
 * The proxies in front of the site, from OSC_TRUSTED_PROXIES: IPv4 and IPv6 addresses and CIDR
 * ranges separated by commas or spaces, and the word "cloudflare" for Cloudflare's ranges.
 * Headers are read only when REMOTE_ADDR is listed: CF-Connecting-IP from a Cloudflare address,
 * otherwise the rightmost X-Forwarded-For address that is not listed.
 */
final class TrustedProxies
{
    /** Cloudflare's published ranges, https://www.cloudflare.com/ips/ */
    public const CLOUDFLARE = array(
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    );

    /** @var array<int,string> */
    private $ranges;

    /** @var self|null|false false until fromConfig() has read the constant */
    private static $config = false;

    /**
     * @param array<int,string> $ranges CIDR ranges, as parse() returns them
     */
    public function __construct(array $ranges)
    {
        $this->ranges = $ranges;
    }

    /**
     * The list from OSC_TRUSTED_PROXIES, or null when it is unset, empty or has no good entry.
     */
    public static function fromConfig(): ?self
    {
        if (self::$config === false) {
            $list         = defined('OSC_TRUSTED_PROXIES') ? trim((string) OSC_TRUSTED_PROXIES) : '';
            $ranges       = $list === '' ? array() : self::parse($list);
            self::$config = $ranges === array() ? null : new self($ranges);
        }

        return self::$config;
    }

    /**
     * Each good entry as "network/bits", with "cloudflare" read as Cloudflare's ranges. A bad
     * entry is left out, and named in the error log when OSC_DEBUG is on.
     *
     * @return array<int,string>
     */
    public static function parse(string $list): array
    {
        $ranges = array();
        $rest   = array();
        foreach (preg_split('/[\s,]+/', $list, -1, PREG_SPLIT_NO_EMPTY) ?: array() as $entry) {
            if (strtolower($entry) === 'cloudflare') {
                $ranges = array_merge($ranges, self::CLOUDFLARE);
            } else {
                $rest[] = $entry;
            }
        }

        return array_merge($ranges, AdminIpAllowlist::parse(implode(',', $rest), 'OSC_TRUSTED_PROXIES'));
    }

    /**
     * Whether $ip is a listed proxy. An IPv4 address written as IPv6 (::ffff:a.b.c.d) is checked as IPv4.
     */
    public function trusts(string $ip): bool
    {
        return self::inAny($ip, $this->ranges);
    }

    /**
     * The visitor's address for a request that reached the server from $remoteAddr. Headers are
     * ignored unless $remoteAddr is listed; a header with no usable address leaves $remoteAddr.
     *
     * @param string $remoteAddr     the request's REMOTE_ADDR
     * @param string $forwardedFor   the X-Forwarded-For header, '' when absent
     * @param string $cfConnectingIp the CF-Connecting-IP header, '' when absent
     */
    public function clientIp(string $remoteAddr, string $forwardedFor, string $cfConnectingIp): string
    {
        if (!$this->trusts($remoteAddr)) {
            return $remoteAddr;
        }
        // Cloudflare always sends CF-Connecting-IP; without a valid one its hop is the address we keep.
        if (self::inAny($remoteAddr, self::CLOUDFLARE)) {
            return ProxyIpMismatch::parseIp($cfConnectingIp) ?? $remoteAddr;
        }

        // Walk back from the nearest hop; anything left of the first untrusted address is the client's own claim.
        $client = $remoteAddr;
        foreach (array_reverse(explode(',', $forwardedFor)) as $entry) {
            $ip = ProxyIpMismatch::parseIp($entry);
            if ($ip === null) {
                break;
            }
            $client = $ip;
            if (!$this->trusts($ip)) {
                break;
            }
        }

        return $client;
    }

    /**
     * @param array<int,string> $ranges
     */
    private static function inAny(string $ip, array $ranges): bool
    {
        $ip = trim($ip);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        $ip = AddressGuard::mappedV4($ip) ?? $ip;
        foreach ($ranges as $range) {
            if (AddressGuard::inRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }
}
