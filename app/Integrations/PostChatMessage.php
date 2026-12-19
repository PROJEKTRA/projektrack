<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Integrations;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Posts one message to the chat tool (BL-064), again after 1 and 10 minutes if
 * it is not taken. The address is read when the job runs, so it never waits
 * in the queue; whoever caused the message never waits for it either.
 */
final class PostChatMessage implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const array WAIT = [60, 600];

    public int $tries = 3;

    public function __construct(private readonly string $tenantId, private readonly string $text) {}

    public function handle(TenantContext $context): void
    {
        $tenant = Tenant::query()->find($this->tenantId);
        if ($tenant === null) {
            return;
        }
        $context->run($tenant, function (): void {
            $chat = app(Chat::class);
            // Removed in the meantime: nothing to send.
            if ($chat->enabled() && ! $chat->deliver($this->text) && isset(self::WAIT[$this->attempts() - 1])) {
                $this->release(self::WAIT[$this->attempts() - 1]);
            }
        });
    }
}
