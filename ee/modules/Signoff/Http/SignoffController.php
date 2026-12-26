<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Http;

use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\SharedLinks\ExternalSharing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\ServiceReports\Contracts\ReportDocuments;
use Modules\Signoff\Domain\SignoffDelivery;
use Modules\Signoff\Domain\SignoffEvent;
use Modules\Signoff\Domain\SignoffRequest;
use Modules\Signoff\Domain\Signoffs;

/**
 * @phpstan-import-type ReportDocument from ReportDocuments
 */
class SignoffController extends Controller
{
    public function index(Request $request, ReportDocuments $reports, ProjectDirectory $projects, CompanyDirectory $companies, Permissions $permissions): Response
    {
        $rows = self::rows($this->currentUser($request), $reports, $projects, $companies, $permissions);
        $companyOf = array_map(fn (array $p): string => $p['company_id'], $projects->projects(array_values(array_unique(array_filter(array_column($rows, 'project_id'), is_string(...))))));
        $companyIds = array_map(fn (array $r): string => $r['company_id'] ?? $companyOf[$r['project_id'] ?? ''] ?? '', array_combine(array_column($rows, 'id'), $rows));
        $addresses = [];
        foreach (array_unique($companyIds) as $id) {
            $addresses[$id] = $companies->contactAddresses($id);
        }

        return Inertia::render('Signoff::Signoffs', [
            'reports' => array_map(fn (array $r): array => [...$r, 'recipients' => $addresses[$companyIds[$r['id']] ?? ''] ?? []], $rows),
            'link' => $request->session()->get('signoff_link'),
            'linkNeedsRecipient' => app(ExternalSharing::class)->active(),
            'linkUntil' => $request->session()->get('signoff_link_until'),
        ]);
    }

    public function send(Request $request, string $report, ReportDocuments $reports, Signoffs $signoffs, ProjectDirectory $projects, CompanyDirectory $companies): RedirectResponse
    {
        self::mail($request, $report, $reports, $signoffs, $projects, $companies, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('signoff:toast.sent')]);

