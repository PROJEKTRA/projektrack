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
use Modules\Work\Contracts\Tasks;

/**
 * Requests as staff see them. A request with a task is seen by whoever sees its project; one without has no project
 * to protect it and is seen only by who works on requests (ADR-0012).
 */
final readonly class RequestReader
{
    public const string VIEW = 'servicedesk.view_queues';

    public const string AGENT = 'servicedesk.agent';

    public const string REPLY = 'servicedesk.reply_public';

    public function __construct(private Tasks $tasks, private CompanyDirectory $companies, private Permissions $permissions, private Desk $desk, private History $history, private PortalAccounts $accounts) {}

    /** @return Builder<ServiceRequest> requests with a task the person sees */
    public function placed(User $user): Builder
    {
        $query = ServiceRequest::query()->whereNotNull('issue_id')->where('task_gone', false);
        $projects = $this->tasks->projectIds($user);

        return $projects === null ? $query : $query->whereIn('project_id', $projects);
    }

    /** @return Builder<ServiceRequest> requests that wait for a project */
    public function unplaced(): Builder
    {
        return ServiceRequest::query()->where(fn (Builder $q) => $q->whereNull('issue_id')->orWhere('task_gone', true));
    }

    public function find(string $id, User $user): ServiceRequest
    {
        $request = ServiceRequest::query()->find($id) ?? abort(404);
        abort_unless($this->sees($request, $user), 404);

        return $request;
    }

    public function sees(ServiceRequest $request, User $user): bool
    {
        return $request->unplaced() ? $this->permissions->allows($user, self::AGENT) : $this->tasks->may($user, 'work.view', (string) $request->project_id);
    }

    /**
     * @param  iterable<ServiceRequest>  $requests
     * @return list<array{id: string, number: string, subject: string, company: string, requester: string, public_status: string, arrived_at: string, channel: string, task: array{id: string, key: string, status: string, assignee: string|null}|null, type: string|null}>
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

        return array_map(function (ServiceRequest $r) use ($companies, $names, $tasks, $types): array {
            $task = $tasks[(string) $r->issue_id] ?? null;

            return [
                'id' => $r->id, 'number' => $r->label(), 'subject' => $r->subject, 'company' => $companies[$r->company_id] ?? '', 'requester' => $names[(string) $r->requester_id] ?? $r->requester_name ?? '',
                'public_status' => $r->public_status, 'arrived_at' => $r->arrived_at->toIso8601String(), 'channel' => $r->channel, 'type' => $r->request_type_id === null ? null : $this->desk->text($types->get($r->request_type_id)->name ?? null),
                'task' => $task === null ? null : ['id' => $task['id'], 'key' => $task['key'], 'status' => $task['status_name'], 'assignee' => $task['assignee']],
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
            'company_id' => $request->company_id, 'answers' => array_map(fn (array $a): array => ['label' => $a['label'], 'value' => $a['value']], $request->answers ?? []),
            'only_requester' => $request->only_requester, 'solved_at' => $request->solved_at?->toIso8601String(),
            'messages' => $this->messages($request), 'mails_stopped' => $address !== null && MailStops::silent($address, $request->id), 'history' => $this->history->of($request),
            'delivery' => $this->delivery($request, $address),
            'staff_names' => $this->desk->settings()->staff_names,
            'may' => [
                'reply' => $this->permissions->allows($user, self::REPLY), 'place' => $request->unplaced() && $this->permissions->allows($user, self::AGENT),
                'note' => $task !== null && $this->tasks->may($user, 'work.comment', $task['project_id']), 'remove' => $this->permissions->allows($user, 'servicedesk.portal.manage'),
                'attach' => $task !== null && $this->tasks->may($user, 'work.edit', $task['project_id']),
            ],
        ];
    }

    /**
     * How the last mail to the customer did, when somebody has to know.
     *
     * @return array{state: string, email: string}|null
     */
    private function delivery(ServiceRequest $request, ?string $address): ?array
    {
        if ($address === null) {
            return null;
        }
        $last = ServiceMail::query()->where('service_request_id', $request->id)->where('recipient', mb_strtolower($address))->orderByDesc('id')->first();
        $state = match (true) {
            MailStops::bounced($address) => 'bounced',
            $last?->status === 'failed' => 'failed',
            // The queue takes a moment.
            $last?->status === 'queued' && $last->created_at?->lt(now()->subMinutes(2)) === true => 'queued',
            default => null,
        };

        return $state === null ? null : ['state' => $state, 'email' => $address];
    }

    /** @return list<array{id: string, side: string, author: string, body: string|null, by_mail: bool, quoted: string|null, held_back: list<array{name: string, why: string}>, removed_at: string|null, removed_by: string|null, at: string, files: list<array{id: string, name: string, bytes: int, scanned: bool}>}> */
    private function messages(ServiceRequest $request): array
    {
        $messages = $request->messages()->with('files')->get();
        $names = People::names([...$messages->pluck('author_id'), ...$messages->pluck('removed_by')]);

        return array_values($messages->map(fn (ServiceMessage $m): array => [
            'id' => $m->id, 'side' => $m->side, 'author' => $names[(string) $m->author_id] ?? $m->author_name ?? '', 'body' => $m->body, 'by_mail' => $m->by_mail, 'quoted' => $m->quoted, 'held_back' => $m->held_back ?? [],
            'removed_at' => $m->removed_at?->toIso8601String(), 'removed_by' => $names[(string) $m->removed_by] ?? null, 'at' => $m->written_at->toIso8601String(),
            'files' => array_values($m->files->filter(fn (StoredFile $f): bool => ! $f->isInfected())->map(MessageFiles::row(...))->all()),
        ])->all());
    }
}
