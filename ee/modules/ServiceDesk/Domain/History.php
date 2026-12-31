<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Models\User;
use Carbon\CarbonInterface;

/** The history of a request for staff (S-1993). Texts of messages are never in it. */
final readonly class History
{
    public function __construct(private RequestHooks $hooks) {}

    /**
     * @param  array<string, string|int|bool|null>  $data
     * @param  CarbonInterface|null  $at  when it happened, if not now
     */
    public function add(ServiceRequest $request, string $kind, ?User $actor = null, array $data = [], ?CarbonInterface $at = null): void
    {
        ServiceEvent::query()->create(['service_request_id' => $request->id, 'kind' => $kind, 'actor_id' => $actor?->id, 'data' => $data === [] ? null : $data, 'happened_at' => $at ?? now()]);
        $this->hooks->noted($request, $kind, $actor, $data);
    }

    /** @return list<array{id: string, kind: string, at: string, by: string|null, data: array<string, string|int|bool|null>}> */
    public function of(ServiceRequest $request): array
    {
        $events = ServiceEvent::query()->where('service_request_id', $request->id)->orderBy('happened_at')->orderBy('id')->get();
        $names = People::names([...$events->pluck('actor_id'), ...$events->map(fn (ServiceEvent $e): mixed => $e->data['who'] ?? null), ...$events->map(fn (ServiceEvent $e): mixed => $e->data['for'] ?? null)]);

        return array_values($events->map(fn (ServiceEvent $e): array => [
            'id' => $e->id, 'kind' => $e->kind, 'at' => $e->happened_at->toIso8601String(), 'by' => $names[(string) $e->actor_id] ?? null, 'data' => [...$e->data ?? [], ...array_map(fn (mixed $id): ?string => $names[(string) $id] ?? null, array_intersect_key($e->data ?? [], ['who' => 1, 'for' => 1]))],
        ])->all());
    }
}
