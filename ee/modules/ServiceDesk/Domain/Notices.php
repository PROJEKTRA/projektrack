<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Authorization\Permissions;
use App\Models\User;
use App\Tenancy\TenantContext;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Contracts\Tasks;

/** Who hears of what happens to a request. Notes, assignees and time of the task tell nobody of the customer. */
final readonly class Notices
{
    public function __construct(private TenantContext $tenant, private Permissions $permissions, private ProjectDirectory $projects, private Tasks $tasks, private CompanyDirectory $companies) {}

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

    /** The time for a reply or a solution runs out or has run out: whoever has the request hears of it, no customer (S-1900). */
    public function target(ServiceRequest $request, string $kind): void
    {
        $this->holder($request)?->notify(new StaffNotice($kind, $request->id, ['number' => $request->label()]));
    }

    /** The project for the requests of a customer takes no more: who leads it hears of it, once. */
    public function placeClosed(ServiceRequest $request, string $projectId): void
    {
        $members = $this->projects->outline([$projectId])[$projectId]['members'] ?? [];
        $people = User::query()->whereNull('deactivated_at')->whereIn('id', $this->permissions->holders('projects.manage', $projectId, $members))->get();
        foreach ($people as $person) {
            $person->notify(new StaffNotice('unplaced', $request->id, [
                'number' => $request->label(), 'project' => $this->projects->projects([$projectId])[$projectId]['name'] ?? '', 'company' => $this->companies->names([$request->company_id])[$request->company_id] ?? '',
            ]));
        }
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
        $tie = PortalAccount::query()->where('company_id', $request->company_id)->whereNull('closed_at')->whereNotNull('confirmed_at')
            ->where(fn ($q) => $request->contact_id === null ? $q->where('user_id', $request->requester_id) : $q->where('contact_id', $request->contact_id))->with('user')->first();
        $tie?->user?->notify(new PortalNotice($kind, $request));
    }

    private function mail(ServiceRequest $request, string $kind, ?ServiceMessage $message): void
    {
        [$address, $locale, $account] = app(PortalAccounts::class)->recipient($request);
        if ($address === null || MailStops::stopped($address, $request->id, $kind)) {
            return;
        }
        $mail = ServiceMail::query()->create(['service_request_id' => $request->id, 'service_message_id' => $message?->id, 'kind' => $kind, 'recipient' => mb_strtolower($address), 'locale' => $locale ?? $this->tenant->current()->default_locale, 'status' => 'queued']);
        SendCustomerMail::dispatch($this->tenant->id(), $mail->id, $account);
    }
}
