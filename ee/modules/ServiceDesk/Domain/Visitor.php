<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Authorization\PortalGate;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * Who stands in the portal, and what this person may see there (S-1971). Every query of the portal starts here, and
 * the ties are read again on each request, so what was taken away is gone with the next page.
 */
final class Visitor
{
    public const string PERMISSION = 'servicedesk.portal.use';

    /** Numbers of others an account may open in a minute. */
    private const int MISSES = 20;

    private ?User $user = null;

    /** @var array<string, PortalAccount>|null open and confirmed ties by customer */
    private ?array $ties = null;

    /** @var array<string, string> */
    private array $names = [];

    public function __construct(private readonly Request $request, private readonly PortalGate $gate, private readonly Permissions $permissions, private readonly PortalAccounts $accounts, private readonly CompanyDirectory $companies) {}

    public function user(): User
    {
        // Somebody who looks as a contact sees what this contact may, not what they may themselves.
        $this->user ??= $this->gate->visitor($this->request);
        abort_if($this->user === null || ! $this->permissions->allows($this->user, self::PERMISSION), 404);

        return $this->user;
    }

    /** @return array<string, PortalAccount> by customer */
    public function ties(): array
    {
        if ($this->ties === null) {
            $this->ties = [];
            foreach (PortalAccount::query()->where('user_id', $this->user()->id)->whereNull('closed_at')->whereNotNull('confirmed_at')->with('user')->orderBy('id')->get() as $tie) {
                if ($this->accounts->opens($tie)) {
                    $this->ties[$tie->company_id] = $tie;
                }
            }
            $this->names = $this->companies->names(array_keys($this->ties));
        }

        return $this->ties;
    }

    /** @return array<string, string> names of the own customers */
    public function companies(): array
    {
        $this->ties();

        return $this->names;
    }

    /** @return Builder<ServiceRequest> */
    public function requests(): Builder
    {
        $ties = $this->ties();
        if ($ties === []) {
            return ServiceRequest::query()->whereKey([]);
        }

        return ServiceRequest::query()->where(function (Builder $any) use ($ties): void {
            foreach ($ties as $tie) {
                $any->orWhere(function (Builder $one) use ($tie): void {
                    $one->where('company_id', $tie->company_id)->where(function (Builder $seen) use ($tie): void {
                        $this->own($seen, $tie);
                        if ($tie->sees_all) {
                            $seen->orWhere('only_requester', false);
                        }
                    });
                });
            }
        });
    }

    /** @return Builder<ServiceRequest> only what the person wrote or took over */
    public function mine(): Builder
    {
        return $this->requests()->where(function (Builder $any): void {
            foreach ($this->ties() as $tie) {
                $any->orWhere(fn (Builder $one) => $this->own($one, $tie));
            }
        });
    }

    /** By the number the customer knows; what is not theirs does not exist. */
    public function request(int $number): ServiceRequest
    {
        // Who tries numbers is slowed down on all of them: nothing tells which one was right (S-1992).
        $key = "portal-numbers:{$this->user()->id}";
        abort_if(RateLimiter::tooManyAttempts($key, self::MISSES), 429);
        $found = $this->requests()->where('number', $number)->first();
        if ($found === null) {
            RateLimiter::hit($key) === self::MISSES && app(AuditLog::class)->record('servicedesk.numbers_guessed', $this->user(), ['count' => self::MISSES], $this->user());
            abort(404);
        }

        return $found;
    }

    /** @param Builder<ServiceRequest> $query */
    private function own(Builder $query, PortalAccount $tie): void
    {
        // A private request stays with the account or the address that asked: the contact can be somebody else by now.
        $query->where(fn (Builder $q) => $q->where('requester_id', $tie->user_id)->orWhere(fn (Builder $c) => $c->where('contact_id', $tie->contact_id)
            ->where(fn (Builder $any) => $any->where('only_requester', false)
                ->orWhere(fn (Builder $asked) => $asked->whereNull('requester_id')->where(fn (Builder $by) => $by->whereNull('requester_email')->orWhereRaw('lower(requester_email) = ?', [mb_strtolower((string) $tie->user?->email)]))))));
    }
}
