<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Support;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * Requests to addresses people enter. Only HTTPS, only public machines, no
 * redirects, and only to the address that was checked, so a name never leads
 * into the network of the server, not even when it changes in between.
 */
class PublicAddress
{
    /** Whether an address may be kept at all: https, a name, no sign-in data in it. */
    public static function looksRight(string $url): bool
    {
        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['fragment'])
            && preg_match('/^(?=.*[a-z])[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,63}\z/i', $parts['host'] ?? '') === 1;
    }

    /** A client bound to the checked address; null when there is none. */
    public function client(string $url, int $seconds = 10): ?PendingRequest
    {
        $parts = self::looksRight($url) ? parse_url($url) : false;
        $port = is_array($parts) ? $parts['port'] ?? 443 : 443;
        // Only the web ports: another service of a public machine is not for this client.
        $ip = $parts === false || ! in_array($port, [80, 443], true) ? null : $this->addresses($parts['host'] ?? '')[0] ?? null;
        if ($parts === false || $ip === null) {
            return null;
        }

        return Http::timeout($seconds)->connectTimeout(5)->withoutRedirecting()->withUserAgent('Webhook/1.0')
            ->withOptions(['curl' => [CURLOPT_RESOLVE => [($parts['host'] ?? '').":{$port}:".(str_contains($ip, ':') ? "[{$ip}]" : $ip)], CURLOPT_PROTOCOLS => CURLPROTO_HTTPS], 'proxy' => '']);
    }

    /** @return list<string> */
    protected function addresses(string $host): array
    {
        $found = gethostbynamel($host) ?: [];
        foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
            if (is_string($record['ipv6'] ?? null)) {
                $found[] = $record['ipv6'];
            }
        }

        return array_values(array_filter($found, self::isPublic(...)));
    }

    public static function isPublic(string $ip): bool
    {
        $bytes = (string) inet_pton($ip);
        // IPv4 written inside IPv6 (NAT64, IPv4-compatible) would reach the inner network behind a gateway.
        $inside = strlen($bytes) === 16 && in_array(substr($bytes, 0, 12), ["\0\x64\xff\x9b".str_repeat("\0", 8), str_repeat("\0", 12)], true);

        return ! $inside && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
