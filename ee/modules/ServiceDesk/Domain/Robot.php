<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\UserType;
use App\I18n\Strings;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The technical account that writes the tasks of requests (ADR-0012): Work wants a person of the company as the
 * author, and who asks is none. It cannot sign in, has no rights and is not counted.
 */
final readonly class Robot
{
    public function __construct(private TenantContext $tenant) {}

    public function account(): User
    {
        return $this->find() ?? DB::transaction(function (): User {
            // Two first requests at the same moment make one account.
            DB::table('tenants')->where('id', $this->tenant->id())->lockForUpdate()->first();

            return $this->find() ?? User::query()->forceCreate([
                // In the language of the company: the first request can come from a customer with another one.
                'name' => app(Strings::class)->get('servicedesk:module_name', [], $this->tenant->current()->default_locale), 'email' => $this->email(), 'password' => Str::random(64), 'user_type' => UserType::Service, 'deactivated_at' => now(),
            ]);
        });
    }

    /** Null before anything was done by it. */
    public function find(): ?User
    {
        return User::query()->where('user_type', UserType::Service)->where('email', $this->email())->first();
    }

    private function email(): string
    {
        return 'service-desk@'.Str::lower($this->tenant->id()).'.invalid';
    }
}