        return to_route('signoff.index');
    }

    public function link(Request $request, string $report, ReportDocuments $reports, Signoffs $signoffs): RedirectResponse
    {
        $made = self::newLink($request, $report, $reports, $signoffs, $this->currentUser($request));

        return to_route('signoff.index')->with('signoff_link', $made['url'])->with('signoff_link_until', $made['until']);
    }

    public function withdraw(Request $request, string $report, ReportDocuments $reports, Signoffs $signoffs): RedirectResponse
    {
        $user = $this->currentUser($request);
        $signoffs->withdraw($reports->get($report, $user, Signoffs::PERMISSION)['id'], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('signoff:toast.withdrawn')]);

        return to_route('signoff.index');
    }

    public static function mail(Request $request, string $id, ReportDocuments $reports, Signoffs $signoffs, ProjectDirectory $projects, CompanyDirectory $companies, User $user): int
    {
        $report = $reports->get($id, $user, Signoffs::PERMISSION);
        $company = $report['company_id'] ?? array_values($projects->projects($report['project_ids']))[0]['company_id'] ?? null;
        // Only contacts of the customer: whoever gets the mail can approve.
        $request->validate(['recipients' => ['required', 'list', 'max:10'], 'recipients.*' => ['string', 'distinct', Rule::in($company === null ? [] : $companies->contactAddresses($company))]]);
        $recipients = array_values(array_filter($request->array('recipients'), is_string(...)));
        if ($recipients !== []) {
            // The tenant's policy for external sharing (BL-061), before the request is opened so the refusal is audited.
            app(ExternalSharing::class)->ensure($recipients, 'signoff', $user);
            $signoffs->send($report, $recipients, $user);
        }

        return count($recipients);
    }

    /** @return array{url: string, until: string} */
    public static function newLink(Request $request, string $id, ReportDocuments $reports, Signoffs $signoffs, User $user): array
    {
        $report = $reports->get($id, $user, Signoffs::PERMISSION);
        // Judged before a request is opened, so a refusal leaves nothing behind (BL-127).
        $recipient = app(ExternalSharing::class)->recipientOfCopy($request, 'signoff_copy', $user);
        $made = $signoffs->link($signoffs->open($report, $user), $user, $recipient);

        return ['url' => $made['url'], 'until' => $made['link']->expires_at->toDateString()];
    }

    /**
     * The approved reports of the projects the user asks customers for, with
     * their request. Address and browser only for who may see the evidence.
     *
     * @return list<array{id: string, label: string, project_id: string|null, company_id: string|null, project: string, from: string, to: string, current: bool, status: string|null, events: list<array{kind: string, name: string, at: string, comment: string|null, mailed_to: string|null, handed_by: string|null, ip: string|null, browser: string|null, hash: string|null}>, mails: list<array{recipient: string, status: string}>}>
     */
    public static function rows(User $user, ReportDocuments $reports, ProjectDirectory $projects, CompanyDirectory $companies, Permissions $permissions): array
    {
        abort_unless(in_array(Signoffs::PERMISSION, $permissions->anywhere($user), true), 403);
        $documents = $reports->approved($user, Signoffs::PERMISSION);
        $names = $projects->projects(array_values(array_unique(array_merge([], ...array_column($documents, 'project_ids')))));
        $customers = $companies->names(array_values(array_unique(array_filter(array_column($documents, 'company_id')))));
        $requests = SignoffRequest::query()->whereIn('report_id', array_column($documents, 'id'))->with(['events', 'deliveries'])->get()->keyBy('report_id');
        $users = User::query()->whereKey($requests->flatMap(fn (SignoffRequest $r) => $r->events->pluck('user_id'))->filter()->unique()->values()->all())->pluck('name', 'id');
        $rows = [];
        foreach ($documents as $d) {
            $asked = $requests->get($d['id']);
            // A report that no longer holds is only worth showing when somebody was asked.
            if ($asked === null && ! $d['current']) {
                continue;
            }
            // How the link that was answered came to the customer.
            $mailed = $asked?->deliveries->whereNotNull('shared_link_id')->pluck('recipient', 'shared_link_id');
            $evidence = array_all($d['project_ids'], fn (string $id): bool => $permissions->allows($user, 'signoff.view_evidence', $id));
            // A report for a customer has no project of its own and shows the customer (S-1827).
            $project = $d['company_id'] === null ? $d['project_ids'][0] ?? null : null;
            $rows[] = [
                'id' => $d['id'], 'label' => $d['label'], 'project_id' => $project, 'company_id' => $d['company_id'], 'project' => $names[$project ?? '']['name'] ?? $customers[$d['company_id'] ?? ''] ?? '', 'from' => $d['from'], 'to' => $d['to'], 'current' => $d['current'],
                'status' => $asked?->status,
                'events' => $asked === null ? [] : array_values($asked->events->map(fn (SignoffEvent $e): array => [
                    'kind' => $e->kind, 'name' => $e->name, 'at' => $e->occurred_at->toIso8601String(), 'comment' => $e->comment,
                    'mailed_to' => self::text($mailed?->get((string) $e->shared_link_id)),
                    'handed_by' => $e->shared_link_id !== null && $mailed?->has($e->shared_link_id) !== true ? self::text($users->get((string) $e->user_id)) : null,
                    'ip' => $evidence ? $e->ip_address : null, 'browser' => $evidence ? $e->browser : null, 'hash' => $evidence ? $e->content_hash : null,
                ])->all()),
                'mails' => $asked === null ? [] : array_values($asked->deliveries->map(fn (SignoffDelivery $m): array => ['recipient' => $m->recipient, 'status' => $m->status])->all()),
            ];
        }

        return $rows;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
