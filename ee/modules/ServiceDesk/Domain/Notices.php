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
use RuntimeException;
use Throwable;

/** Who hears of what happens to a request. Notes, assignees and time of the task tell nobody of the customer. */
final class Notices
{
    /** More at once about targets than this is one summary. */
    private const int FLOOD = 5;

    /** @var array<string, list<array{0: User, 1: StaffNotice}>>|null by person, what waits to be told together */
    private ?array $held = null;

    public function __construct(private readonly TenantContext $tenant, private readonly Permissions $permissions, private readonly ProjectDirectory $projects, private readonly Tasks $tasks, private readonly CompanyDirectory $companies, private readonly PortalAccounts $accounts, private readonly Covers $covers, private readonly QueueContents $queues, private readonly DeskOpen $open) {}

    public function received(ServiceRequest $request): void
    {
        $this->mail($request, 'receipt', null);
    }

    public function replied(ServiceRequest $request, ServiceMessage $message): void
    {
        $this->mail($request, 'answer', $message);
        $this->news($request, 'answer');
    }

    /** Asks how satisfied the contact is (S-1906). Without a mail it only stands in the portal. */
    public function rate(ServiceRequest $request): ?ServiceMail
    {
        $this->news($request, Ratings::KIND);

        return $this->mail($request, Ratings::KIND, null);
    }

    /** The contact answered: about the request, not about who has it. */
    public function rated(ServiceRequest $request, int $score): void
    {
        $this->holder($request)?->notify(new StaffNotice('rated', $request->id, ['number' => $request->label(), 'score' => $score]));
    }

    /** Whether the customer was told: its mail has left, or who has no mail about it reads it in the portal. */
    public function reached(ServiceRequest $request, ServiceMessage $message): bool
    {
        $mail = ServiceMail::query()->where('service_message_id', $message->id)->first();

        return $mail === null ? $this->accounts->reader($request) !== null : $mail->status === 'sent';
    }

    public function solved(ServiceRequest $request): void
    {
        $this->mail($request, 'solved', null);
        $this->news($request, 'solved');
    }

    /** The customer wrote: whoever works on it hears of it. */
    public function answered(ServiceRequest $request, string $customer): void
    {
        // Many mails at once are one notice.
        if ($request->mails_paused_until?->isFuture() !== true) {
            $this->holder($request)?->notify(new StaffNotice('answered', $request->id, ['number' => $request->label(), 'name' => $customer]));
        }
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
    public function together(callable $do, bool $always = false): void
    {
        $this->held = [];
        try {
            $do();
        } finally {
            $this->release($always ? 0 : self::FLOOD);
        }
    }

    private function release(int $most): void
    {
        $held = $this->held ?? [];
        $this->held = null;
        foreach ($held as $of) {
            foreach (count($of) > $most ? [[$of[0][0], new StaffNotice('target_many', null, ['count' => count($of)])]] : $of as [$person, $notice]) {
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
        foreach ($this->heads($request, [$queue->id]) as $head) {
            $head->notify(new StaffNotice($missing === [] ? 'nobody_free' : 'nobody_free_skill', $request->id, ['number' => $request->label(), 'queue' => $queue->name, ...($missing === [] ? [] : ['skills' => implode(', ', $missing)])]));
        }
    }

    /** Somebody is away and the deputy may not open the request: the heads of its queues hear of it, else who leads the project (S-1914). */
    public function uncovered(ServiceRequest $request, string $userId): void
    {
        $heads = $this->heads($request, $this->queues->of($request));
        foreach ($heads === [] ? $this->leaders((string) $request->project_id)->filter(fn (User $u): bool => $this->permissions->allows($u, RequestReader::VIEW)) : $heads as $person) {
            $person->notify(new StaffNotice('uncovered', $request->id, ['number' => $request->label(), 'name' => People::names([$userId])[$userId] ?? '']));
        }
    }

    /**
     * @param  list<string>  $queueIds
     * @return list<User> who head these queues, or their deputies, and may open the request
     */
    public function heads(ServiceRequest $request, array $queueIds): array
    {
        $may = fn (User $u): bool => $this->permissions->allows($u, RequestReader::VIEW) && $this->tasks->may($u, 'work.view', (string) $request->project_id);

        return array_values(User::query()->whereIn('id', ServiceQueue::query()->whereIn('id', $queueIds)->whereNotNull('head_id')->select('head_id'))->whereNull('deactivated_at')->get()
            ->map(fn (User $head): User => $this->covers->acting($head, $may))->filter($may)->unique('id')->all());
    }

    /** Two machines write to each other. */
    public function flood(ServiceRequest $request): void
    {
        $this->holder($request)?->notify(new StaffNotice('flood', $request->id, ['number' => $request->label()]));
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

        $may = fn (User $u): bool => $this->permissions->allows($u, RequestReader::VIEW);

        // Who is away hears through the deputy (S-1914).
        return $person !== null && $may($person) ? $this->covers->acting($person, fn (User $u): bool => $may($u) && $this->tasks->may($u, 'work.view', $task['project_id'] ?? '')) : null;
    }

    private function news(ServiceRequest $request, string $kind): void
    {
        $this->open->writes() && $this->accounts->reader($request)?->notify(new PortalNotice($kind, $request));
    }

    private function mail(ServiceRequest $request, string $kind, ?ServiceMessage $message): ?ServiceMail
    {
        [$address, $locale] = $this->accounts->recipient($request);
        // Without a license nobody could answer what comes back.
        if ($address === null || ! $this->open->writes() || MailStops::stopped($address, $request->id, $kind) || ($kind !== 'answer' && $request->mails_paused_until?->isFuture() === true)) {
            return null;
        }
        $mail = new ServiceMail(['service_request_id' => $request->id, 'service_message_id' => $message?->id, 'kind' => $kind, 'recipient' => mb_strtolower($address), 'locale' => $locale ?? $this->tenant->current()->default_locale, 'status' => 'queued']);
        $mail->id = $mail->newUniqueId();
        $mail->reply_hash = MailThread::hash(MailThread::key($mail->id));
        $mail->save();
        try {
            SendCustomerMail::dispatch($this->tenant->id(), $mail->id);
        } catch (Throwable $e) {
            // Without a queue the mail leaves at once: the answer is saved and stands in the portal whatever the mail server does.
            report(new RuntimeException('A mail about a request could not be sent: '.$e::class));
        }

        return $mail;
    }
}
