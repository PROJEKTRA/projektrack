<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Contracts\Tasks;

/** Who hears of what happens to a request. Notes, assignees and time of the task tell nobody of the customer. */
final class Notices
{
    /** More at once about targets than this is one summary. */
    private const int FLOOD = 5;

    /** @var array<string, list<array{0: User, 1: StaffNotice}>>|null by person, what waits to be told together */
    private ?array $held = null;

    public function __construct(private readonly TenantContext $tenant, private readonly Permissions $permissions, private readonly ProjectDirectory $projects, private readonly Tasks $tasks, private readonly CompanyDirectory $companies, private readonly PortalAccounts $accounts) {}

    public function received(ServiceRequest $request): void
    {
        $this->mail($request, 'receipt', null);
    }

    public function replied(ServiceRequest $request, ServiceMessage $message): void
    {
        $this->mail($request, 'answer', $message);
        $this->news($request, 'answer');
    }

    public function solved(ServiceRequest $request): void
    {
        $this->mail($request, 'solved', null);
        $this->news($request, 'solved');
    }

    /** The customer wrote: whoever works on it hears of it. */
    public function answered(ServiceRequest $request, User $customer): void
    {
        $this->holder($request)?->notify(new StaffNotice('answered', $request->id, ['number' => $request->label(), 'name' => $customer->name]));
    }

    /** The customer says that it is solved, or that it is not (S-1996). */
    public function said(ServiceRequest $request, string $kind, User $customer): void
    {
        $this->holder($request)?->notify(new StaffNotice($kind, $request->id, ['number' => $request->label(), 'name' => $customer->name]));
    }

    /**
     * The time for a reply or a solution runs out or has run out: whoever has the request hears of it, and while
     * nobody has it those who lead the project, or the one it should go to. No customer does (S-1900).
     */
    public function target(ServiceRequest $request, string $kind): void
    {
        $holder = $this->holder($request);
        foreach ($holder === null ? $this->leads($request) : [$holder] as $person) {
            $notice = new StaffNotice($kind, $request->id, ['number' => $request->label()]);
            $this->held === null ? $person->notify($notice) : $this->held[$person->id][] = [$person, $notice];
        }
    }

    /** Whoever would hear of many targets at once gets one summary: the server or the module was off for a while. */
    public function together(callable $do): void
    {
        $this->held = [];
        try {
            $do();
        } finally {
            $this->release();
        }
    }

    private function release(): void
    {
        $held = $this->held ?? [];
        $this->held = null;
        foreach ($held as $of) {
            foreach (count($of) > self::FLOOD ? [[$of[0][0], new StaffNotice('target_many', null, ['count' => count($of)])]] : $of as [$person, $notice]) {
                $person->notify($notice);
            }
        }
    }

    /**
     * A rule found nobody of the queue for a request: its head hears of it (S-1910).
     *
     * @param  list<string>  $missing  skills nobody there has (S-2002)
     */
    public function nobodyFree(ServiceRequest $request, ServiceQueue $queue, array $missing): void
    {
        $head = $queue->head_id === null ? null : User::query()->whereNull('deactivated_at')->find($queue->head_id);
        if ($head !== null && $this->permissions->allows($head, RequestReader::VIEW) && $this->tasks->may($head, 'work.view', (string) $request->project_id)) {
            $head->notify(new StaffNotice($missing === [] ? 'nobody_free' : 'nobody_free_skill', $request->id, ['number' => $request->label(), 'queue' => $queue->name, ...($missing === [] ? [] : ['skills' => implode(', ', $missing)])]));
        }
    }

    /** The project for the requests of a customer takes no more: who leads it hears of it, once. */
    public function placeClosed(ServiceRequest $request, string $projectId): void
    {
        foreach ($this->leaders($projectId) as $person) {
            $person->notify(new StaffNotice('unplaced', $request->id, [
                'number' => $request->label(), 'project' => $this->projects->projects([$projectId])[$projectId]['name'] ?? '', 'company' => $this->companies->names([$request->company_id])[$request->company_id] ?? '',
            ]));
        }
    }

    /** @return iterable<User> who leads the project of a request that nobody has, and may open it */
    private function leads(ServiceRequest $request): iterable
    {
        if ($request->unplaced()) {
            $project = ServicePlace::of($request)?->project_id;

            return $project === null ? [] : $this->leaders($project)->filter(fn (User $person): bool => $this->permissions->allows($person, RequestReader::AGENT));
        }
        $task = $this->tasks->facts([(string) $request->issue_id])[(string) $request->issue_id] ?? null;

        return $task === null || $task['assignee_id'] !== null ? [] : $this->leaders($task['project_id'])->filter(fn (User $person): bool => $this->permissions->allows($person, RequestReader::VIEW));
    }

    /** @return Collection<int, User> */
    private function leaders(string $projectId): Collection
    {
        $members = $this->projects->outline([$projectId])[$projectId]['members'] ?? [];

        return User::query()->whereNull('deactivated_at')->whereIn('id', $this->permissions->holders('projects.manage', $projectId, $members))->get();
    }

    /** Who has the task, as long as the person may see requests. */
    private function holder(ServiceRequest $request): ?User
    {
        $task = $request->issue_id === null ? null : $this->tasks->facts([$request->issue_id])[$request->issue_id] ?? null;
        $person = ($task['assignee_id'] ?? null) === null ? null : User::query()->whereNull('deactivated_at')->find($task['assignee_id']);

        return $person !== null && $this->permissions->allows($person, 'servicedesk.view_queues') ? $person : null;
    }

    private function news(ServiceRequest $request, string $kind): void
    {
        $this->accounts->reader($request)?->notify(new PortalNotice($kind, $request));
    }

    private function mail(ServiceRequest $request, string $kind, ?ServiceMessage $message): void
    {
        [$address, $locale] = $this->accounts->recipient($request);
        if ($address === null || MailStops::stopped($address, $request->id, $kind)) {
            return;
        }
        $mail = ServiceMail::query()->create(['service_request_id' => $request->id, 'service_message_id' => $message?->id, 'kind' => $kind, 'recipient' => mb_strtolower($address), 'locale' => $locale ?? $this->tenant->current()->default_locale, 'status' => 'queued']);
        SendCustomerMail::dispatch($this->tenant->id(), $mail->id);
    }
}
