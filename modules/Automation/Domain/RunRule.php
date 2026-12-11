<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Automation\Happened;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * One rule for one thing that happened, or a run that goes on after a wait.
 */
class RunRule implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    // A second try would take the first steps twice.
    public int $tries = 1;

    public int $timeout = 120;

    /**
     * @param  string  $id  of the rule, or of the waiting run when nothing happened
     * @param  list<string>  $chain
     */
    public function __construct(private readonly string $tenantId, private readonly string $id, private readonly ?Happened $happened, private readonly array $chain)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), function (): void {
            if ($this->happened === null) {
                app(Engine::class)->resume($this->id);
            } else {
                app(Engine::class)->run($this->id, $this->happened, $this->chain);
            }
        });
    }
}
