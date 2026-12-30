<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** Notices to people of the company about an idea, behind the request: many can have voted. */
class TellOfIdea implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Queueable;

    // A second try would tell the first ones twice.
    public int $tries = 1;

    /** @param list<string> $userIds */
    public function __construct(private readonly string $tenantId, private readonly array $userIds, private readonly string $ideaId, private readonly string $state, private readonly string $actor)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), function (): void {
            $idea = Idea::query()->find($this->ideaId);
            if ($idea === null) {
                return;
            }
            $access = app(Access::class);
            foreach (User::query()->whereIn('id', $this->userIds)->whereNull('deactivated_at')->get() as $user) {
                if (! $access->may($user, 'product.view')) {
                    continue;
                }
                try {
                    $user->notify(new IdeaNotice($idea->product_id, $idea->id, $idea->title, $this->state, $this->actor));
                } catch (\Throwable $e) {
                    // One address that fails does not keep the others from hearing of it.
                    report($e);
                }
            }
        });
    }
}
