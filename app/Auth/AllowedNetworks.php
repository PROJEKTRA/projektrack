<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Models\Setting;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The networks people of a company may sign in from (S-1883). An empty list lets everybody in, and so does
 * SIGN_IN_ADDRESSES=off, the way back in when the office got a new address. It holds for sessions, tokens and apps;
 * not for customers with an account for the portal, nor for links, signatures and webhooks.
 */
final readonly class AllowedNetworks
{
    /** Kept beside the settings of the pages: a list, changed on a page of its own only. */
    public const string KEY = 'core.sign_in_networks';

    /** Set on a request whose password or key was right, but its address was not. */
    public const string REFUSED = 'sign_in.outside';

    private const int MOST = 50;

    public function __construct(private Settings $settings, private TenantContext $tenants) {}

    /** @return list<array{network: string, name: string}> */
    public function list(): array
    {
        $rows = [];
        $kept = $this->tenants->has() ? $this->settings->kept(self::KEY) : null;
        foreach (is_array($kept) ? $kept : [] as $row) {
            if (is_array($row) && is_string($row['network'] ?? null) && is_string($row['name'] ?? null)) {
                $rows[] = ['network' => $row['network'], 'name' => $row['name']];
            }
        }

        return $rows;
    }

    public static function switchedOff(): bool
    {
        return in_array(strtolower(trim(config()->string('projektrack.sign_in_addresses'))), ['off', 'false', '0'], true);
    }

    /** Whether the list is on and this request comes from elsewhere. */
    public function outside(Request $request): bool
    {
        $list = array_column($this->list(), 'network');

        return $list !== [] && ! self::switchedOff() && ! IpUtils::checkIp(self::address($request), $list);
    }

    public function admits(User $user, Request $request): bool
    {
        return $user->user_type === UserType::Portal || ! $this->outside($request);
    }

    /** The address as the server sees it; IPv4 also where the server writes it as IPv6. */
    public static function address(Request $request): string
    {
        $ip = (string) $request->ip();

        return preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/i', $ip, $v4) === 1 ? $v4[1] : $ip;
    }

    /** What to enter for who is here now: an address over IPv6 changes by itself, often daily, the /64 it is in stays. */
    public static function suggested(Request $request): string
    {
        $ip = self::address($request);

        return str_contains($ip, ':') ? (string) self::network("{$ip}/64") : $ip;
    }

    /** Whether an address belongs to the networks of the proxies (PROXY_NETWORKS): that of a gateway, and of no visitor (S-1950). */
    public static function between(string $ip): bool
    {
        return IpUtils::checkIp($ip, array_filter(array_map(trim(...), explode(',', config()->string('projektrack.proxy_networks')))));
    }

    /**
     * Whether a proxy stands between, and the server cannot tell people apart by their address: it is not named in
     * TRUSTED_PROXIES, or so many are named there that a visitor could write any address into the header, or the gateway
     * of the network hands everybody on under its own address.
     */
    public static function hidden(Request $request): bool
    {
        if (self::believesAnybody() || self::between(self::address($request))) {
            return true;
        }
        $forwarded = $request->headers->has('X-Forwarded-For') || $request->headers->has('Forwarded') || $request->headers->has('X-Real-IP');

        return $request->isFromTrustedProxy()
            ? ! $forwarded || IpUtils::checkIp((string) $request->ip(), Request::getTrustedProxies())
            : $forwarded;
    }

    /** Whether TRUSTED_PROXIES takes whoever is calling for a proxy. */
    public static function believesAnybody(): bool
    {
        $named = config('trustedproxy.proxies');

        return array_intersect(is_string($named) ? array_map(trim(...), explode(',', $named)) : [], ['*', '**', 'REMOTE_ADDR', '0.0.0.0/0', '::/0']) !== [];
    }

    /**
     * Whether the person comes from an address no visitor from the internet has: only inside an own network, or
     * because something in between gives everybody this one address without saying so.
     */
    public static function internal(Request $request): bool
    {
        return IpUtils::checkIp(self::address($request), IpUtils::PRIVATE_RANGES);
    }

    /**
     * @param  array<mixed>  $input
     * @param  bool  $onlyInside  the person says that this server is used only inside the own network
     *
     * @throws ValidationException
     */
    public function save(array $input, User $by, Request $request, bool $onlyInside = false): void
    {
        Validator::make(['networks' => $input], ['networks' => ['array', 'list', 'max:'.self::MOST], 'networks.*.network' => ['required', 'string', 'max:50'], 'networks.*.name' => ['required', 'string', 'max:100']])->validate();
        $rows = [];
        foreach ($input as $i => $row) {
            /** @var array{network: string, name: string} $row */
            $network = self::network(trim($row['network'])) ?? throw ValidationException::withMessages(["networks.{$i}.network" => __('core:sign_in_networks.invalid')]);
            $rows[$network] = ['network' => $network, 'name' => trim($row['name'])];
        }
        if ($rows !== []) {
            if (self::hidden($request) || (self::internal($request) && ! $onlyInside)) {
                throw ValidationException::withMessages(['networks' => __('core:sign_in_networks.proxy')]);
            }
            // Nobody locks themselves out.
            if (! IpUtils::checkIp(self::address($request), array_keys($rows))) {
                throw ValidationException::withMessages(['networks' => __('core:sign_in_networks.own_missing', ['address' => self::address($request)])]);
            }
        }
        $before = $this->list();
        $rows = array_values($rows);
        if ($rows === $before) {
            return;
        }
        $said = $rows !== [] && self::internal($request) ? ['internal' => true] : [];
        DB::transaction(function () use ($rows, $before, $by, $said): void {
            Setting::query()->updateOrCreate(['scope_type' => 'tenant', 'scope_id' => '', 'key' => self::KEY], ['value' => $rows, 'lock_version' => 1, 'updated_by' => $by->id]);
            app(AuditLog::class)->record('core.sign_in_networks_changed', null, ['from' => $before, 'to' => $rows, ...$said], $by);
        });
        $this->settings->forget();
    }

    /** An address or a range as it is compared: "203.0.113.7/24" becomes "203.0.113.0/24"; null when it is none, or when it is every address. */
    public static function network(string $text): ?string
    {
        [$address, $length] = [...explode('/', $text, 2), null];
        $bytes = filter_var($address, FILTER_VALIDATE_IP) === false ? false : inet_pton((string) $address);
        if ($bytes === false) {
            return null;
        }
        $most = strlen($bytes) * 8;
        if ($length !== null && (preg_match('/^\d{1,3}$/D', $length) !== 1 || (int) $length < 1 || (int) $length > $most)) {
            return null;
        }
        $bits = $length === null ? $most : (int) $length;
        $mask = str_repeat("\xff", intdiv($bits, 8)).($bits % 8 === 0 ? '' : chr((0xFF << (8 - $bits % 8)) & 0xFF));
        $network = (string) inet_ntop($bytes & str_pad($mask, strlen($bytes), "\0"));

        return $bits === $most ? $network : "{$network}/{$bits}";
    }
}
