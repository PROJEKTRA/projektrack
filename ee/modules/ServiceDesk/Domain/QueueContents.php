<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a queue holds: what its filter finds, and what was handed to it (S-1911).
 *
 * @phpstan-type Contents array{key: string, filter: array<string, string>, own: bool, handed_only: bool}
 */
final readonly class QueueContents
{
    public function __construct(private RequestFilter $filter) {}

    /**
     * @param  Builder<ServiceRequest>  $requests
     * @param  Contents  $queue
     * @param  User|null  $user  null: whoever it is, so that "mine" holds nothing
     * @return Builder<ServiceRequest>
     */
    public function narrow(Builder $requests, array $queue, ?User $user): Builder
    {
        $handed = array_intersect_key($queue['filter'], ['status' => 1]);
        // A filter by nothing but the status finds what was handed to the queue as well.
        if (! $queue['own'] || $queue['handed_only'] || $handed === $queue['filter']) {
            return $this->filter->apply($queue['handed_only'] ? $requests->where('service_queue_id', $queue['key']) : $requests, $queue['filter'], $user);
        }

        return $requests->where(fn (Builder $any) => $any
            ->where(fn (Builder $q) => $this->filter->apply($q, $queue['filter'], $user))
            ->orWhere(fn (Builder $q) => $this->filter->apply($q->where('service_queue_id', $queue['key']), $handed, $user)));
    }

    /** @return list<string> the queues of the company a request is in, whoever looks */
    public function of(ServiceRequest $request): array
    {
        return Lists::strings(ServiceQueue::query()->orderBy('id')->get()->filter(fn (ServiceQueue $q): bool => $this->narrow(ServiceRequest::query()->whereKey($request->id), ['key' => $q->id, 'filter' => $q->filter, 'own' => true, 'handed_only' => $q->handed_only], null)->exists())->pluck('id'));
    }
}
