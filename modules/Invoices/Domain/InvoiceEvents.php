<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Domain;

use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\ClientEvent;
use Modules\Crm\Contracts\ClientEvents;

/** Invoices issued, sent, paid and cancelled in the history of a client (S-1834). */
final readonly class InvoiceEvents implements ClientEvents
{
    public function __construct(private TenantContext $tenant) {}

    public function module(): string
    {
        return 'invoices';
    }

    public function of(string $companyId, User $user): ?array
    {
        if (! $user->can('invoices.view')) {
            return null;
        }
        $zone = $this->tenant->current()->timezone;
        $events = [];
        $issued = fn () => Invoice::query()->where('company_id', $companyId)->where('status', '!=', 'draft');
        // Plain rows: a client can have thousands.
        $invoices = $issued()->toBase()->get(['id', 'kind', 'number', 'issue_date', 'finalized_at', 'gross_minor', 'currency', 'advance'])->keyBy('id');
        foreach ($invoices as $i) {
            $events[] = new ClientEvent(self::day($i->issue_date), self::text($i->finalized_at), 'invoices:client_event.'.($i->kind === 'invoice' && (bool) $i->advance ? 'down_payment' : self::text($i->kind)), ['number' => self::text($i->number)], 'invoices.show', [self::text($i->id)], false, is_numeric($i->gross_minor) ? (int) $i->gross_minor : null, self::text($i->currency));
        }
        foreach (InvoicePayment::query()->whereIn('invoice_id', $issued()->select('id'))->toBase()->get(['invoice_id', 'paid_on', 'amount_minor', 'created_at']) as $p) {
            $i = $invoices[self::text($p->invoice_id)];
            $minor = is_numeric($p->amount_minor) ? (int) $p->amount_minor : null;
            $events[] = new ClientEvent(self::day($p->paid_on), self::text($p->created_at), 'invoices:client_event.'.($minor < 0 ? 'refunded' : 'paid'), ['number' => self::text($i->number)], 'invoices.show', [self::text($i->id)], false, $minor, self::text($i->currency));
        }
        // One sending is one event, not one for each address in copy.
        foreach (InvoiceDelivery::query()->whereIn('invoice_id', $issued()->select('id'))->whereNotIn('kind', ['cc', 'bcc'])->whereIn('status', ['sent', 'delivered'])->toBase()->get(['invoice_id', 'kind', 'delivered_on', 'created_at']) as $d) {
            [$day, $order] = ClientEvent::at($d->created_at, $zone);
            $events[] = new ClientEvent($d->delivered_on === null ? $day : self::day($d->delivered_on), $order, 'invoices:client_event.'.($d->kind === 'to' ? 'sent' : 'handed_over'), ['number' => self::text($invoices[self::text($d->invoice_id)]->number)], 'invoices.show', [self::text($d->invoice_id)]);
        }

        return $events;
    }

    private static function day(mixed $value): string
    {
        return substr(self::text($value), 0, 10);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
