<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Privacy\ContactRecords;
use App\Support\Lists;

/** Requests for approval sent to an address, and what was said through its link (S-1783). What a client signed is proof and stays. */
final class ContactSignoffs implements ContactRecords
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
        $sent = SignoffDelivery::query()->whereRaw('lower(recipient) = ?', [$email])->orderBy('id')->get();
        $said = SignoffEvent::query()->whereIn('kind', ['commented', 'approved'])->whereIn('shared_link_id', Lists::strings($sent->pluck('shared_link_id')->filter()))->orderBy('id')->get();

        return [
            'requests' => array_values($sent->map(fn (SignoffDelivery $d): array => ['at' => $d->created_at?->toIso8601ZuluString(), 'status' => $d->status])->all()),
            'answers' => array_values($said->map(fn (SignoffEvent $e): array => ['at' => $e->occurred_at->toIso8601ZuluString(), 'what' => $e->kind, 'name' => $e->name, 'text' => $e->comment, 'ip_address' => $e->ip_address, 'browser' => $e->browser])->all()),
        ];
    }

    public function forget(string $email): void {}
}
