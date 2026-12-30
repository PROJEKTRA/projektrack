<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Audit\ChainKeys;
use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BookedTime;
use Modules\Projects\Contracts\LateBookings;

/**
 * The status reports of a project (BL-060). The figures of a draft are read
 * live and written once, at approval; there is no money in them. Booked and
 * approved time are those of the project to date, as the time contracts give
 * them, and those of the period (work dates from the first to the last day).
 * Reports sealed before the period figures existed lack them. A draft also shows
 * the hours booked up to the end of its period and those of them that were entered
 * after the period had closed (late entries, BL-119), by the day an entry was first
 * entered: an entry merged or edited later keeps that day, and what changed in it is said apart (S-1848); like the entries not approved
 * yet they are never sealed, so an approved report keeps its figures and its seal.
 * The audit log
 * holds ids, the period and the version, never the text.
 *
 * @phpstan-type Live array{as_of: string, health: string, health_by_rules?: bool, booked_minutes: int, approved_minutes: int, period_booked_minutes: int, period_approved_minutes: int, planned_minutes: int|null, budget_minutes: int|null, milestones: list<array{name: string, due_date: string, status: string}>, milestones_truncated: bool, open_entries?: int, booked_to_end_minutes?: int, late_entries?: int, late_minutes?: int, late_added_minutes?: int, late_taken_minutes?: int, late_known_from?: string|null}
 * @phpstan-type Row array{id: string, period_from: string, period_to: string, version: int, health: string, highlights: string|null, risks: string|null, next_steps: string|null, status: string, approved_at: string|null, approved_by: string|null, created_by: string, figures: array<string, mixed>, mails_sent: int, mails_failed: int, last_sent_at: string|null}
 * @phpstan-type Mails array{mails_sent: int, mails_failed: int, last_sent_at: string|null}
 */
final class StatusReports
{
    private const int MAX_LIST = 200;

    /** The purpose of the key that seals an approved report, apart from the audit chain. */
    private const string SEAL = 'projektrack.status_report.seal.v1';

    /** Open drafts of a project. */
    private const int MAX_DRAFTS = 20;

    /** Milestones in a report. */
    private const int MAX_MILESTONES = 200;

    /** Milestones read at once for all drafts of a list. */
    private const int MAX_READ = 1000;

    /** @var Mails */
    private const array NO_MAILS = ['mails_sent' => 0, 'mails_failed' => 0, 'last_sent_at' => null];

    public function __construct(
        private readonly BookedTime $time,
        private readonly ApprovedMinutes $approved,
        private readonly AuditLog $audit,
        private readonly ChainKeys $keys,
        private readonly LateBookings $late,
        private readonly TenantContext $tenant,
        private readonly HealthRules $health,
    ) {}

    /**
     * A row as a person without projects.budget.view on the project gets it (BL-124): the figures lack the hour
     * budget, the health that follows from it, and whether other rules decided it. The health the author gave the report stays. Only what is shown
     * is cut: the sealed figures are not touched.
     *
     * @param  Row  $row
     * @return Row
     */
    public static function withoutBudget(array $row): array
    {
        unset($row['figures']['budget_minutes'], $row['figures']['health'], $row['figures']['health_by_rules']);

        return $row;
    }

    /** @return list<Row> newest period first, the last version of a period first */
    public function rows(Project $project): array
    {
        $reports = StatusReport::query()->where('project_id', $project->id)->orderByDesc('period_from')->orderByDesc('period_to')->orderByDesc('version')->limit(self::MAX_LIST)->get();
        // The numbers of the project are read once for all drafts.
        $live = $this->live($project, array_values($reports->filter(fn (StatusReport $r): bool => $r->status !== 'approved')->all()));

        // How the approved reports were mailed: one query for all of them.
        $mails = $this->mails(array_values($reports->filter(fn (StatusReport $r): bool => $r->status === 'approved')->map(fn (StatusReport $r): string => $r->id)->all()));

        return array_values($reports->map(fn (StatusReport $report): array => $this->row($project, $report, $live[$report->id] ?? null, $mails[$report->id] ?? self::NO_MAILS))->all());
    }

    /**
     * The sealed figures of an approved report, the live ones of a draft.
     *
     * @param  Live|null  $live  the live figures of a draft, when they were read already
     * @param  Mails|null  $mails  how the report was mailed, when it was read already
     * @return Row
     */
    public function row(Project $project, StatusReport $report, ?array $live = null, ?array $mails = null): array
    {
        $mails ??= $report->status === 'approved' ? $this->mails([$report->id])[$report->id] ?? self::NO_MAILS : self::NO_MAILS;

        return [
            'id' => $report->id,
            'period_from' => $report->period_from->toDateString(),
            'period_to' => $report->period_to->toDateString(),
            'version' => $report->version,
            'health' => $report->health,
            'highlights' => $report->highlights,
            'risks' => $report->risks,
            'next_steps' => $report->next_steps,
            'status' => $report->status,
            'approved_at' => $report->approved_at?->toJSON(),
            'approved_by' => $report->approved_by,
            'created_by' => $report->created_by,
            'figures' => $report->status === 'approved' ? $report->figures ?? [] : $live ?? $this->figures($project, $report),
            ...$mails,
        ];
    }

