<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Ai\Gateway;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;

/**
 * A suggestion for the three texts of a draft status report (BL-060, ADR-0009). The report is read and never
 * changed: the person edits the text and saves it like any other. The figures are those of the draft, in
 * "hours" (also period, health and plan); the project, the milestones and the texts of the report before are
 * "texts". No money is part of it, and the names of the project and of the customer are handed to the gateway to
 * be hidden (when the company keeps hiding personal data on) before it goes.
 */
final class StatusReportDraft
{
    public const string USE = 'projects.status_report';

    private const int MAX_TEXT = 4000;

    /** Milestones sent: the earliest ones, so the input stays far below the limit of the gateway. */
    private const int MAX_MILESTONES = 30;

    private const int MAX_NAME = 200;

    private const array FIELDS = ['highlights', 'risks', 'next_steps'];

    private const string TASK = 'Write the parts of a status report for the customer of the project. Answer with a JSON object with the keys "highlights" (what was achieved in the period), "risks" (what may endanger time, scope or budget) and "next_steps" (what comes next). Each value is plain text of at most 3500 characters, in short sentences or lines that start with a dash. Neutral and factual wording, no promises, no blame, no money amounts. Use only the figures and facts given; where one is missing, say that there is no data.';

    public function __construct(
        private readonly Gateway $gateway,
        private readonly StatusReports $reports,
        private readonly CompanyDirectory $companies,
    ) {}

    /** @return array{request: string, highlights: string, risks: string, next_steps: string} nothing of it is saved */
    public function suggest(Project $project, string $id, User $user): array
    {
        $report = StatusReport::query()->where('project_id', $project->id)->findOrFail(strtolower($id));
        if ($report->status !== 'draft') {
            throw ValidationException::withMessages(['report' => __('projects:errors.report_sealed')]);
        }
        $figures = $this->reports->figures($project, $report);
        $before = StatusReport::query()->where('project_id', $project->id)->where('status', 'approved')->whereDate('period_to', '<', $report->period_from->toDateString())->orderByDesc('period_to')->orderByDesc('version')->first();
        $minutes = fn (?int $m): string => $m === null ? 'no data' : sprintf('%d:%02d h', intdiv($m, 60), $m % 60);
        $hours = implode("\n", [
            "Period: {$report->period_from->toDateString()} to {$report->period_to->toDateString()}",
            "Health of the project: {$report->health}",
            'Booked in the period: '.$minutes($figures['period_booked_minutes']),
            'Approved in the period: '.$minutes($figures['period_approved_minutes']),
            'Booked to date: '.$minutes($figures['booked_minutes']),
            'Approved to date: '.$minutes($figures['approved_minutes']),
            'Planned hours: '.$minutes($figures['planned_minutes']),
            // Only for those who may see the budget of the project (BL-124).
            ...($user->can('projects.budget.view', $project) ? ['Hour budget: '.$minutes($figures['budget_minutes'])] : []),
            'Time entries of the period not approved yet: '.($figures['open_entries'] ?? 0),
        ]);
        $milestones = array_slice($figures['milestones'], 0, self::MAX_MILESTONES);
        $total = count($figures['milestones']);
        $texts = "Project: {$project->name}\nMilestones".($total > count($milestones) ? ' ('.count($milestones)." of {$total} shown)" : '').":\n"
            .implode("\n", array_map(fn (array $m): string => '- '.mb_substr(trim((string) preg_replace('/\s+/u', ' ', $m['name'])), 0, self::MAX_NAME)." (due {$m['due_date']}, {$m['status']})", $milestones))
            .($milestones === [] ? "none\n" : "\n")
            .($before === null ? "Report before: none\n" : "Report before, period {$before->period_from->toDateString()} to {$before->period_to->toDateString()}:\nHighlights: {$before->highlights}\nRisks: {$before->risks}\nNext steps: {$before->next_steps}\n");

        $answer = $this->gateway->ask($user, self::USE, ['hours' => $hours, 'texts' => $texts], self::TASK, null, $this->names($project));

        $given = [];
        foreach (self::FIELDS as $field) {
            $given[$field] = is_string($answer->fields[$field] ?? null) ? self::cut(self::clean($answer->fields[$field])) : '';
        }
        if (implode('', $given) === '') {
            // Nothing to take: the log says so.
            $this->gateway->decided($answer->request, false, $user->id);

            throw ValidationException::withMessages(['ai' => __('ai:errors.form')]);
        }

        return ['request' => $answer->request, ...$given];
    }

    /**
     * What the gateway is asked to hide, besides the users: the project name and each word of it of four characters or
     * more, the legal and the short name of the customer. Only whole matches are hidden, which is the limit of the gateway.
     *
     * @return list<string>
     */
    private function names(Project $project): array
    {
        $company = $this->companies->billing($project->company_id, now()->toDateString())['name'] ?? '';
        $short = array_find($this->companies->choices(), fn (array $c): bool => $c['id'] === $project->company_id)['name'] ?? '';
        $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $project->name) ?: [], fn (string $w): bool => mb_strlen($w) >= 4);

        return [$project->name, ...$words, $company, $short];
    }

    /** Without control characters (tab and line break stay), direction controls and zero width characters. */
    private static function clean(string $text): string
    {
        return trim((string) preg_replace('/[^\P{Cc}\t\n]|[\x{202A}-\x{202E}\x{2066}-\x{2069}\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $text));
    }

    /** At most 4000 characters, at the end of a word when there is one. */
    private static function cut(string $text): string
    {
        if (mb_strlen($text) <= self::MAX_TEXT) {
            return $text;
        }
        $head = mb_substr($text, 0, self::MAX_TEXT);
        if (preg_match('/\s/u', mb_substr($text, self::MAX_TEXT, 1)) !== 1) {
            $head = preg_replace('/\s+\S*$/u', '', $head) ?? $head;
        }

        return rtrim($head);
    }
}
