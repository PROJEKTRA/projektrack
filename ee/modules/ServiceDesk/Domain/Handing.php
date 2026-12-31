<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\Tasks;

/** Hands a request on, to a queue where somebody takes it or to a person (S-1911). Whoever calls this has checked who may. */
final readonly class Handing
{
    public function __construct(private Tasks $tasks, private History $history, private AuditLog $audit) {}

    /**
     * @param  string  $rule  by which rule
     *
     * @throws ValidationException when the person is not in the project
     */
    public function hand(ServiceRequest $request, ServiceQueue|User $to, string $rule, User $actor): void
    {
        DB::transaction(function () use ($request, $to, $rule, $actor): void {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            $queue = $to instanceof ServiceQueue ? $to : null;
            $person = $to instanceof User ? $to->id : null;
            if ($queue !== null) {
                $locked->update(['service_queue_id' => $queue->id]);
            }
            $this->history->add($locked, 'handed', null, ['queue' => $queue?->name, 'who' => $person, 'rule' => $rule]);
            $this->audit->record('servicedesk.request_handed', $locked, ['queue_id' => $queue?->id, 'user_id' => $person], $actor);
            // In another queue nobody has it, so that somebody there takes it.
            $this->tasks->assign((string) $locked->issue_id, $person, $actor);
        }, 3);
    }
}