    /**
     * How reports were mailed: the mails that went out, the mails that could not be sent, and the day of the last
     * one that went out. Only counts and a day, never an address.
     *
     * @param  list<string>  $ids
     * @return array<string, Mails>
     */
    private function mails(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var array<string, Mails> $found */
        $found = [];
        foreach (StatusReportDelivery::query()->whereIn('report_id', $ids)->whereIn('status', ['sent', 'failed'])->groupBy('report_id', 'status')->selectRaw('report_id, status, count(*) as total, max(created_at) as latest')->toBase()->get() as $row) {
            $id = is_string($row->report_id) ? $row->report_id : '';
            $mine = $found[$id] ?? self::NO_MAILS;
            $total = is_numeric($row->total) ? (int) $row->total : 0;
            $found[$id] = $row->status === 'sent'
                ? [...$mine, 'mails_sent' => $total, 'last_sent_at' => is_string($row->latest) ? CarbonImmutable::parse($row->latest, 'UTC')->toJSON() : null]
                : [...$mine, 'mails_failed' => $total];
        }

        return $found;
    }

    /**
     * The figures as they are now: booked and approved time and the plan of the project to date, the hour budget,
     * the health as the project list shows it, and the milestones due in the period or still open.
     *
     * @return Live
     */
    public function figures(Project $project, StatusReport $report): array
    {
        return $this->live($project, [$report])[$report->id];
    }

    /**
     * The live figures of several reports of one project: the numbers of the project and the milestones are read once.
     * A draft also says how many entries of its period are not approved yet, how many hours were booked up to the end of
     * the period and how many of them after it had closed (the period ends with its last day in the time zone of the
     * company); the figures that are sealed leave all that out.
     *
     * @param  list<StatusReport>  $reports
     * @param  bool  $open  whether to add what only a draft shows: the entries not approved yet, the hours up to the end and the late entries
     * @return array<string, Live>
     */
    private function live(Project $project, array $reports, bool $open = true): array
    {
        if ($reports === []) {
            return [];
        }
        $booked = $this->time->minutesByProject([$project->id])[$project->id] ?? 0;
        $plan = WorkPackage::query()->where('project_id', $project->id)->selectRaw('count(planned_minutes) as plans, sum(planned_minutes) as planned')->toBase()->first();
        $common = [
            'as_of' => now()->utc()->toJSON(),
            'health' => $this->health->health($project, $booked),
            // More than the hour budget may have decided it, so it is not called by the budget.
            ...($this->health->wider($project) ? ['health_by_rules' => true] : []),
            'booked_minutes' => $booked,
            'approved_minutes' => array_sum(array_column($this->approved->byWorkPackage($project->id), 'minutes')),
            'planned_minutes' => $plan !== null && is_numeric($plan->plans) && (int) $plan->plans > 0 && is_numeric($plan->planned) ? (int) $plan->planned : null,
            'budget_minutes' => $project->budget_minutes,
        ];
        $from = min(array_map(fn (StatusReport $r): string => $r->period_from->toDateString(), $reports));
        $to = max(array_map(fn (StatusReport $r): string => $r->period_to->toDateString(), $reports));
        $read = Milestone::query()->where('project_id', $project->id)
            ->where(fn ($q) => $q->where('status', 'open')->orWhere(fn ($in) => $in->whereDate('due_date', '>=', $from)->whereDate('due_date', '<=', $to)))
            ->orderBy('due_date')->orderBy('id')->limit(self::MAX_READ + 1)->get(['name', 'due_date', 'status']);
        $cut = $read->count() > self::MAX_READ;
        $found = array_values($read->take(self::MAX_READ)->map(fn (Milestone $m): array => ['name' => $m->name, 'due_date' => $m->due_date->toDateString(), 'status' => $m->status])->all());

        // Only a draft is counted by the day of the company, so sealing needs no time zone.
        $zone = $open ? $this->tenant->current()->timezone : 'UTC';
        $live = [];
        foreach ($reports as $report) {
            $start = $report->period_from->toDateString();
            $end = $report->period_to->toDateString();
            $mine = array_values(array_filter($found, fn (array $m): bool => $m['status'] === 'open' || ($m['due_date'] >= $start && $m['due_date'] <= $end)));
            // The hours of the period itself, beside the totals to date: two sums per report, a draft has a period of its own.
            $live[$report->id] = [...$common, 'period_booked_minutes' => $this->time->minutesByProjectInPeriod($project->id, $start, $end), 'period_approved_minutes' => $this->approved->approvedInPeriod($project->id, $start, $end), 'milestones' => array_slice($mine, 0, self::MAX_MILESTONES), 'milestones_truncated' => $cut || count($mine) > self::MAX_MILESTONES, ...($open ? ['open_entries' => $this->approved->openInPeriod($project->id, $start, $end), ...$this->toEnd($project, $end, $zone)] : [])];
        }

        return $live;
    }

