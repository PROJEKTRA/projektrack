<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\Tasks;

/**
 * Hands requests to the deputy of who is away (S-1914): at the start those whose target ends before the return, later
 * whatever comes in. What stays is not lost, the deputy reads of it. Nothing goes back by itself.
 */
final readonly class Handover
{
    public function __construct(private Covers $covers, private Tasks $tasks, private Robot $robot, private History $history, private Notices $notices, private RequestEvents $events, private AuditLog $audit, private TenantContext $tenant) {}

    /** Who is away since today, and who is back or has another deputy. */
    public function scan(): void
    {
        $away = array_filter($this->covers->today(), fn (array $a): bool => $a['deputy'] !== null);
        foreach (ServiceCover::query()->whereNull('ended_at')->get() as $cover) {
            $now = $away[$cover->user_id] ?? null;
            if ($now === null || $now['deputy'] !== $cover->deputy_id) {
                $cover->update(['ended_at' => now()]);

                continue;
            }
            unset($away[$cover->user_id]);
            if ($now['until'] !== $cover->until->toDateString()) {
                $cover->update(['until' => $now['until']]);
                $this->begin($cover);
            }
        }
        foreach ($away as $id => $now) {
            $this->begin(ServiceCover::query()->create(['user_id' => $id, 'deputy_id' => $now['deputy'], 'until' => $now['until']]));
        }
    }

    /** Somebody who is away was given a request, or a customer wrote about one. Whoever takes one while away keeps it. */
    public function pass(ServiceRequest $request, ?User $actor): void
    {
        $holder = $request->unplaced() || $request->public_status === 'solved' ? null : $this->holder($request);
        if ($holder === null || $holder === $actor?->id || ($this->covers->today([$holder])[$holder]['deputy'] ?? null) === null) {
            return;
        }
        $cover = ServiceCover::query()->whereNull('ended_at')->where('user_id', $holder)->first();
        // Before the scheduler has come by on the first day it hands over what there is.
        $cover === null || $this->hand($request, $cover, false);
    }

    /** @return array{count: int, names: list<string>}|null what a person who is back can take again */
    public function offer(User $user): ?array
    {
        $open = $this->open($user);

        return $open === [] ? null : ['count' => count($open), 'names' => array_values(array_unique(array_column($open, 'name')))];
    }

    /** One click of who is back: all of them again, or they stay where they are. */
    public function settle(User $user, bool $take): int
    {
        $taken = 0;
        foreach ($this->open($user) as $row) {
            DB::transaction(function () use ($row, $user, $take, &$taken): void {
                $request = ServiceRequest::query()->lockForUpdate()->findOrFail($row['handover']->service_request_id);
                $row['handover']->update(['settled_at' => now()]);
                if (! $take || $this->holder($request) !== $row['deputy']) {
                    return;
                }
                try {
                    $this->tasks->assign((string) $request->issue_id, $user->id, $user);
                    $this->history->add($request, 'taken_back', $user);
                    $taken++;
                } catch (ValidationException) {
                    // No longer in the project: it stays with the deputy.
                }
            }, 3);
        }

        return $taken;
    }

    /** @return list<array{handover: ServiceHandover, deputy: string, name: string}> of an absence that is over: open, and still with the deputy */
    private function open(User $user): array
    {
        if (ServiceCover::query()->where('user_id', $user->id)->whereNull('ended_at')->exists()) {
            return [];
        }
        $covers = ServiceCover::query()->where('user_id', $user->id)->pluck('deputy_id', 'id');
        $names = People::names($covers->values()->all());
        $rows = ServiceHandover::query()->whereIn('service_cover_id', $covers->keys())->where('taken', true)->whereNull('settled_at')->orderBy('id')->get();
        $requests = $this->unsolved()->whereIn('id', $rows->pluck('service_request_id'))->get()->keyBy('id');
        $tasks = $this->tasks->facts(Lists::strings($requests->pluck('issue_id')));
        $open = [];
        foreach ($rows as $row) {
            $deputy = $covers->get($row->service_cover_id);
            if (is_string($deputy) && ($tasks[(string) $requests->get($row->service_request_id)?->issue_id]['assignee_id'] ?? null) === $deputy) {
                $open[] = ['handover' => $row, 'deputy' => $deputy, 'name' => $names[$deputy] ?? ''];
            }
        }

        return $open;
    }

    private function begin(ServiceCover $cover): void
    {
        $requests = $this->unsolved()->whereIn('issue_id', $this->tasks->matching(['assignee' => $cover->user_id]))->orderBy('id')->get();
        // The end of the last day away, by the clock of the company.
        $back = CarbonImmutable::parse($cover->until->toDateString(), $this->tenant->current()->timezone)->addDay()->utc();
        $due = Lists::strings(ServiceClock::query()->whereIn('service_request_id', $requests->pluck('id'))->whereIn('kind', ServiceClock::KINDS)->whereNull('ended_at')->where('due_at', '<', $back)->pluck('service_request_id'));
        $here = $this->covers->today([$cover->deputy_id]) === [];
        $moved = $stayed = 0;
        foreach ($requests as $request) {
            try {
                // What nobody can stand in for is told also when it is not urgent.
                if (in_array($request->id, $due, true) || $this->deputy($request, $cover) === null) {
                    $this->hand($request, $cover, true) && $moved++;
                } else {
                    $stayed++;
                }
            } catch (\Throwable $e) {
                // One request does not hold up the others.
                report($e);
            }
        }
        if ($here && $moved + $stayed > 0) {
            $names = People::names([$cover->user_id]);
            User::query()->findOrFail($cover->deputy_id)->notify(new StaffNotice('covering', null, [
                'name' => $names[$cover->user_id] ?? '', 'until' => $cover->until->toDateString(), 'count' => $moved + $stayed, 'moved' => $moved,
            ], $stayed > 0 ? "assignee={$cover->user_id}" : 'queue=mine'));
        }
    }

    /** @return bool whether the deputy has it now */
    private function hand(ServiceRequest $request, ServiceCover $cover, bool $quiet): bool
    {
        return DB::transaction(function () use ($request, $cover, $quiet): bool {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($this->holder($locked) !== $cover->user_id) {
                return false;
            }
            $deputy = $this->deputy($locked, $cover);
            if ($deputy === null) {
                $row = ServiceHandover::query()->firstOrCreate(['service_cover_id' => $cover->id, 'service_request_id' => $locked->id], ['taken' => false]);
                $row->wasRecentlyCreated && DB::afterCommit(fn () => $this->notices->uncovered($locked, $cover->user_id));

                return false;
            }
            $here = $this->covers->today([$deputy->id]) === [];
            // Away as well: no chain of deputies, a rule gives it out anew.
            $this->history->add($locked, $here ? 'covered' : 'uncovered', null, ['who' => $deputy->id, 'for' => $cover->user_id]);
            $this->audit->record('servicedesk.request_covered', $locked, ['user_id' => $here ? $deputy->id : null, 'for' => $cover->user_id], $this->robot->account());
            if ($here) {
                ServiceHandover::query()->updateOrCreate(['service_cover_id' => $cover->id, 'service_request_id' => $locked->id], ['taken' => true, 'settled_at' => null]);
            }
            $this->tasks->assign((string) $locked->issue_id, $here ? $deputy->id : null, $this->robot->account(), $quiet);
            $here || DB::afterCommit(fn () => $this->events->raise(RequestEvents::ARRIVED, $locked, now()));

            return $here;
        }, 3);
    }

    /** The deputy, when the person may work on the request. */
    private function deputy(ServiceRequest $request, ServiceCover $cover): ?User
    {
        return $this->covers->able([$cover->deputy_id], (string) $request->project_id)[0] ?? null;
    }

    private function holder(ServiceRequest $request): ?string
    {
        return $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id]['assignee_id'] ?? null;
    }

    /** @return Builder<ServiceRequest> */
    private function unsolved(): Builder
    {
        return ServiceRequest::query()->where('public_status', '!=', 'solved')->where('task_gone', false)->whereNotNull('issue_id');
    }
}
