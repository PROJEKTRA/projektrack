<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Audit\AuditLog;
use App\Models\SharedLink;
use App\Models\User;
use App\SharedLinks\SharedLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Modules\ServiceReports\Contracts\ReportDocuments;

/**
 * Approval of service reports by the customer (PRD-REP-10): asked for by a
 * user, answered behind a link. What the customer does is kept with name,
 * time, address and the hash of the report that was shown.
 *
 * @phpstan-import-type ReportDocument from ReportDocuments
 */
final class Signoffs
{
    public const string PERMISSION = 'signoff.request';

    public function __construct(private readonly ReportDocuments $reports, private readonly SharedLinks $links, private readonly AuditLog $audit) {}

    /**
     * The request of a report, open; made when there is none yet.
     *
     * @param  ReportDocument  $report
     */
    public function open(array $report, User $actor): SignoffRequest
    {
        // The customer gets the stored PDF: one with an hour budget only from who may see budgets (BL-124).
        if ($this->reports->closedTo($report['id'], $actor)) {
            throw ValidationException::withMessages(['report' => __('signoff:errors.budget')]);
        }

        return DB::transaction(function () use ($report, $actor): SignoffRequest {
            // Two people asking at once wait for each other at the report.
            if (! ($this->reports->find($report['id'], true)['current'] ?? false)) {
                throw ValidationException::withMessages(['report' => __('signoff:errors.not_current')]);
            }
            $request = SignoffRequest::query()->where('report_id', $report['id'])->lockForUpdate()->first();
            if ($request !== null && $request->status === 'open') {
                return $request;
            }
            if ($request?->status === 'approved') {
                throw ValidationException::withMessages(['report' => __('signoff:errors.approved')]);
            }
            if ($request === null) {
                $request = SignoffRequest::query()->create(['report_id' => $report['id'], 'status' => 'open', 'requested_by' => $actor->id]);
            } else {
                $request->update(['status' => 'open', 'requested_by' => $actor->id]);
            }
            $this->note($request, 'requested', $actor->name, $report['hash'], ['user_id' => $actor->id]);
            $this->audit->record('signoff.requested', $request, ['report' => $report['label'], 'hash' => $report['hash']], $actor);

            return $request;
        }, 3);
    }

    /**
     * Mail the request; every recipient gets a link of their own.
     *
     * @param  ReportDocument  $report
     * @param  non-empty-list<string>  $recipients
     */
    public function send(array $report, array $recipients, User $actor): SignoffRequest
    {
        return DB::transaction(function () use ($report, $recipients, $actor): SignoffRequest {
            $request = $this->open($report, $actor);
            foreach ($recipients as $address) {
                $delivery = SignoffDelivery::query()->create(['signoff_request_id' => $request->id, 'recipient' => $address, 'status' => 'queued', 'sent_by' => $actor->id]);
                SendRequest::dispatch($request->tenant_id, $delivery->id);
            }
            $this->audit->record('signoff.mailed', $request, ['report' => $report['label'], 'recipients' => count($recipients)], $actor);

            return $request;
        }, 3);
    }

    /**
     * A new link to the request; its secret is shown nowhere else.
     *
     * @return array{url: string, link: SharedLink}
     */
    public function link(SignoffRequest $request, User $actor): array
    {
        $made = DB::transaction(function () use ($request, $actor): array {
            // Withdrawn at the same moment: without the lock this link would outlive the withdrawal.
            if (SignoffRequest::query()->whereKey($request->id)->lockForUpdate()->value('status') !== 'open') {
                throw ValidationException::withMessages(['report' => __('signoff:errors.closed')]);
            }

            return $this->links->create($actor, SignoffLink::TYPE, $request->id, SignoffLink::ACTIONS);
        }, 3);

        return ['url' => route('shared.show', ['token' => $made['token']]), 'link' => $made['link']];
    }

    /** The customer is not asked any more and every link ends. */
    public function withdraw(string $reportId, User $actor): void
    {
        DB::transaction(function () use ($reportId, $actor): void {
            $request = SignoffRequest::query()->where('report_id', $reportId)->lockForUpdate()->firstOrFail();
            if ($request->status === 'approved') {
                throw ValidationException::withMessages(['report' => __('signoff:errors.approved')]);
            }
            if ($request->status === 'withdrawn') {
                return;
            }
            $request->update(['status' => 'withdrawn']);
            // A mail still waiting is not sent, also when somebody else is asked right after.
            SignoffDelivery::query()->where('signoff_request_id', $request->id)->where('status', 'queued')->update(['status' => 'failed']);
            $this->note($request, 'withdrawn', $actor->name, $this->reports->find($reportId)['hash'] ?? '', ['user_id' => $actor->id]);
            $this->links->revokeAllFor(SignoffLink::TYPE, $request->id, $actor);
            $this->audit->record('signoff.withdrawn', $request, [], $actor);
        }, 3);
    }

    /**
     * What the customer does behind the link: a comment, or the approval, once
     * and only of a report that still holds.
     */
    public function answer(SignoffRequest $request, bool $approve, string $name, ?string $comment, SharedLink $link, ?string $ip, ?string $userAgent): void
    {
        $label = DB::transaction(function () use ($request, $approve, $name, $comment, $link, $ip, $userAgent): string {
            // The report first, as when the request is made.
            $report = $this->reports->find($request->report_id, true);
            $locked = SignoffRequest::query()->whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'open') {
                throw ValidationException::withMessages(['request' => __('signoff:errors.closed')]);
            }
            if ($report === null || ! $report['current']) {
                throw ValidationException::withMessages(['request' => __('signoff:errors.replaced')]);
            }
            $this->note($locked, $approve ? 'approved' : 'commented', $name, $report['hash'], [
                'comment' => $comment, 'ip_address' => $ip, 'browser' => SharedLinks::browserFamily($userAgent), 'shared_link_id' => $link->id, 'user_id' => $link->created_by,
            ]);
            if ($approve) {
                $locked->update(['status' => 'approved']);
            }
            $this->audit->record($approve ? 'signoff.approved' : 'signoff.commented', $locked, ['report' => $report['label'], 'hash' => $report['hash'], 'link' => $link->id]);

            return $report['label'];
        }, 3);

        // Who asked, and who made the link that was answered.
        Notification::send(User::query()->whereKey(array_unique(array_filter([$request->requested_by, $link->created_by])))->whereNull('deactivated_at')->get(), new AnswerNotice($approve, $label, $name));
    }

    /** @param array<string, string|null> $more */
    private function note(SignoffRequest $request, string $kind, string $name, string $hash, array $more): void
    {
        SignoffEvent::query()->create(['signoff_request_id' => $request->id, 'kind' => $kind, 'name' => $name, 'content_hash' => $hash, 'occurred_at' => now(), ...$more]);
    }
}
