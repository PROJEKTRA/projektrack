<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Users;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The mail of one invitation of a list (S-1801). The link is made when the mail is, so it never waits in the queue. */
final class SendInvitation implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /** @param  list<array{0: string, 1: array<string, string>}>  $lines */
    public function __construct(private readonly string $tenantId, private readonly string $personId, private readonly string $actorId, private readonly array $lines) {}

    public function handle(TenantContext $context): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        $context->run($tenant, function (): void {
            $people = app(People::class);
            $person = User::query()->find($this->personId);
            $actor = User::query()->find($this->actorId);
            // Meanwhile gone, or already in with a link sent by hand.
            if ($person !== null && $actor !== null && $person->deactivated_at === null && $people->unusedInvitations([$person->id]) !== []) {
                $people->send($person, $actor, $this->lines);
            }
        });
    }
}