    /**
     * The hours booked up to the last day of a period and the part entered after the period had closed, by the day each entry was
     * first entered; what was added to or taken from older entries since then stands apart (S-1848). The period closes
     * when its last day ends where the company is: the start of the next day there, so a day of 23 or 25 hours counts as it is.
     *
     * @return array{booked_to_end_minutes: int, late_entries: int, late_minutes: int, late_added_minutes: int, late_taken_minutes: int, late_known_from: string|null}
     */
    private function toEnd(Project $project, string $end, string $zone): array
    {
        $closed = CarbonImmutable::parse($end, $zone)->addDay()->startOfDay()->utc();
        $up = $this->late->upTo($project->id, $end, $closed);

        return ['booked_to_end_minutes' => $up['booked_minutes'], 'late_entries' => $up['late_entries'], 'late_minutes' => $up['late_minutes'],
            'late_added_minutes' => $up['added_minutes'], 'late_taken_minutes' => $up['taken_minutes'],
            // Only where a change since the end of the period may be missing.
            'late_known_from' => $up['known_from'] !== null && $closed < $up['known_from'] ? $up['known_from']->setTimezone($zone)->toDateString() : null];
    }

    /** @param array{period_from: string, period_to: string, health?: string|null, highlights?: string|null, risks?: string|null, next_steps?: string|null} $values */
    public function create(Project $project, array $values, User $actor): StatusReport
    {
        $taken = fn (string $message): ValidationException => ValidationException::withMessages(['period_from' => __("projects:errors.{$message}")]);
        try {
            return DB::transaction(function () use ($project, $values, $actor, $taken): StatusReport {
                $this->lock($project);
                // A draft is edited, an approved report gets a new version: the last version says which.
                $existing = StatusReport::query()->where('project_id', $project->id)->whereDate('period_from', $values['period_from'])->whereDate('period_to', $values['period_to'])->orderByDesc('version')->first();
                if ($existing !== null) {
                    throw $taken($existing->status === 'draft' ? 'report_period_draft' : 'report_period');
                }
                $this->room($project, 'period_from');
                $report = new StatusReport($values);
                $report->forceFill(['project_id' => $project->id, 'version' => 1, 'status' => 'draft', 'created_by' => $actor->id]);
                $report->health = $values['health'] ?? $this->health->health($project, $this->time->minutesByProject([$project->id])[$project->id] ?? 0);
                $report->save();
                $this->record('created', $report, $actor);

                return $report;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Another request made a draft of the same period between the check and the insert.
            throw $taken('report_period_draft');
        }
    }

    /** @param array{health?: string, highlights?: string|null, risks?: string|null, next_steps?: string|null} $values */
    public function update(Project $project, string $id, array $values, User $actor): StatusReport
    {
        return DB::transaction(function () use ($project, $id, $values, $actor): StatusReport {
            $report = $this->draft($project, $id);
            $report->fill($values);
            $fields = array_keys($report->getDirty());
            if ($fields !== []) {
                $report->save();
                $this->record('updated', $report, $actor, ['fields' => $fields]);
            }

            return $report;
        }, 3);
    }

    public function delete(Project $project, string $id, User $actor): void
    {
        DB::transaction(function () use ($project, $id, $actor): void {
            $report = $this->draft($project, $id);
            $report->delete();
            $this->record('deleted', $report, $actor);
        }, 3);
    }

    /** Seals the report: the figures are written once and never change again. */
    public function approve(Project $project, string $id, User $actor): StatusReport
    {
        return DB::transaction(function () use ($project, $id, $actor): StatusReport {
            $report = $this->draft($project, $id);
            // What is sealed is what was booked and approved, not what is still open.
            $report->seal($actor->id, $this->live($project, [$report], false)[$report->id]);
            // The keyed hash of the sealed content goes into the audit entry, which the chain protects; no text.
            $key = $this->keys->currentId();
            $this->record('approved', $report, $actor, ['seal_hmac' => $this->keys->sign(self::SEAL, $key, $report->sealedContent()), 'seal_key' => $key]);

            return $report;
        }, 3);
    }

    /** The text of the approved last version of a period, as a draft of the next version. */
    public function newVersion(Project $project, string $id, User $actor): StatusReport
    {
        $refused = fn (): ValidationException => ValidationException::withMessages(['report' => __('projects:errors.report_version')]);
        try {
            return DB::transaction(function () use ($project, $id, $actor, $refused): StatusReport {
                $this->lock($project);
                $source = StatusReport::query()->where('project_id', $project->id)->findOrFail($id);
                $later = StatusReport::query()->where('project_id', $project->id)->whereDate('period_from', $source->period_from->toDateString())->whereDate('period_to', $source->period_to->toDateString())->where('version', '>', $source->version)->exists();
                if ($source->status !== 'approved' || $later) {
                    throw $refused();
                }
                $this->room($project, 'report');
                $report = new StatusReport($source->only(['period_from', 'period_to', 'health', 'highlights', 'risks', 'next_steps']));
                $report->forceFill(['project_id' => $project->id, 'version' => $source->version + 1, 'status' => 'draft', 'created_by' => $actor->id])->save();
                $this->record('version_created', $report, $actor);

                return $report;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Another request made this version between the check and the insert.
            throw $refused();
        }
    }

    /**
     * Whether an approved report is as it was sealed. Null when there is nothing to check against (see
     * SealCheck::Skipped); false when the content differs, the approval entry is missing, doubled or damaged,
     * or the key of the seal is not known any more. Made for the doctor, never for reading a report.
     */
    public function intact(StatusReport $report): ?bool
    {
        return match ($this->check($report)) {
            SealCheck::Skipped => null,
            SealCheck::Intact => true,
            SealCheck::Changed, SealCheck::KeyUnknown => false,
        };
    }

    /**
     * The check behind intact(), with its reason. Every report approved through the application has exactly one
     * approval entry in the audit log of its tenant, so the entries decide, never the newest one: none is a
     * forged status or a changed id, more than one is a repeated approval after a direct change of the status
     * or an inserted entry. A single entry without any seal is from before the seal existed. May throw when
     * the stored data cannot be sealed at all (a float in the figures, text that is not UTF-8): the caller
     * counts that as failed.
     */
    public function check(StatusReport $report): SealCheck
    {
        if ($report->status !== 'approved') {
            return SealCheck::Skipped;
        }
        $entries = DB::table('audit_log')->where('tenant_id', $report->tenant_id)->where('action', 'projects.status_report.approved')->where('subject_type', $report->getTable())->where('subject_id', $report->id)->orderBy('seq')->limit(2)->get(['context']);
        if ($entries->count() !== 1) {
            return SealCheck::Changed;
        }
        $raw = $entries->first()->context ?? null;
        $context = $raw === null || $raw === '' ? [] : (is_string($raw) ? json_decode($raw, true) : null);
        if (! is_array($context)) {
            return SealCheck::Changed;
        }
        if (! array_key_exists('seal_hmac', $context) && ! array_key_exists('seal_key', $context)) {
            return SealCheck::Skipped;
        }
        $hmac = $context['seal_hmac'] ?? null;
        $key = $context['seal_key'] ?? null;
        if (! is_string($hmac) || ! is_string($key)) {
            return SealCheck::Changed;
        }
        if (! $this->keys->has($key)) {
            return SealCheck::KeyUnknown;
        }

        return hash_equals($hmac, $this->keys->sign(self::SEAL, $key, $report->sealedContent())) ? SealCheck::Intact : SealCheck::Changed;
    }

    /** The draft of the project, locked; a sealed report is refused. */
    private function draft(Project $project, string $id): StatusReport
    {
        $report = StatusReport::query()->where('project_id', $project->id)->lockForUpdate()->findOrFail($id);
        if ($report->status === 'approved') {
            throw ValidationException::withMessages(['report' => __('projects:errors.report_sealed')]);
        }

        return $report;
    }

    /** A project keeps a limited number of open drafts, so a list stays small. */
    private function room(Project $project, string $field): void
    {
        if (StatusReport::query()->where('project_id', $project->id)->where('status', 'draft')->count() >= self::MAX_DRAFTS) {
            throw ValidationException::withMessages([$field => __('projects:errors.report_drafts', ['max' => self::MAX_DRAFTS])]);
        }
    }

    /** One change of the reports of a project at a time, so periods and versions stay unique. */
    private function lock(Project $project): void
    {
        Project::query()->lockForUpdate()->findOrFail($project->id);
    }

    /** @param array<string, mixed> $more */
    private function record(string $what, StatusReport $report, User $actor, array $more = []): void
    {
        $this->audit->record("projects.status_report.{$what}", $report, ['project_id' => $report->project_id, 'period_from' => $report->period_from->toDateString(), 'period_to' => $report->period_to->toDateString(), 'version' => $report->version, ...$more], $actor);
    }
}
