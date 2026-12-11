<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Calls until the receiver takes it: at once, then after 1, 10, 60 and 360 minutes. */
final class CallWebhook implements ShouldQueue
{
    use Queueable;

    private const array WAIT = [60, 600, 3600, 21600];

    public int $tries = 5;

    public function __construct(private readonly string $tenantId, private readonly string $callId) {}

    public function handle(TenantContext $context): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        $context->run($tenant, function (): void {
            $webhooks = app(Webhooks::class);
            $call = WebhookCall::query()->find($this->callId);
            $webhook = $call === null ? null : Webhook::query()->find($call->webhook_id);
            // Taken already, or the webhook was switched off in between.
            if ($call === null || $webhook === null || $call->status !== 'waiting') {
                return;
            }
            if (! $webhook->active && $call->event !== 'ping') {
                $call->update(['status' => 'failed']);

                return;
            }
            if ($webhooks->send($call, $webhook)) {
                return;
            }
            $wait = $call->event === 'ping' ? null : self::WAIT[$this->attempts() - 1] ?? null;
            if ($wait === null) {
                $webhooks->givenUp($call, $webhook);
            } else {
                $this->release($wait);
            }
        });
    }
}
