<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use Modules\Work\Contracts\Tasks;

/**
 * The clocks of a request: time to the first reply and to the solution (S-1899). They are counted from what is
 * stored, never ticked (ADR-0007, point 13).
 *
 * @phpstan-import-type Agreement from Targets
 *
 * @phpstan-type Clock array{kind: string, target_minutes: int|null, due_at: string|null}
 */
final readonly class Clocks
{
    public function __construct(private Targets $targets, private Hours $hours, private Tasks $tasks) {}

    /** From its arrival, by what is agreed now; without an agreement there is no clock. Again when it gets a project, which can bring a contract. */
    public function start(ServiceRequest $request): void
    {
        $task = $request->issue_id === null ? null : $this->tasks->facts([$request->issue_id])[$request->issue_id] ?? null;
        $agreement = $this->targets->agreed($request, $task['work_package_id'] ?? null);
        if ($agreement === null || ($request->agreement['scope'] ?? null) === $agreement['scope']) {
            return;
        }
        $request->update(['agreement' => $agreement]);
        $time = $this->hours->time(ServiceHours::query()->findOrFail($agreement['hours_id']));
        $priority = $task['priority'] ?? RequestType::query()->find($request->request_type_id)->priority ?? 'normal';
        foreach (ServiceClock::KINDS as $kind) {
            $target = $agreement['targets'][$priority][$kind] ?? null;
            ServiceClock::query()->updateOrCreate(['service_request_id' => $request->id, 'kind' => $kind], [
                'service_hours_id' => $agreement['hours_id'], 'target_minutes' => $target, 'used_minutes' => 0, 'started_at' => ServiceTime::whole($request->arrived_at),
                'due_at' => $target === null ? null : $time->due($request->arrived_at, $target),
            ]);
        }
    }

    /**
     * What staff read of it: where the targets come from, and when each is due. No customer is told.
     *
     * @return array{from: string, contract: string|null, clocks: list<Clock>}|null
     */
    public function of(ServiceRequest $request): ?array
    {
        if ($request->agreement === null) {
            return null;
        }
        $clocks = ServiceClock::query()->where('service_request_id', $request->id)->orderBy('kind')->get();

        return [
            'from' => explode(':', $request->agreement['scope'])[0], 'contract' => $request->agreement['number'],
            'clocks' => array_values($clocks->map(fn (ServiceClock $c): array => ['kind' => $c->kind, 'target_minutes' => $c->target_minutes, 'due_at' => $c->due_at?->toIso8601String()])->all()),
        ];
    }
}
