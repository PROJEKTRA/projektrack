<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Automation\Happened;
use App\Automation\Woken;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Work\Contracts\Tasks;

/** What rules hear of requests (S-1911, S-1910). Their items are tasks: a request that waits for a project starts none. */
final readonly class RequestEvents
{
    public const string ARRIVED = 'servicedesk.arrived';

    public const string WARNING = 'servicedesk.target_warning';

    public const string MISSED = 'servicedesk.target_missed';

    public const string NOBODY = 'servicedesk.nobody';

    public const string WAITING = 'servicedesk.waiting';

    public function __construct(private Tasks $tasks, private QueueContents $queues, private CompanyDirectory $companies, private TenantContext $tenant) {}

    /** What rules wait for that watch whether the customer answers (S-2003). */
    public static function moves(string $requestId): string
    {
        return "servicedesk.moves:{$requestId}";
    }

    /** The request waits for the customer from now on, or no longer: rules that watched it look again, and others begin. */
    public function waits(ServiceRequest $request, CarbonInterface $at): void
    {
        event(new Woken(self::moves($request->id)));
        $request->public_status !== 'waiting' || $this->raise(self::WAITING, $request, $at);
    }

    /**
     * @param  CarbonInterface  $at  when it happened, also when the scheduler comes by later
     * @param  string|null  $clock  the kind of the clock it is about
     */
    public function raise(string $trigger, ServiceRequest $request, CarbonInterface $at, ?string $clock = null): void
    {
        $task = $request->unplaced() ? null : $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id] ?? null;
        if ($task === null) {
            return;
        }
        event(new Happened($trigger, $task['id'], $task['project_id'], null, [
            ...($clock === null ? [] : ['target' => $clock]), 'priority' => $task['priority'], 'kind' => (string) $request->request_type_id, 'queue' => $this->queues->of($request),
        ], [
            'request.number' => $request->label(), 'request.customer' => $this->companies->names([$request->company_id])[$request->company_id] ?? '',
            ...(in_array($clock, ServiceClock::KINDS, true) ? ['request.target' => (string) __("servicedesk:clock.{$clock}", [], $this->tenant->current()->default_locale)] : []),
        ], ['customer' => [$request->company_id]], at: $at->toImmutable()->utc()->toIso8601String()));
    }
}
