<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Tenancy;

use App\Audit\AuditLog;
use App\DataReset\DataAreas;
use App\Models\TenantDomain;
use App\Models\TenantDomainClaim;
use App\Models\User;
use App\Notifications\AddressLost;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The addresses of a workspace (S-1777). An own one is proved by an entry at
 * the domain provider; until then it opens nothing and is nobody's.
 *
 * @phpstan-type AddressList array{addresses: list<array{id: string, host: string, primary: bool, current: bool}>, claims: list<array{id: string, host: string, entry: string, value: string}>, target: string}
 */
final class Addresses
{
    public const int LIMIT = 10;

    /** A name of at least two labels whose last one is no number. */
    private const string HOST = '/^(?=.{1,245}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D';

    public function __construct(private readonly DnsText $dns, private readonly AuditLog $audit) {}

    /**
     * @param  string  $current  the host of the request
     * @return AddressList
     */
    public function all(string $current): array
    {
        $domains = TenantDomain::query()->orderByDesc('is_primary')->orderBy('host')->get();

        return [
            'addresses' => array_values($domains->map(fn (TenantDomain $d): array => ['id' => $d->id, 'host' => $d->host, 'primary' => $d->is_primary, 'current' => $d->host === strtolower($current)])->all()),
            'claims' => array_values(TenantDomainClaim::query()->orderBy('host')->get()->map(fn (TenantDomainClaim $c): array => ['id' => $c->id, 'host' => $c->host, 'entry' => $c->entry(), 'value' => $c->proof()])->all()),
            // Where a new address has to point: the name of the server, not an own address that can go away.
            'target' => (string) parse_url(config()->string('app.url'), PHP_URL_HOST),
        ];
    }

    /** @throws ValidationException */
    public function enter(string $input, User $actor): TenantDomainClaim
    {
        $host = rtrim((string) preg_replace('#^https?://#', '', mb_strtolower(trim($input))), './');
        $host = $host === '' ? '' : (string) idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        if (preg_match(self::HOST, $host) !== 1) {
            throw ValidationException::withMessages(['host' => __('core:addresses.error_host')]);
        }
        if ($this->taken($host)) {
            throw ValidationException::withMessages(['host' => __('core:addresses.error_taken')]);
        }
        if (TenantDomain::query()->count() + TenantDomainClaim::query()->count() >= self::LIMIT) {
            throw ValidationException::withMessages(['host' => __('core:addresses.error_limit', ['count' => self::LIMIT])]);
        }
        $claim = TenantDomainClaim::query()->firstOrCreate(['host' => $host], ['token' => Str::random(40)]);
        if ($claim->wasRecentlyCreated) {
            $this->audit->record('tenant.address_entered', $claim, ['host' => $host], $actor);
        }

        return $claim;
    }

    /**
     * Looks for the entry at the domain provider; with it the address opens the workspace.
     *
     * @throws ValidationException
     */
    public function check(string $id, User $actor): TenantDomain
    {
        $claim = TenantDomainClaim::query()->findOrFail($id);
        // One at a time: a name server that never answers holds a process.
        $lock = Cache::lock("address-check:{$claim->tenant_id}", 60);
        abort_unless($lock->get() === true, 429);
        try {
            $entries = $this->dns->at($claim->entry());
        } finally {
            $lock->release();
        }
        if (! in_array($claim->proof(), $entries, true)) {
            throw ValidationException::withMessages(['address' => __('core:addresses.error_not_found', ['host' => $claim->host])]);
        }

        // Each may cost a certificate of the operator.
        abort_if(RateLimiter::increment("address-proved:{$claim->tenant_id}", 86_400) > self::LIMIT, 429);

        return DB::transaction(function () use ($claim, $actor): TenantDomain {
            // Two that prove the same address at once: the unique host lets one through, the other can check again.
            if ($this->taken($claim->host)) {
                throw ValidationException::withMessages(['address' => __('core:addresses.error_taken')]);
            }
            $domain = TenantDomain::query()->create(['host' => $claim->host, 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now()]);
            $claim->delete();
            $this->audit->record('tenant.address_proved', $domain, ['host' => $domain->host], $actor);

            return $domain;
        });
    }

    /** Links in mails use the main address. */
    public function makePrimary(string $id, User $actor): void
    {
        DB::transaction(function () use ($id, $actor): void {
            $domain = TenantDomain::query()->lockForUpdate()->findOrFail($id);
            TenantDomain::query()->whereKeyNot($id)->update(['is_primary' => false]);
            $domain->update(['is_primary' => true]);
            $this->audit->record('tenant.address_primary', $domain, ['host' => $domain->host], $actor);
        });
    }

    /**
     * An address, or one that is only entered.
     *
     * @param  string  $current  the host of the request
     *
     * @throws ValidationException
     */
    public function remove(string $id, string $current, User $actor): void
    {
        DB::transaction(function () use ($id, $current, $actor): void {
            $address = TenantDomainClaim::query()->find($id) ?? TenantDomain::query()->lockForUpdate()->find($id) ?? abort(404);
            if ($address instanceof TenantDomain && ($address->is_primary || $address->host === strtolower($current))) {
                throw ValidationException::withMessages(['address' => __($address->is_primary ? 'core:addresses.error_primary' : 'core:addresses.error_current')]);
            }
            $address->delete();
            $this->audit->record('tenant.address_removed', null, ['host' => $address->host], $actor);
        });
    }

    /**
     * Own addresses whose domain leads elsewhere now, perhaps to a new owner: the administrators hear of each once (SGN-4).
     * Nothing is removed, as a protection service in front of an address looks the same from here.
     */
    public function look(): void
    {
        $here = $this->dns->servers((string) parse_url(config()->string('app.url'), PHP_URL_HOST));
        if ($here === []) {
            // Without its own name in the DNS this server cannot tell.
            return;
        }
        foreach (TenantDomain::query()->where('kind', 'custom')->get() as $domain) {
            if (array_intersect($this->dns->servers($domain->host), $here) !== []) {
                Cache::forget("address-lost:{$domain->id}");

                continue;
            }
            // Only the second look in a row counts: the first can be a name server that did not answer.
            $looks = Cache::get("address-lost:{$domain->id}", 0);
            // A cache on another server gives a number back as text.
            if (in_array($looks, [1, '1'], true)) {
                Notification::send(User::query()->whereNull('deactivated_at')->whereIn('id', DataAreas::administrators())->get(), new AddressLost($domain->host));
                $this->audit->record('tenant.address_lost', $domain, ['host' => $domain->host]);
            }
            Cache::put("address-lost:{$domain->id}", in_array($looks, [0, '0'], true) ? 1 : 2, now()->addYear());
        }
    }

    /** By anybody on this instance: whether it is, everybody can see by opening it. */
    private function taken(string $host): bool
    {
        return TenantDomain::withoutGlobalScope(TenantScope::class)->where('host', $host)->exists();
    }
}
