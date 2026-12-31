<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Automation\Woken;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Work\Contracts\Tasks;

/**
 * The clocks of a request: time to the first reply and to the solution (S-1899, S-1900). They are counted from what is
 * stored, never ticked (ADR-0007, point 13). Whatever changes a request calls follow(); the scheduler calls scan().
 *
 * A clock runs, stands still while the request waits, or has ended. A stop in the last minute of the target meets it.
 * A miss stays.
 *
 * @phpstan-import-type Agreement from Targets
 *
 * @phpstan-type Clock array{kind: string, state: string, target_minutes: int|null, used_minutes: int, left_minutes: int|null, due_at: string|null, missed_at: string|null, ended_at: string|null}
 * @phpstan-type Next array{kind: string, state: string, due_at: string|null, left_minutes: int|null, missed_at: string|null}
 */
final readonly class Clocks
{
    public function __construct(private Targets $targets, private Hours $hours, private Tasks $tasks, private Desk $desk, private Notices $notices, private History $history, private RequestEvents $events, private DeskOpen $open) {}

    /** From its arrival, by what is agreed now; without an agreement there is no clock. */
    public function start(ServiceRequest $request): void
    {
        DB::transaction(function () use ($request): void {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            $package = $this->task($locked)['work_package_id'] ?? null;
            $locked->update(['contract_id' => $this->targets->contractOf($package)]);
            $agreement = $this->targets->agreed($locked, $package);
            if ($agreement !== null) {
                $this->count($locked, $agreement);
            }
        }, 3);
        $this->follow($request->refresh());
    }

    /**
     * Its task got another package. Only another contract changes the targets a request arrived with, and they stay
     * where nothing fits any more.
     *
     * @param  bool  $later  not the first project: what was used until now stays as it is counted
     */
    public function changed(ServiceRequest $request, bool $later = true): void
    {
        DB::transaction(function () use ($request, $later): void {
            [$locked, $clocks] = $this->locked($request->id);
            $package = $this->task($locked)['work_package_id'] ?? null;
            $contract = $this->targets->contractOf($package);
            if ($contract === $locked->contract_id) {
                return;
            }
            $locked->update(['contract_id' => $contract]);
            $before = $locked->agreement;
            $agreement = $this->targets->agreed($locked, $package);
            $own = array_filter([$before['scope'] ?? '', $agreement['scope'] ?? ''], fn (string $scope): bool => str_starts_with($scope, 'contract:'));
            if ($agreement === null || ($before['scope'] ?? null) === $agreement['scope'] || $own === []) {
                return;
            }
            if ($before === null || ! $later) {
                // The first contract says by what a request is counted from its arrival.
                $this->agreed($locked, $agreement);
                $this->count($locked, $agreement);

                return;
            }
            $locked->update(['agreement' => $agreement]);
            $this->agreed($locked, $agreement);
            foreach ($clocks as $clock) {
                $this->swap($locked, $clock, $this->time($before['hours_id']), $this->time($agreement['hours_id']), $before);
                $clock->service_hours_id = $agreement['hours_id'];
                $this->keep($locked, $clock);
            }
        }, 3);
        $this->follow($request->refresh());
    }

    /** Brings the clocks to where the request is now. */
    public function follow(ServiceRequest $request): void
    {
        if ($request->agreement !== null) {
            DB::transaction(fn () => $this->followed($request->id), 3);
        }
    }

    /**
     * What ran out or is about to, told once. It counts from when it was due, also when nobody looked for hours.
     *
     * @param  bool  $all  every clock that runs is counted anew: the calendar can have changed
     * @param  bool  $summary  one notice for all of it, however few there are
     */
    public function scan(bool $all = false, bool $summary = false): void
    {
        $now = ServiceTime::whole(now());
        $due = $all ? ServiceClock::query()->whereNotNull('started_at')->distinct()->pluck('service_request_id') : ServiceClock::query()->whereNull('missed_at')->where(fn (Builder $q) => $q->where('due_at', '<', $now)->orWhere(fn (Builder $w) => $w->whereNull('warned_at')->where('warn_at', '<=', $now)))
            ->distinct()->pluck('service_request_id');
        // After the module was off much can be late at once.
        $this->notices->together(function () use ($due, $now): void {
            foreach ($due as $id) {
                try {
                    DB::transaction(function () use ($id, $now): void {
                        [$request, $clocks] = $this->followed(is_string($id) ? $id : '');
                        foreach ($clocks as $clock) {
                            if ($clock->warned_at === null && $clock->warn_at !== null && $now >= $clock->warn_at) {
                                $clock->fill(['warned_at' => $clock->warn_at, 'warn_at' => null]);
                                $this->keep($request, $clock);
                            }
                        }
                    }, 3);
                } catch (\Throwable $e) {
                    // One request does not hold up the others.
                    report($e);
                }
            }
        }, $summary);
    }

    /**
     * Statuses were marked as those in which the time stands still, or no longer are. It counts from now on for the
     * requests that are in them.
     *
     * @param  array<string, bool>  $pauses  by "workflow|status"
     */
    public function marked(array $pauses): void
    {
        if ($pauses === []) {
            return;
        }
        ServiceRequest::query()->whereNotNull('issue_id')->where('task_gone', false)->where('public_status', '!=', 'solved')->chunkById(500, function (Collection $requests) use ($pauses): void {
            $tasks = $this->tasks->facts(array_values($requests->map(fn (ServiceRequest $r): string => (string) $r->issue_id)->all()));
            foreach ($requests as $request) {
                $task = $tasks[(string) $request->issue_id] ?? null;
                $still = $task === null ? null : $pauses["{$task['workflow_id']}|{$task['status']}"] ?? null;
                if ($still !== null) {
                    $this->history->add($request, $still ? 'time_stops' : 'time_goes_on', null, ['pauses' => $still]);
                    $this->follow($request);
                }
            }
        });
    }

    /** Hours of service were changed: what runs was counted by those of before until now, and is by the new ones from now on. */
    public function hoursChanged(ServiceHours $hours, ServiceTime $before): void
    {
        $after = $this->hours->time($hours);
        foreach (ServiceClock::query()->where('service_hours_id', $hours->id)->whereNotNull('started_at')->distinct()->pluck('service_request_id') as $id) {
            [$request, $clocks] = $this->locked(is_string($id) ? $id : '');
            foreach ($clocks as $clock) {
                if ($clock->started_at !== null && $request->agreement !== null) {
                    $this->swap($request, $clock, $before, $after, $request->agreement);
                    $this->keep($request, $clock);
                }
            }
        }
    }

    /**
     * What staff read of it: where the targets come from, and how far each clock is. No customer is told.
     *
     * @return array{from: string, contract: string|null, replied: bool, clocks: list<Clock>}|null
     */
    public function of(ServiceRequest $request): ?array
    {
        if ($request->agreement === null) {
            return null;
        }
        $clocks = ServiceClock::query()->where('service_request_id', $request->id)->whereIn('kind', ServiceClock::KINDS)->orderBy('kind')->get();
        $time = $this->time($request->agreement['hours_id']);

        return [
            'from' => explode(':', $request->agreement['scope'])[0], 'contract' => $request->agreement['number'], 'replied' => $this->firstReply($request) !== null,
            'clocks' => array_values($clocks->map(function (ServiceClock $c) use ($time): array {
                $used = $c->used_minutes + ($c->started_at === null ? 0 : $time->minutes($c->started_at, now()));

                return ['kind' => $c->kind, 'state' => $c->state(), 'target_minutes' => $c->target_minutes, 'used_minutes' => $used, 'left_minutes' => $c->target_minutes === null ? null : max(0, $c->target_minutes - $used), 'due_at' => $c->due_at?->toIso8601String(), 'missed_at' => $c->missed()?->toIso8601String(), 'ended_at' => $c->ended_at?->toIso8601String()];
            })->all()),
        ];
    }

    /**
     * The clock of each request that matters next: the first that is due, else one that stands still.
     *
     * @param  list<string>  $ids
     * @return array<string, Next> by request
     */
    public function next(array $ids): array
    {
        $next = [];
        $times = [];
        $clocks = ServiceClock::query()->whereIn('service_request_id', $ids)->whereIn('kind', ServiceClock::KINDS)->whereNull('ended_at')->whereNotNull('target_minutes')->get()
            ->sortBy(fn (ServiceClock $c): array => [$c->due_at === null ? 1 : 0, $c->due_at?->getTimestamp(), $c->kind]);
        foreach ($clocks as $c) {
            if (! isset($next[$c->service_request_id])) {
                $missed = $c->missed();
                $time = $times[$c->service_hours_id] ??= $this->time($c->service_hours_id);
                $next[$c->service_request_id] = ['kind' => $c->kind, 'state' => $c->state(), 'due_at' => $c->due_at?->toIso8601String(), 'left_minutes' => $c->due_at === null || $missed !== null ? null : $time->minutes(now(), $c->due_at), 'missed_at' => $missed?->toIso8601String()];
            }
        }

        return $next;
    }

    /** Minutes of service a clock has used by now. */
    public function usedNow(ServiceClock $clock): int
    {
        return $clock->used_minutes + ($clock->started_at === null ? 0 : $this->time($clock->service_hours_id)->minutes($clock->started_at, now()));
    }

    /**
     * When the time of these clocks stood still, and why (S-1907).
     *
     * @param  Collection<int, ServiceClock>  $clocks
     * @return array<string, list<array{why: string, status: string|null, from: string, to: string|null}>> by clock
     */
    public function stops(Collection $clocks): array
    {
        $events = ServiceEvent::query()->whereIn('service_request_id', $clocks->pluck('service_request_id'))->orderBy('happened_at')->orderBy('id')->get()->groupBy('service_request_id');
        $stops = [];
        foreach ($clocks as $clock) {
            $still = null;
            foreach ($this->turns($events[$clock->service_request_id] ?? []) as [$at, $state, , $why, $status]) {
                if ($clock->ended_at !== null && $at >= $clock->ended_at) {
                    break;
                }
                if ($still !== null && [$still['why'], $still['status']] !== [$why, $status]) {
                    $stops[$clock->id][] = [...$still, 'to' => $at->toIso8601String()];
                    $still = null;
                }
                if ($state === 'paused' && $why !== null) {
                    $still ??= ['why' => $why, 'status' => $status, 'from' => $at->toIso8601String(), 'to' => null];
                }
            }
            if ($still !== null) {
                $stops[$clock->id][] = [...$still, 'to' => $clock->ended_at?->toIso8601String()];
            }
        }

        return $stops;
    }

    /** What wakes a rule that waits while the time of a request stands still. */
    public static function goesOn(string $requestId): string
    {
        return "servicedesk:clock:{$requestId}";
    }

    /** How many minutes a clock had used at a moment not long ago. */
    public function used(ServiceRequest $request, string $kind, string $at): int
    {
        $clock = ServiceClock::query()->where('service_request_id', $request->id)->where('kind', $kind)->first();
        if ($clock === null) {
            return 0;
        }
        $time = $this->time($clock->service_hours_id);
        $at = CarbonImmutable::parse($at);

        return max(0, $clock->used_minutes + ($clock->started_at === null ? 0 : $time->minutes($clock->started_at, now())) - $time->minutes($at, now()));
    }

    /** When a clock comes to so many used minutes, also when it has already; null while it stands still, false when it has ended. */
    public function reaches(ServiceRequest $request, string $kind, int $used): CarbonImmutable|false|null
    {
        $clock = ServiceClock::query()->where('service_request_id', $request->id)->where('kind', $kind)->first();
        if ($clock === null || $clock->ended_at !== null) {
            return false;
        }
        if ($clock->used_minutes >= $used) {
            return ServiceTime::whole(now());
        }

        return $clock->started_at === null ? null : $this->time($clock->service_hours_id)->due($clock->started_at, $used - $clock->used_minutes);
    }

    /**
     * The clocks anew from the arrival, with every reply and pause until now.
     *
     * @param  Agreement  $agreement
     */
    private function count(ServiceRequest $request, array $agreement): void
    {
        $request->update(['agreement' => $agreement]);
        $time = $this->time($agreement['hours_id']);
        $reply = $this->firstReply($request);
        $turns = $this->turns(ServiceEvent::query()->where('service_request_id', $request->id)->orderBy('happened_at')->orderBy('id')->get());
        foreach ([...ServiceClock::KINDS, ServiceClock::NOBODY] as $kind) {
            $clock = ServiceClock::query()->firstOrNew(['service_request_id' => $request->id, 'kind' => $kind]);
            $clock->fill(['service_hours_id' => $agreement['hours_id'], 'target_minutes' => $this->target($request, $kind), 'used_minutes' => 0, 'started_at' => ServiceTime::whole($request->arrived_at), 'warned_at' => null, 'missed_at' => null, 'ended_at' => null]);
            foreach ($turns as [$at, $state, $held]) {
                if ($kind !== 'reply' || $reply === null || $at < $reply) {
                    $this->turn($clock, $time, $kind === ServiceClock::NOBODY && $held ? 'ended' : $state, $agreement, $at);
                }
            }
            if ($kind === 'reply' && $reply !== null) {
                $this->turn($clock, $time, 'ended', $agreement, $reply);
            }
            $this->keep($request, $clock);
        }
    }

    /** @return array{0: ServiceRequest, 1: list<ServiceClock>} */
    private function followed(string $id): array
    {
        [$request, $clocks] = $this->locked($id);
        $agreement = $request->agreement;
        if ($agreement === null) {
            return [$request, []];
        }
        $now = ServiceTime::whole(now());
        $task = $this->task($request);
        $state = match (true) {
            $request->public_status === 'solved' => 'ended',
            $request->public_status === 'waiting', $request->said_solved_at !== null, $task !== null && $this->desk->pauses($task['workflow_id'], $task['status']) => 'paused',
            default => 'running',
        };
        foreach ($clocks as $clock) {
            // The first reply is given once; somebody can give a request back.
            $ended = match ($clock->kind) {
                'reply' => $clock->ended_at !== null || $this->firstReply($request) !== null,
                ServiceClock::NOBODY => ($task['assignee_id'] ?? null) !== null,
                default => false,
            };
            $this->turn($clock, $this->time($clock->service_hours_id), $ended ? 'ended' : $state, $agreement, $now, $this->target($request, $clock->kind));
            $this->keep($request, $clock);
        }

        return [$request, $clocks];
    }

    /**
     * Takes a clock from the state it is in to another one, at this moment.
     *
     * @param  Agreement  $agreement
     */
    private function turn(ServiceClock $clock, ServiceTime $time, string $state, array $agreement, CarbonImmutable $at, int|false|null $target = false): void
    {
        $at = ServiceTime::whole($at);
        // By the calendar of today: a day off can have been added since.
        $this->plan($clock, $time, $agreement);
        if ($clock->due_at !== null && $at > $clock->due_at) {
            // Nobody looked in between: the warning keeps its own time.
            $clock->warned_at ??= $clock->warn_at;
            $clock->missed_at ??= $clock->due_at;
        }
        if ($clock->started_at !== null && $state !== 'running') {
            $clock->used_minutes += $time->minutes($clock->started_at, $at);
            $clock->started_at = null;
        }
        if ($clock->started_at === null && $state === 'running') {
            $clock->started_at = $at;
        }
        $clock->ended_at = $state === 'ended' ? $clock->ended_at ?? $at : null;
        // A miss keeps the target that was missed.
        if ($target !== false && $state !== 'ended' && $clock->missed_at === null) {
            $clock->target_minutes = $target;
        }
        $this->plan($clock, $time, $agreement);
        if ($clock->due_at !== null && $at > $clock->due_at) {
            // Less time than was used already: missed from the change on, not before it.
            $clock->missed_at ??= $at;
            $clock->due_at = $clock->missed_at;
        }
    }

    /**
     * @param  Agreement  $agreement  of before
     */
    private function swap(ServiceRequest $request, ServiceClock $clock, ServiceTime $before, ServiceTime $after, array $agreement): void
    {
        $now = ServiceTime::whole(now());
        if ($clock->started_at !== null) {
            $this->turn($clock, $before, 'paused', $agreement, $now);
            $this->turn($clock, $after, 'running', $request->agreement ?? $agreement, $now);
        }
    }

    /**
     * When it is due and when it warns, from what is left. A clock that was missed keeps that moment.
     *
     * @param  Agreement  $agreement
     */
    private function plan(ServiceClock $clock, ServiceTime $time, array $agreement): void
    {
        [$clock->due_at, $clock->warn_at] = [null, null];
        if ($clock->started_at === null || $clock->target_minutes === null) {
            return;
        }
        $clock->due_at = $clock->missed_at ?? $time->due($clock->started_at, max(0, $clock->target_minutes - $clock->used_minutes));
        if ($clock->missed_at === null && $clock->warned_at === null && $clock->kind !== ServiceClock::NOBODY) {
            // The share of the time in whole minutes, upwards.
            $warn = intdiv($clock->target_minutes * $agreement['warn_percent'] + 99, 100);
            $clock->warn_at = $time->due($clock->started_at, max(0, $warn - $clock->used_minutes));
        }
    }

    /** Stores a clock; a miss nobody was told of is told, once. The history says how much was used until it ended. */
    private function keep(ServiceRequest $request, ServiceClock $clock): void
    {
        $new = $clock->missed_at !== null && $clock->isDirty('missed_at');
        $warned = $clock->warned_at !== null && $clock->isDirty('warned_at');
        $ended = $clock->ended_at !== null && $clock->isDirty(['ended_at', 'used_minutes']) && $clock->kind !== ServiceClock::NOBODY;
        $on = $clock->exists && $clock->started_at !== null && $clock->getOriginal('started_at') === null;
        $clock->save();
        $on && event(new Woken(self::goesOn($request->id)));
        if ($ended && $clock->target_minutes !== null) {
            $this->history->add($request, 'target_ended', null, ['target' => $clock->kind, 'used' => $clock->used_minutes, 'of' => $clock->target_minutes], $clock->ended_at);
        }
        if ($warned) {
            // Of two that passed while nobody looked, people hear of the later one.
            $this->tell($request, $clock, 'warning', ! $new);
        }
        if ($new) {
            $this->tell($request, $clock, 'missed');
        }
    }

    /** @param Agreement $agreement */
    private function agreed(ServiceRequest $request, array $agreement): void
    {
        $this->history->add($request, 'agreed', null, ['from' => explode(':', $agreement['scope'])[0], 'contract' => $agreement['number']]);
    }

    private function tell(ServiceRequest $request, ServiceClock $clock, string $what, bool $people = true): void
    {
        $at = $what === 'missed' ? $clock->missed_at : $clock->warned_at;
        $nobody = $clock->kind === ServiceClock::NOBODY;
        $this->history->add($request, $nobody ? 'nobody' : "target_{$what}", null, [...($nobody ? [] : ['target' => $clock->kind]), 'of' => $clock->target_minutes], $at);
        if (! $this->open->tells()) {
            return;
        }
        $this->events->raise($nobody ? RequestEvents::NOBODY : ($what === 'missed' ? RequestEvents::MISSED : RequestEvents::WARNING), $request, $at ?? now(), $clock->kind);
        if ($people && ! $nobody) {
            // Not before it is stored: a second try of the transaction would tell it twice.
            DB::afterCommit(fn () => $this->notices->target($request, "target_{$clock->kind}_{$what}"));
        }
    }

    /** @return array{0: ServiceRequest, 1: list<ServiceClock>} whoever comes second waits here and then reads what the first one stored */
    private function locked(string $id): array
    {
        return [ServiceRequest::query()->lockForUpdate()->findOrFail($id), array_values(ServiceClock::query()->where('service_request_id', $id)->orderBy('kind')->lockForUpdate()->get()->all())];
    }

    /**
     * When the time of a request stood still, went on and ended, whether somebody had it, and why it stood still, from its history.
     *
     * @param  iterable<ServiceEvent>  $events  of one request, in their order
     * @return list<array{0: CarbonImmutable, 1: string, 2: bool, 3: string|null, 4: string|null}>
     */
    private function turns(iterable $events): array
    {
        $turns = [];
        [$public, $said, $pauses, $gone, $held, $status] = ['received', false, false, false, false, null];
        foreach ($events as $event) {
            $still = $event->data['pauses'] ?? null;
            $public = $event->kind === 'public_status' ? $event->data['to'] ?? $public : $public;
            $said = match ($event->kind) {
                'said_solved' => true,
                'said_again', 'status' => false,
                default => $said,
            };
            $pauses = is_bool($still) ? $still : $pauses;
            $status = $event->kind === 'status' && is_string($event->data['status'] ?? null) ? $event->data['status'] : $status;
            $gone = $event->kind === 'task_gone' || ($gone && ! in_array($event->kind, ['task_back', 'placed'], true));
            $held = match ($event->kind) {
                'taken' => ($event->data['who'] ?? null) !== null,
                'task_gone', 'placed' => false,
                default => $held,
            };
            $why = match (true) {
                $public === 'solved' => null,
                $public === 'waiting' => 'waiting',
                $said => 'said_solved',
                $pauses && ! $gone => 'status',
                default => null,
            };
            $turns[] = [CarbonImmutable::instance($event->happened_at), $public === 'solved' ? 'ended' : ($why === null ? 'running' : 'paused'), $held, $why, $why === 'status' ? $status : null];
        }

        return $turns;
    }

    private function firstReply(ServiceRequest $request): ?CarbonImmutable
    {
        $first = ServiceMessage::query()->where('service_request_id', $request->id)->where('side', 'staff')->whereNull('rule')->orderBy('written_at')->first();

        return $first === null ? null : CarbonImmutable::instance($first->written_at);
    }

    private function target(ServiceRequest $request, string $kind): ?int
    {
        if ($kind === ServiceClock::NOBODY) {
            return $request->agreement['nobody_minutes'] ?? null;
        }

        return $request->agreement['targets'][$this->priority($request)][$kind] ?? null;
    }

    private function priority(ServiceRequest $request): string
    {
        return $this->task($request)['priority'] ?? RequestType::query()->find($request->request_type_id)->priority ?? 'normal';
    }

    /** @return array{id: string, key: string, title: string, project_id: string, workflow_id: string, status: string, status_name: string, category: string, priority: string, assignee_id: string|null, assignee: string|null, work_package_id: string|null}|null */
    private function task(ServiceRequest $request): ?array
    {
        return $request->issue_id === null ? null : $this->tasks->facts([$request->issue_id])[$request->issue_id] ?? null;
    }

    private function time(string $hoursId): ServiceTime
    {
        return $this->hours->time(ServiceHours::query()->findOrFail($hoursId));
    }
}
