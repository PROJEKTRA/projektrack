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
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Contracts\Tasks;

/**
 * Which project the tasks of a customer go to (S-1994). A request without one waits for a person; it is never put
 * into a project by guess, because its time would land on an invoice.
 */
final readonly class Placing
{
    public function __construct(private ProjectDirectory $projects, private Tasks $tasks, private Robot $robot, private History $history, private Desk $desk, private Notices $notices, private AuditLog $audit, private Clocks $clocks, private Steps $steps) {}

    /**
     * Projects of the customer in which the person may make tasks, with their packages.
     *
     * @return list<array{id: string, name: string, packages: list<array{id: string, name: string}>}>
     */
    public function choices(string $companyId, User $user): array
    {
        $projects = array_values(array_filter($this->projects->active(), fn (array $p): bool => $p['company_id'] === $companyId && $this->tasks->may($user, 'work.create', $p['id'])));
        $outline = $this->projects->outline(array_column($projects, 'id'));

        return array_map(fn (array $p): array => ['id' => $p['id'], 'name' => "{$p['number']} {$p['name']}", 'packages' => array_map(fn (array $w): array => ['id' => $w['id'], 'name' => "{$w['code']} {$w['name']}"], $outline[$p['id']]['packages'])], $projects);
    }

    /** Where a new request goes by itself; when it cannot, it waits, and the project lead is told once. */
    public function auto(ServiceRequest $request): void
    {
        $places = ServicePlace::query()->where('company_id', $request->company_id)->whereIn('request_type_id', ['', (string) $request->request_type_id])->get()->keyBy('request_type_id');
        $place = $places->get((string) $request->request_type_id) ?? $places->get('');
        if ($place === null) {
            return;
        }
        // Also a project that belongs to another customer now: its time would land on the invoice of that one.
        if (! array_any($this->projects->active(), fn (array $p): bool => $p['id'] === $place->project_id && $p['company_id'] === $request->company_id)) {
            // Only whoever changes the row tells: two requests at once are one notice.
            if (ServicePlace::query()->whereKey($place->id)->whereNull('told_at')->update(['told_at' => now()]) === 1) {
                $this->notices->placeClosed($request, $place->project_id);
            }

            return;
        }
        try {
            $this->make($request, $place->project_id, $place->work_package_id, null);
        } catch (ValidationException) {
            // The project does not take it like this, for example without its package: a person decides.
        }
    }

    /** @throws ValidationException when the project is not one of this customer that the person may use */
    public function place(ServiceRequest $request, string $projectId, ?string $packageId, bool $remember, User $actor): void
    {
        $this->allowed($request->company_id, $projectId, $packageId, $actor);
        $this->make($request, $projectId, $packageId, $actor);
        if ($remember) {
            $this->remember($request->company_id, null, $projectId, $packageId, $actor);
        }
    }

    /** The place of a customer from now on, for all kinds of requests or for one; without a project there is none. */
    public function remember(string $companyId, ?string $typeId, ?string $projectId, ?string $packageId, User $actor): void
    {
        if ($projectId !== null) {
            $this->allowed($companyId, $projectId, $packageId, $actor);
        }
        DB::transaction(function () use ($companyId, $typeId, $projectId, $packageId, $actor): void {
            $key = ['company_id' => $companyId, 'request_type_id' => (string) $typeId];
            if ($projectId === null) {
                ServicePlace::query()->where($key)->delete();
            } else {
                ServicePlace::query()->updateOrCreate($key, ['project_id' => $projectId, 'work_package_id' => $packageId, 'told_at' => null]);
            }
            $this->audit->record('servicedesk.place_changed', ['companies', $companyId], ['request_type_id' => $typeId, 'project_id' => $projectId, 'work_package_id' => $packageId], $actor);
        });
    }

    private function allowed(string $companyId, string $projectId, ?string $packageId, User $actor): void
    {
        $project = array_find($this->choices($companyId, $actor), fn (array $p): bool => $p['id'] === $projectId)
            ?? throw ValidationException::withMessages(['project_id' => __('servicedesk:errors.project')]);
        if ($packageId !== null && ! in_array($packageId, array_column($project['packages'], 'id'), true)) {
            throw ValidationException::withMessages(['work_package_id' => __('servicedesk:errors.package')]);
        }
    }

    private function make(ServiceRequest $request, string $projectId, ?string $packageId, ?User $actor): void
    {
        $author = $this->robot->account();
        DB::transaction(function () use ($request, $projectId, $packageId, $actor, $author): void {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            if (! $locked->unplaced()) {
                throw ValidationException::withMessages(['project_id' => __('servicedesk:errors.placed')]);
            }
            $type = $locked->request_type_id === null ? null : RequestType::query()->find($locked->request_type_id);
            $fields = [];
            // Everybody in the project reads the task: answers only the requester may see stay in the request.
            foreach ($locked->only_requester ? [] : $locked->answers ?? [] as $answer) {
                if ($answer['field_id'] !== null && $answer['raw'] !== null) {
                    $fields[$answer['field_id']] = $answer['raw'];
                }
            }
            $task = $this->tasks->create($projectId, [
                // Everybody in the project reads the title of a task.
                'title' => $locked->only_requester ? $locked->neutral() : $locked->subject, 'issue_type_id' => $type?->issue_type_id, 'priority' => $type->priority ?? 'normal', 'work_package_id' => $packageId, 'fields' => $fields,
            ], $author);
            $facts = $this->tasks->facts([$task])[$task];
            // What the customer reads stays while the conversation is further than a new task, also when it is closed.
            $public = $locked->public_status === 'received' ? $this->desk->publicOf($facts['workflow_id'], $facts['status'], $facts['category']) : $locked->public_status;
            $again = $locked->issue_id !== null;
            $locked->update(['issue_id' => $task, 'project_id' => $projectId, 'task_gone' => false, 'public_status' => $public, 'solved_at' => $public === 'solved' ? $locked->solved_at ?? now() : null]);
            $this->history->add($locked, 'placed', $actor, ['project' => $this->projects->projects([$projectId])[$projectId]['name'] ?? '', 'task' => $facts['key'], 'issue_id' => $task, 'pauses' => $this->desk->pauses($facts['workflow_id'], $facts['status'])]);
            // On its arrival the time starts here; a person places what runs already.
            $actor === null ? $this->clocks->start($locked) : $this->clocks->changed($locked, $again);
        }, 3);
        // What is solved stays so, and so is its task.
        $request->refresh()->public_status === 'solved' && $this->steps->take($request, true);
        $request->refresh();
    }
}
