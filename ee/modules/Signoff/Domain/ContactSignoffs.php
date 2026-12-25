<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Models\SharedLink;
use App\Privacy\ContactRecords;
use App\Privacy\OneAddress;
use App\Privacy\ProvenLinks;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;

/** Requests for approval sent to an address, and what was said through its link (S-1783). What a client signed is proof and stays. */
final class ContactSignoffs implements ContactRecords, ProvenLinks
{
    public function area(): string
    {
        return 'signoff';
    }

    public function label(): string
    {
        return __('signoff:title');
    }

    public function export(string $email): array
    {
        $sent = OneAddress::rows(SignoffDelivery::query(), 'recipient', $email);
        $said = SignoffEvent::query()->whereIn('kind', ['commented', 'approved'])->whereIn('shared_link_id', [...$sent->pluck('shared_link_id')->filter()->all(), ...OneAddress::rows(SharedLink::query()->where('target_type', SignoffLink::TYPE), 'recipient', $email)->modelKeys()])->orderBy('id')->get();

        return [
            'requests' => array_values($sent->map(fn (SignoffDelivery $d): array => ['at' => $d->created_at?->toIso8601ZuluString(), 'status' => $d->status])->all()),
            'answers' => array_values($said->map(fn (SignoffEvent $e): array => ['at' => $e->occurred_at->toIso8601ZuluString(), 'what' => $e->kind, 'name' => $e->name, 'text' => $e->comment, 'ip_address' => $e->ip_address, 'browser' => $e->browser])->all()),
        ];
    }

    /** Only of requests that were withdrawn before anybody answered; the rest says who was asked and what was signed. */
    public function forget(string $email): void
    {
        SignoffDelivery::query()->whereKey(OneAddress::rows(SignoffDelivery::query(), 'recipient', $email)->modelKeys())->whereNotIn('signoff_request_id', self::asked())->delete();
    }

    public function proven(array $linkIds): array
    {
        return Lists::strings(SharedLink::query()->whereIn('id', $linkIds)->where('target_type', SignoffLink::TYPE)->whereIn('target_id', self::asked())->pluck('id'));
    }

    /** @return Builder<SignoffRequest> requests that are open or were answered */
    private static function asked(): Builder
    {
        return SignoffRequest::query()->select('id')->where(fn (Builder $q) => $q->where('status', '!=', 'withdrawn')->orWhereHas('events', fn (Builder $e) => $e->whereIn('kind', ['commented', 'approved'])));
    }
}
