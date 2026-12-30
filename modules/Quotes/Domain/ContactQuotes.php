<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Models\SharedLink;
use App\Privacy\ContactRecords;
use App\Privacy\NamesContacts;
use App\Privacy\OneAddress;
use App\Privacy\ProvenLinks;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;

/** Quotes sent to an address, with the answer given through its link (S-1783). */
final class ContactQuotes implements ContactRecords, NamesContacts, ProvenLinks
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
        $sent = OneAddress::rows(QuoteDelivery::query(), 'recipient', $email);
        $versions = QuoteVersion::query()->with('quote')->whereIn('id', Lists::strings($sent->pluck('quote_version_id')))->get()->keyBy('id');

        return [
            'sent' => array_values($sent->map(fn (QuoteDelivery $d): array => [
                'quote' => $versions->get($d->quote_version_id)?->quote->number, 'at' => $d->created_at?->toIso8601ZuluString(), 'as' => $d->kind, 'status' => $d->status, 'subject' => $d->subject, 'message' => $d->message,
            ])->all()),
            'answers' => array_values(self::answered($email, $sent)->map(fn (QuoteVersion $v): array => [
                'quote' => $v->quote->number, 'answer' => $v->status, 'answered_on' => $v->decided_on?->toDateString(), 'name' => $v->decided_name, 'note' => $v->decision_note,
            ])->all()),
        ];
    }

    /** As typed with the answer: not always the name of the contact. */
    public function names(string $email): array
    {
        return Lists::strings(self::answered($email, OneAddress::rows(QuoteDelivery::query(), 'recipient', $email))->pluck('decided_name'));
    }

    /** Only quotes that led to nothing: no version was accepted or can still be. */
    public function forget(string $email): void
    {
        $sent = OneAddress::rows(QuoteDelivery::query(), 'recipient', $email);
        $answered = self::answered($email, $sent);
        $quoteOf = QuoteVersion::query()->whereIn('id', Lists::strings($sent->pluck('quote_version_id')))->pluck('quote_id', 'id');
        $live = $this->live([...Lists::strings($answered->pluck('quote_id')), ...Lists::strings($quoteOf)]);
        foreach ($answered as $version) {
            if (! in_array($version->quote_id, $live, true)) {
                // Not part of the sealed content; past the guard of the model on purpose.
                QuoteVersion::query()->whereKey($version->id)->update(['decided_name' => null, 'decision_note' => null]);
            }
        }
        foreach ($sent as $delivery) {
            if (! in_array($quoteOf->get($delivery->quote_version_id), $live, true)) {
                $delivery->delete();
            }
        }
    }

    public function proven(array $linkIds): array
    {
        $links = SharedLink::query()->whereIn('id', $linkIds)->where('target_type', QuoteLink::TYPE)->get();
        $quotes = QuoteVersion::query()->whereIn('id', Lists::strings($links->pluck('target_id')))->pluck('quote_id', 'id');

        $live = $this->live(Lists::strings($quotes));

        return array_values($links->filter(fn (SharedLink $l): bool => in_array($quotes->get($l->target_id), $live, true))->map(fn (SharedLink $l): string => $l->id)->all());
    }

    /**
     * What was answered through a link mailed to the address or copied for it, and still names somebody.
     *
     * @param  Collection<int, QuoteDelivery>  $sent
     * @return Collection<int, QuoteVersion>
     */
    private static function answered(string $email, Collection $sent): Collection
    {
        $links = [...$sent->pluck('shared_link_id')->filter()->all(), ...OneAddress::rows(SharedLink::query()->where('target_type', QuoteLink::TYPE), 'recipient', $email)->modelKeys()];

        return QuoteVersion::query()->with('quote')->whereIn('decided_link_id', $links)->whereNotNull('decided_name')->orderBy('id')->get();
    }

    /**
     * The quotes that were accepted in some version or still can be. An acceptance may be entered after the last day,
     * so an unanswered quote is over some time later only.
     *
     * @param  list<string>  $quoteIds
     * @return list<string>
     */
    private function live(array $quoteIds): array
    {
        $day = now($this->tenant->current()->timezone)->subDays(90)->toDateString();

        return Lists::strings(QuoteVersion::query()->whereIn('quote_id', array_unique($quoteIds))->get(['id', 'quote_id', 'status', 'valid_until'])
            ->filter(fn (QuoteVersion $v): bool => $v->status === 'accepted' || ($v->status === 'sent' && $v->valid_until->toDateString() >= $day))->pluck('quote_id')->unique());
    }
}
