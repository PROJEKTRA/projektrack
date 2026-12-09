<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

/**
 * Browser and operating system of a session, read from its user agent
 * (BL-006). Product names, never translated; null when not recognized.
 * Order matters: many browsers name the one they are built on as well.
 */
final class UserAgent
{
    /** @var array<string, string> pattern => browser */
    private const array BROWSERS = [
        '/\bEdg(e|A|iOS)?\//' => 'Edge',
        '/\b(OPR|Opera)\//' => 'Opera',
        '/\bSamsungBrowser\//' => 'Samsung Internet',
        '/\b(Vivaldi)\//' => 'Vivaldi',
        '/\b(Firefox|FxiOS)\//' => 'Firefox',
        '/\b(Chrome|CriOS|Chromium)\//' => 'Chrome',
        '/\bVersion\/[\d.]+.*\bSafari\//' => 'Safari',
    ];

    /** @var array<string, string> pattern => operating system */
    private const array SYSTEMS = [
        '/\b(iPhone|iPad|iPod)\b/' => 'iOS',
        '/\bAndroid\b/' => 'Android',
        '/\bCrOS\b/' => 'ChromeOS',
        '/\bWindows\b/' => 'Windows',
        '/\bMac OS X\b|\bMacintosh\b/' => 'macOS',
        '/\bLinux\b/' => 'Linux',
    ];

    /** @return array{browser: string|null, os: string|null} */
    public static function describe(?string $agent): array
    {
        $agent = substr((string) $agent, 0, 512);

        return ['browser' => self::first(self::BROWSERS, $agent), 'os' => self::first(self::SYSTEMS, $agent)];
    }

    /**
     * Enough of an address to tell places apart, not to find a person:
     * 203.0.113.* and 2001:db8:85a3::*.
     */
    public static function shortIp(?string $ip): ?string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return implode('.', array_slice(explode('.', $ip), 0, 3)).'.*';
        }
        $packed = inet_pton($ip);
        $groups = $packed === false ? [] : array_map(fn (string $hex): string => ltrim($hex, '0') ?: '0', str_split(bin2hex(substr($packed, 0, 6)), 4));

        return implode(':', $groups).'::*';
    }

    /** @param array<string, string> $patterns */
    private static function first(array $patterns, string $agent): ?string
    {
        foreach ($patterns as $pattern => $name) {
            if (preg_match($pattern, $agent) === 1) {
                return $name;
            }
        }

        return null;
    }
}
