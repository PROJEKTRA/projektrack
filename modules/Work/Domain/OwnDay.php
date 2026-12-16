<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Models\User;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Tasks a person changed or commented on that day, without those with booked time (PRD-AI-09). */
final class OwnDay
{
    private const int MAX = 15;

    private const int AHEAD = 100;

    public function __construct(private readonly Access $access, private readonly IssueReader $reader, private readonly IssueTimes $times, private readonly TenantContext $tenant) {}

    /**
     * The own open tasks for the dashboard: all with a date up to a limit, then a few without one.
     *
     * @return array{today: string, all: string, rows: list<array{id: string, key: string, title: string, project: string, project_id: string, status: string, due: ?string, href: string}>}
     */
    public function ahead(User $user): array
    {
        $mine = fn () => $this->access->visible(Issue::query(), $user)->where('assignee_id', $user->id)->where('status_category', '!=', 'done');
        $dated = $mine()->whereNotNull('due_date')->orderBy('due_date')->orderBy('id')->limit(self::AHEAD)->get();
        $rest = $mine()->whereNull('due_date')->orderByDesc('id')->limit(self::MAX)->get();

        return [
            'today' => now()->setTimezone($this->tenant->current()->timezone)->toDateString(),
            'all' => route('work.index', ['assignee' => 'me'], false),
            'rows' => array_map(fn (array $r): array => ['id' => $r['id'], 'key' => $r['key'], 'title' => $r['title'], 'project' => $r['project'], 'project_id' => $r['project_id'], 'status' => $r['status_name'], 'due' => $r['due_date'], 'href' => route('work.show', $r['id'], false)], $this->reader->rows($dated->concat($rest))),
        ];
    }

    /** @return list<array{work_package_id: string, text: string}> */
    public function hints(User $user, string $date): array
    {
        $from = CarbonImmutable::parse($date, $user->timezone ?? $this->tenant->current()->timezone);
        $span = [$from->utc(), $from->addDay()->utc()];
        $issues = $this->access->visible(Issue::query(), $user)
            ->where(fn ($q) => $q->whereIn('id', IssueEvent::query()->where('actor_id', $user->id)->where('occurred_at', '>=', $span[0])->where('occurred_at', '<', $span[1])->select('issue_id'))
                ->orWhereIn('id', IssueComment::query()->where('author_id', $user->id)->where('created_at', '>=', $span[0])->where('created_at', '<', $span[1])->select('issue_id')))
            ->whereNotIn('id', IssueTime::query()->where('user_id', $user->id)->whereDate('work_date', $date)->select('issue_id'))
            ->orderBy('project_id')->orderBy('no')->limit(self::MAX)->get();
        $hints = [];
        foreach ($issues as $issue) {
            $package = $this->times->package($issue);
            if ($package !== null) {
                $hints[] = ['work_package_id' => $package, 'text' => "{$this->reader->key($issue)}: {$issue->title}"];
            }
        }

        return $hints;
    }
}
