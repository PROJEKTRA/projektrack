<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Traits\Localizable;
use Modules\Workflow\Contracts\Workflows;

/**
 * Notices about a task, behind the request: a task can have many watchers.
 */
class TellPeople implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, Localizable, Queueable;

    // A second try would tell the first ones twice.
    public int $tries = 1;

    /** @param list<string> $userIds */
    public function __construct(private readonly string $tenantId, private readonly array $userIds, private readonly string $type, private readonly string $issueId, private readonly string $actor, private readonly ?string $status)
    {
        $this->afterCommit();
    }

    public function handle(TenantContext $tenants): void
    {
        $tenants->run(Tenant::query()->findOrFail($this->tenantId), function (): void {
            $issue = Issue::query()->find($this->issueId);
            if ($issue === null) {
                return;
            }
            $key = WorkProject::query()->where('project_id', $issue->project_id)->value('key');
            $access = app(Access::class);
            foreach (User::query()->whereIn('id', $this->userIds)->whereNull('deactivated_at')->where('user_type', '!=', 'service')->get() as $user) {
                // Membership may have ended since the person began to watch.
                if (! $access->may($user, 'work.view', $issue->project_id)) {
                    continue;
                }
                // The status in the language of who reads it.
                $status = $this->status === null ? null : $this->withLocale($user->preferredLocale(), fn (): string => app(Workflows::class)->find($issue->workflow_id)?->status((string) $this->status)['name'] ?? '');
                try {
                    $user->notify(new IssueNotice($this->type, (is_string($key) ? $key : '')."-{$issue->no}", $issue->title, $issue->id, $this->actor, is_string($status) ? $status : null));
                } catch (\Throwable $e) {
                    // One address that fails does not keep the others from hearing of it.
                    report($e);
                }
            }
        });
    }
}
