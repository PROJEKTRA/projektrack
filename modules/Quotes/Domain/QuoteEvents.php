<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\ClientEvent;
use Modules\Crm\Contracts\ClientEvents;

/** Quotes sent and answered in the history of a client (S-1834). */
final readonly class QuoteEvents implements ClientEvents
{
    public function __construct(private TenantContext $tenant) {}

    public function module(): string
    {
        return 'quotes';
    }

    public function of(string $companyId, User $user): ?array
    {
        if (! $user->can('quotes.view')) {
            return null;
        }
        $zone = $this->tenant->current()->timezone;
        $quotes = Quote::query()->where('company_id', $companyId)->get(['id', 'number', 'title', 'currency'])->keyBy('id');
        $events = [];
        foreach (QuoteVersion::query()->whereIn('quote_id', Quote::query()->where('company_id', $companyId)->select('id'))->whereNotNull('sent_at')->get(['id', 'quote_id', 'version', 'status', 'net_minor', 'sent_at', 'decided_on', 'updated_at']) as $v) {
            $quote = $quotes->get($v->quote_id);
            if ($quote === null || $v->sent_at === null) {
                continue;
            }
            $args = ['number' => $quote->number.($v->version > 1 ? " v{$v->version}" : ''), 'title' => $quote->title];
            [$day, $order] = ClientEvent::at($v->sent_at->utc()->toDateTimeString(), $zone);
            $events[] = new ClientEvent($day, $order, 'quotes:client_event.sent', $args, 'quotes.show', [$quote->id], false, $v->net_minor, $quote->currency);
            if ($v->decided_on !== null && in_array($v->status, ['accepted', 'declined'], true)) {
                // After the sending of the same day.
                $events[] = new ClientEvent($v->decided_on->toDateString(), "{$order}~", "quotes:client_event.{$v->status}", $args, 'quotes.show', [$quote->id], false, $v->net_minor, $quote->currency);
            }
        }

        return $events;
    }
}
