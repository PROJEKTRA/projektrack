<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\Permissions;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ContractHours;
use Modules\Work\Contracts\Tasks;

/**
 * Requests as staff see them. A request with a task is seen by whoever sees its project; one without has no project
 * to protect it and is seen only by who works on requests (ADR-0012).
 *
 * @phpstan-import-type Next from Clocks
 */
final readonly class RequestReader
{
    public const string VIEW = 'servicedesk.view_queues';

    public const string AGENT = 'servicedesk.agent';

    public const string REPLY = 'servicedesk.reply_public';

    public function __construct(private Tasks $tasks, private CompanyDirectory $companies, private Permissions $permissions, private Desk $desk, private History $history, private PortalAccounts $accounts, private Clocks $clocks, private Covers $covers, private Targets $targets, private ContractHours $hours) {}

    /** @return Builder<ServiceRequest> every request the person sees: all lists, numbers and ways from one to the next start here */
    public function seen(User $user): Builder
    {
        $projects = $this->tasks->projectIds($user);
        $agent = $this->permissions->allows($user, self::AGENT);

        return ServiceRequest::query()->where(fn (Builder $any) => $any
            ->where(function (Builder $placed) use ($projects): void {
                $placed->whereNotNull('issue_id')->where('task_gone', false);
                $projects === null || $placed->whereIn('project_id', $projects);
            })
            ->when($agent, fn (Builder $q) => $q->orWhere(RequestFilter::unplaced(...))));
    }

    public function find(string $id, User $user): ServiceRequest
    {
        $request = ServiceRequest::query()->find($id) ?? abort(404);
        $seen = $request->unplaced() ? $this->permissions->allows($user, self::AGENT) : $this->tasks->may($user, 'work.view', (string) $request->project_id);
        abort_unless($seen, 404);

        return $request;
    }

    /**
     * @param  iterable<ServiceRequest>  $requests
     * @return list<array{id: string, number: string, subject: string, company: string, requester: string, public_status: string, arrived_at: string, task: array{id: string, key: string, status: string, assignee: string|null, project_id: string}|null, type: string|null, priority: string, clock: Next|null}>
     */
    public function rows(iterable $requests): array
    {
        $list = [];
        foreach ($requests as $request) {
            $list[] = $request;
        }
        $companies = $this->companies->names(array_values(array_unique(array_map(fn (ServiceRequest $r): string => $r->company_id, $list))));
        $names = People::names(array_map(fn (ServiceRequest $r): ?string => $r->requester_id, $list));
        $tasks = $this->tasks->facts(array_values(array_filter(array_map(fn (ServiceRequest $r): ?string => $r->unplaced() ? null : $r->issue_id, $list))));
        $types = RequestType::query()->whereIn('id', array_filter(array_map(fn (ServiceRequest $r): ?string => $r->request_type_id, $list)))->get()->keyBy('id');

        $clocks = $this->clocks->next(array_map(fn (ServiceRequest $r): string => $r->id, $list));

        return array_map(function (ServiceRequest $r) use ($companies, $names, $tasks, $types, $clocks): array {
            $task = $tasks[(string) $r->issue_id] ?? null;

            return [
                'id' => $r->id, 'number' => $r->label(), 'subject' => $r->subject, 'company' => $companies[$r->company_id] ?? '', 'requester' => $names[(string) $r->requester_id] ?? $r->requester_name ?? '',
                'public_status' => $r->public_status, 'arrived_at' => $r->arrived_at->toIso8601String(), 'type' => $r->request_type_id === null ? null : $this->desk->text($types->get($r->request_type_id)->name ?? null),
                'task' => $task === null ? null : ['id' => $task['id'], 'key' => $task['key'], 'status' => $task['status_name'], 'assignee' => $task['assignee'], 'project_id' => $task['project_id']],
                'priority' => $task['priority'] ?? $types->get((string) $r->request_type_id)->priority ?? 'normal', 'clock' => $clocks[$r->id] ?? null,
            ];
        }, $list);
    }

    /**
     * Everything of a request for staff; the messages say how the customer reads the name of who wrote.
     *
     * @return array<string, mixed>
     */
    public function details(ServiceRequest $request, User $user): array
    {
        [$address] = $this->accounts->recipient($request);
        $task = $request->unplaced() ? null : $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id] ?? null;

        return [
            ...$this->rows([$request])[0],
            'company_id' => $request->company_id, 'contact_id' => $request->contact_id, 'channel' => $request->channel, 'entered_by' => People::names([$request->entered_by])[(string) $request->entered_by] ?? null, 'answers' => array_map(fn (array $a): array => ['label' => $a['label'], 'value' => $a['value']], $request->answers ?? []),
            'only_requester' => $request->only_requester, 'solved_at' => $request->solved_at?->toIso8601String(), 'said_solved_at' => $request->said_solved_at?->toIso8601String(), 'follows' => $this->follows($request, $user),
            'messages' => $this->messages($request), 'mails_stopped' => $address !== null && MailStops::silent($address, $request->id), 'history' => $this->history->of($request),
            'hours' => $this->hours($task['work_package_id'] ?? null, $user),
            'time' => $this->tasks->time($task['id'] ?? null, $user), 'clocks' => $this->clocks->of($request),
            'steps' => $task === null ? [] : $this->tasks->steps($task['id'], $user),
            'staff_names' => $this->desk->settings()->staff_names, 'cover' => $this->cover($task['assignee_id'] ?? null),
            'may' => [
                'reply' => $this->permissions->allows($user, self::REPLY), 'place' => $request->unplaced() && $this->permissions->allows($user, self::AGENT),
                'contact' => $request->contact_id === null && $this->permissions->allows($user, self::AGENT),
                'take' => $task !== null && $task['assignee_id'] === null && $this->mayTake($task['project_id'], $user),
                'note' => $task !== null && $this->tasks->may($user, 'work.comment', $task['project_id']), 'remove' => $this->permissions->allows($user, 'servicedesk.portal.manage'),
                'attach' => $task !== null && $this->tasks->may($user, 'work.edit', $task['project_id']),
            ],
        ];
    }

    /** @return array{contract: string, periods: list<array<string, int|string|null>>|null, ask: string|null}|null hours of the contract the time of the request goes to, for staff only (S-1908) */
    private function hours(?string $packageId, User $user): ?array
    {
        $contract = $this->targets->contractOf($packageId);

        return $contract === null ? null : $this->hours->of($contract, $user);
    }

    /** @return array{until: string, deputy: string}|null who stands in for the person who has it; only until when, never why (S-1914) */
    private function cover(?string $assignee): ?array
    {
        $away = $assignee === null ? null : $this->covers->today([$assignee])[$assignee] ?? null;

        return ($away['deputy'] ?? null) === null ? null : ['until' => $away['until'], 'deputy' => People::names([$away['deputy']])[$away['deputy']] ?? ''];
    }

    /** @return array{id: string|null, number: string}|null the closed request this one is about; an address only for who sees it */
    private function follows(ServiceRequest $request, User $user): ?array
    {
        $before = $request->follows_id === null ? null : ServiceRequest::query()->find($request->follows_id);

        return $before === null ? null : ['id' => $this->seen($user)->whereKey($before->id)->exists() ? $before->id : null, 'number' => $before->label()];
    }

    /** Whoever works on requests takes one that nobody holds, by the same rights as on the page of the task. */
    public function mayTake(string $projectId, User $user): bool
    {
        return $this->permissions->allows($user, self::AGENT) && ($this->tasks->may($user, 'work.transition', $projectId) || $this->tasks->may($user, 'work.assign', $projectId));
    }

    /** @return list<array{id: string, side: string, author: string, body: string|null, removed_at: string|null, removed_by: string|null, at: string, files: list<array{id: string, name: string, bytes: int, scanned: bool}>}> */
    private function messages(ServiceRequest $request): array
    {
        $messages = $request->messages()->with('files')->get();
        $names = People::names([...$messages->pluck('author_id'), ...$messages->pluck('removed_by')]);

        return array_values($messages->map(fn (ServiceMessage $m): array => [
            'id' => $m->id, 'side' => $m->side, 'author' => $names[(string) $m->author_id] ?? $m->author_name ?? '', 'body' => $m->body,
            'removed_at' => $m->removed_at?->toIso8601String(), 'removed_by' => $names[(string) $m->removed_by] ?? null, 'at' => $m->written_at->toIso8601String(),
            'files' => array_values($m->files->filter(fn (StoredFile $f): bool => ! $f->isInfected())->map(MessageFiles::row(...))->all()),
        ])->all());
    }
}
