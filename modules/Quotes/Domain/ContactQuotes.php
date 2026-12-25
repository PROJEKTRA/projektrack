<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Privacy\ContactRecords;
use App\Support\Lists;
use App\Tenancy\TenantContext;

/** Quotes sent to an address, with the answer given through its link (S-1783). */
final class ContactQuotes implements ContactRecords
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function area(): string
    {
        return 'quotes';
    }

    public function label(): string
    {
        return __('quotes:title');
    }

    public function export(string $email): array
    {
        $sent = QuoteDelivery::query()->whereRaw('lower(recipient) = ?', [$email])->orderBy('id')->get();
        $versions = QuoteVersion::query()->with('quote')->whereIn('id', Lists::strings($sent->pluck('quote_version_id')))->get()->keyBy('id');

        return ['sent' => array_values($sent->map(function (QuoteDelivery $d) use ($versions): array {
            $version = $versions->get($d->quote_version_id);
            $answered = $version !== null && $d->shared_link_id !== null && $version->decided_link_id === $d->shared_link_id;

            return [
                'quote' => $version?->quote->number, 'at' => $d->created_at?->toIso8601ZuluString(), 'as' => $d->kind, 'status' => $d->status, 'subject' => $d->subject, 'message' => $d->message,
                ...($answered ? ['answer' => $version->status, 'answered_on' => $version->decided_on?->toDateString(), 'name' => $version->decided_name, 'note' => $version->decision_note] : []),
            ];
        })->all())];
    }

    /** Only quotes that led to nothing: declined, or no longer valid. */
    public function forget(string $email): void
    {
        $today = now($this->tenant->current()->timezone)->toDateString();
        $over = fn (QuoteVersion $v): bool => $v->status === 'declined' || ($v->status === 'sent' && $v->valid_until->toDateString() < $today);
        foreach (QuoteDelivery::query()->whereRaw('lower(recipient) = ?', [$email])->get() as $delivery) {
            $version = QuoteVersion::query()->findOrFail($delivery->quote_version_id);
            if (! $over($version)) {
                continue;
            }
            if ($delivery->shared_link_id !== null && $version->decided_link_id === $delivery->shared_link_id) {
                // Not part of the sealed content; past the guard of the model on purpose.
                QuoteVersion::query()->whereKey($version->id)->update(['decided_name' => null, 'decision_note' => null]);
            }
            $delivery->delete();
        }
    }
}
