<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain\Pql;

use App\I18n\Week;
use App\Models\User;
use App\Support\Contains;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\CustomFieldValue;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueComment;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\IssueLabel;
use Modules\Work\Domain\IssueWatcher;
use Modules\Work\Domain\Sprint;
use Modules\Work\Domain\WorkProject;

/**
 * Runs a query of the language on tasks. It only narrows the list it is
 * given, so what a person may not see stays out whatever the query says.
 *
 * Every condition is true or false, never unknown: a task without an assignee
 * is one where "assignee != Ana" holds.
 *
 * @phpstan-import-type Clause from PqlParser
 * @phpstan-import-type Node from PqlParser
 */
final class PqlSearch
{
    /** Columns that can be empty or sorted by. */
    private const array COLUMNS = ['title' => 'title', 'description' => 'description', 'assignee' => 'assignee_id', 'reporter' => 'reporter_id', 'sprint' => 'sprint_id', 'package' => 'work_package_id', 'parent' => 'parent_id', 'points' => 'points', 'estimate' => 'estimate_minutes', 'start' => 'start_date', 'due' => 'due_date', 'created' => 'created_at', 'updated' => 'updated_at', 'resolved' => 'resolved_at'];

    /** Fields whose changes are kept. */
    private const array EVENTS = ['status' => 'status', 'type' => 'issue_type_id', 'priority' => 'priority', 'assignee' => 'assignee_id', 'reporter' => 'reporter_id', 'title' => 'title', 'description' => 'description', 'label' => 'labels', 'sprint' => 'sprint_id', 'package' => 'work_package_id', 'parent' => 'parent_id', 'points' => 'points', 'estimate' => 'estimate_minutes', 'start' => 'start_date', 'due' => 'due_date'];

    public function __construct(private readonly PqlWords $words, private readonly TenantContext $tenant) {}

    /**
     * @param  Builder<Issue>  $query  tasks the person may see
     * @return bool whether the query also says in which order
     *
     * @throws PqlError
     */
    public function apply(Builder $query, string $pql, User $user): bool
    {
        $parsed = PqlParser::parse($pql);
        if ($parsed['where'] !== null) {
            $node = $parsed['where'];
            $query->where(fn (Builder $q) => $this->node($q, $node, $user));
        }
        foreach ($parsed['order'] as $by) {
            $this->order($query, $this->words->field($by['field']), $by['desc'], $by['field']);
        }

        return $parsed['order'] !== [];
    }

    /**
     * @param  Builder<Issue>  $q
     * @param  array<array-key, mixed>  $node
     */
    private function node(Builder $q, array $node, User $user): void
    {
        /** @var Node $node */
        if ($node['do'] === 'clause') {
            $this->clause($q, $node, $user);

            return;
        }
        foreach ($node['of'] as $part) {
            if (is_array($part)) {
                $inner = fn (Builder $b) => $this->node($b, $part, $user);
                match ($node['do']) {
                    'or' => $q->orWhere($inner),
                    'not' => $q->whereNot($inner),
                    default => $q->where($inner),
                };
            }
        }
    }

    /**
     * @param  Builder<Issue>  $q
     * @param  Clause  $c
     */
    private function clause(Builder $q, array $c, User $user): void
    {
        $field = $this->words->field($c['field']);
        $refuse = fn (): PqlError => PqlError::at('not_so', $c['field']);
        if ($c['op'] === 'changed' || $c['op'] === 'was') {
            $column = $field instanceof CustomField ? "field:{$field->id}" : self::EVENTS[$field] ?? throw $refuse();
            $c['op'] === 'was' ? $this->was($q, $field === 'status' ? $c['values'][0] : throw $refuse()) : $this->changed($q, $column, $c, $user);

            return;
        }
        if ($field instanceof CustomField) {
            $this->own($q, $field, $c, $user);

            return;
        }
        if ($c['op'] === 'empty') {
            match ($field) {
                'label' => $q->whereNotIn('id', IssueLabel::query()->select('issue_id')),
                'watcher' => $q->whereNotIn('id', IssueWatcher::query()->where('watching', true)->select('issue_id')),
                'comment' => $q->whereNotIn('id', IssueComment::query()->select('issue_id')),
                'description' => $q->where(fn (Builder $b) => $b->whereNull('description')->orWhere('description', '')),
                default => $q->whereNull(self::COLUMNS[$field] ?? throw $refuse()),
            };

            return;
        }
        $kind = PqlWords::FIELDS[$field] ?? 'choice';
        if (! in_array($c['op'], self::signs($kind), true)) {
            throw $refuse();
        }
        $q->where(function (Builder $any) use ($field, $kind, $c, $user): void {
            foreach ($c['values'] as $value) {
                $any->orWhere(fn (Builder $b) => match ($kind) {
                    'text' => $this->text($b, $field, $c['op'], $value),
                    'number', 'hours' => $b->whereNotNull(self::COLUMNS[$field])->where(self::COLUMNS[$field], $c['op'], $kind === 'hours' ? self::minutes($value) : self::number($value)),
                    'date' => $this->day($b, self::COLUMNS[$field], $c['op'], $this->date($value, $user)),
                    'moment' => $this->moment($b, self::COLUMNS[$field], $c['op'], $value, $user),
                    'priority' => $b->whereIn('priority', $this->priorities($c['op'], $this->words->priority($value))),
                    'key' => $this->key($b, $field, $value),
                    'person' => $this->person($b, $field, $value, $user),
                    default => $this->choice($b, $field, $value, $user),
                });
            }
        });
    }

    /** @return list<string> signs a kind of field understands */
    private static function signs(string $kind): array
    {
        return match ($kind) {
            'text' => ['=', '~'],
            'number', 'hours', 'date', 'moment', 'priority' => ['=', '<', '<=', '>', '>='],
            default => ['='],
        };
    }

    /** @param Builder<Issue> $b */
    private function choice(Builder $b, string $field, string $value, User $user): void
    {
        match ($field) {
            'project' => $b->whereIn('project_id', $this->words->projects($value, $user)),
            'customer' => $b->whereIn('project_id', $this->words->customers($value, $user)),
            'type' => $b->whereIn('issue_type_id', $this->words->types($value)),
            'category' => $b->where('status_category', $this->words->category($value)),
            'label' => $b->whereIn('id', IssueLabel::query()->where('name', mb_strtolower($value))->select('issue_id')),
            'sprint' => $b->whereNotNull('sprint_id')->whereIn('sprint_id', strtolower($value) === 'opensprints()' ? Sprint::query()->where('state', 'active')->select('id') : $this->words->sprints($value, $user)),
            'package' => $b->whereNotNull('work_package_id')->whereIn('work_package_id', $this->words->packages($value, $user)),
            default => $this->status($b, $value),
        };
    }

    /** @param Builder<Issue> $b */
    private function status(Builder $b, string $value): void
    {
        $b->where(function (Builder $any) use ($value): void {
            foreach ($this->words->statuses($value) as $workflow => $keys) {
                $any->orWhere(fn (Builder $q) => $q->where('workflow_id', $workflow)->whereIn('status', $keys));
            }
        });
    }

    /** @param Builder<Issue> $b */
    private function person(Builder $b, string $field, string $value, User $user): void
    {
        $ids = $this->who($value, $user);
        $field === 'watcher' ? $b->whereIn('id', IssueWatcher::query()->where('watching', true)->whereIn('user_id', $ids)->select('issue_id')) : $b->whereNotNull(self::COLUMNS[$field])->whereIn(self::COLUMNS[$field], $ids);
    }

    /** @return list<string> */
    private function who(string $value, User $user): array
    {
        return strtolower($value) === 'currentuser()' ? [$user->id] : $this->words->people($value, $user);
    }

    /** @param Builder<Issue> $b */
    private function key(Builder $b, string $field, string $value): void
    {
        if (preg_match('/^([a-z][a-z0-9]*)-(\d{1,9})\z/i', $value, $m) !== 1) {
            throw PqlError::at('no_value', $value);
        }
        $one = fn (Builder $q): Builder => $q->where('no', (int) $m[2])->whereIn('project_id', WorkProject::query()->where('key', strtoupper($m[1]))->select('project_id'));
        $field === 'key' ? $one($b) : $b->whereNotNull('parent_id')->whereIn('parent_id', $one(Issue::query())->select('id'));
    }

    /** @param Builder<Issue> $b */
    private function text(Builder $b, string $field, string $op, string $value): void
    {
        $whole = $op === '=';
        $title = fn (Builder $q) => Contains::where($q, 'title', $value, $whole);
        $description = fn (Builder $q) => Contains::where($q->whereNotNull('description'), 'description', $value, $whole);
        $comments = IssueComment::query()->where(fn (Builder $q) => Contains::where($q, 'body', $value, $whole))->select('issue_id');
        match ($field) {
            'comment' => $b->whereIn('id', $comments),
            'text' => $b->where($title)->orWhere($description)->orWhereIn('id', $comments),
            'description' => $b->where($description),
            default => $b->where($title),
        };
    }

    /** @param Builder<Issue>|Builder<CustomFieldValue> $b */
    private function day(Builder $b, string $column, string $op, string $date): void
    {
        $b->whereNotNull($column)->whereDate($column, $op, $date);
    }

    /**
     * A day in the time zone of the person, against a moment.
     *
     * @param  Builder<Issue>|Builder<IssueEvent>  $b
     */
    private function moment(Builder $b, string $column, string $op, string $value, User $user): void
    {
        $start = CarbonImmutable::createFromFormat('!Y-m-d', $this->date($value, $user), $this->zone($user)) ?? throw PqlError::at('date', $value);
        [$from, $to] = [$start->utc(), $start->addDay()->utc()];
        $b->whereNotNull($column);
        match ($op) {
            '<' => $b->where($column, '<', $from),
            '<=' => $b->where($column, '<', $to),
            '>' => $b->where($column, '>=', $to),
            '>=' => $b->where($column, '>=', $from),
            default => $b->where($column, '>=', $from)->where($column, '<', $to),
        };
    }

    /** @param Builder<Issue> $q */
    private function was(Builder $q, string $value): void
    {
        $q->where(function (Builder $any) use ($value): void {
            foreach ($this->words->statuses($value) as $workflow => $keys) {
                $any->orWhere(fn (Builder $b) => $b->where('workflow_id', $workflow)->where(fn (Builder $s) => $s->whereIn('status', $keys)
                    ->orWhereIn('id', IssueEvent::query()->where('field', 'status')->where(fn (Builder $e) => $e->whereIn('old_value', $keys)->orWhereIn('new_value', $keys))->select('issue_id'))));
            }
        });
    }

    /**
     * @param  Builder<Issue>  $q
     * @param  Clause  $c
     */
    private function changed(Builder $q, string $column, array $c, User $user): void
    {
        $events = IssueEvent::query()->where('field', $column);
        if (isset($c['after'])) {
            $this->moment($events, 'occurred_at', '>', $c['after'], $user);
        }
        if (isset($c['before'])) {
            $this->moment($events, 'occurred_at', '<', $c['before'], $user);
        }
        $q->whereIn('id', $events->select('issue_id'));
    }

    /**
     * @param  Builder<Issue>  $q
     * @param  Clause  $c
     */
    private function own(Builder $q, CustomField $field, array $c, User $user): void
    {
        $values = CustomFieldValue::query()->where('custom_field_id', $field->id);
        if ($c['op'] === 'empty') {
            $q->whereNotIn('id', $values->select('issue_id'));

            return;
        }
        if (! in_array($c['op'], self::signs(['text' => 'text', 'number' => 'number', 'date' => 'date'][$field->kind] ?? 'choice'), true)) {
            throw PqlError::at('not_so', $field->name);
        }
        $values->where(function (Builder $any) use ($field, $c, $user): void {
            foreach ($c['values'] as $value) {
                $any->orWhere(fn (Builder $b) => match ($field->kind) {
                    'number' => $b->where('value_number', $c['op'], self::number($value)),
                    'date' => $this->day($b, 'value_date', $c['op'], $this->date($value, $user)),
                    'user' => $b->whereIn('value_string', $this->who($value, $user)),
                    'text' => Contains::where($b, 'value_string', $value, $c['op'] === '='),
                    default => $b->whereIn('value_string', $this->words->choices($field, $value)),
                });
            }
        });
        $q->whereIn('id', $values->select('issue_id'));
    }

    /** @param Builder<Issue> $q what is empty comes last either way */
    private function order(Builder $q, string|CustomField $field, bool $desc, string $name): void
    {
        $way = $desc ? 'desc' : 'asc';
        if ($field instanceof CustomField) {
            if (! in_array($field->kind, ['text', 'number', 'date'], true)) {
                throw PqlError::at('no_order', $name);
            }
            $value = fn (): Builder => CustomFieldValue::query()->where('custom_field_id', $field->id)->whereColumn('custom_field_values.issue_id', 'issues.id');
            $q->orderByDesc($value()->selectRaw('count(*)'))->orderBy($value()->select($field->column())->limit(1), $way);

            return;
        }
        if ($field === 'priority') {
            // Upwards is from the lowest to the highest.
            $order = array_reverse(Issue::PRIORITIES);
            if ($desc) {
                $q->orderByRaw('case priority when ? then 0 when ? then 1 when ? then 2 when ? then 3 when ? then 4 else 9 end desc', $order);
            } else {
                $q->orderByRaw('case priority when ? then 0 when ? then 1 when ? then 2 when ? then 3 when ? then 4 else 9 end', $order);
            }

            return;
        }
        if ($field === 'key') {
            $q->orderBy('project_id', $way)->orderBy('no', $way);

            return;
        }
        if (! isset(self::COLUMNS[$field]) || ! in_array(PqlWords::FIELDS[$field], ['text', 'number', 'hours', 'date', 'moment'], true) || $field === 'description') {
            throw PqlError::at('no_order', $name);
        }
        $column = self::COLUMNS[$field];
        // Empty ones last, whatever the direction and the database.
        match ($column) {
            'points' => $q->orderByRaw('case when points is null then 1 else 0 end'),
            'estimate_minutes' => $q->orderByRaw('case when estimate_minutes is null then 1 else 0 end'),
            'start_date' => $q->orderByRaw('case when start_date is null then 1 else 0 end'),
            'due_date' => $q->orderByRaw('case when due_date is null then 1 else 0 end'),
            'resolved_at' => $q->orderByRaw('case when resolved_at is null then 1 else 0 end'),
            default => $q,
        };
        $q->orderBy($column, $way);
    }

    /** @return list<string> "priority > normal" is what is more important */
    private function priorities(string $op, string $than): array
    {
        $at = array_search($than, Issue::PRIORITIES, true);

        return array_values(array_filter(Issue::PRIORITIES, fn (string $p, int $i): bool => match ($op) {
            '>' => $i < $at,
            '>=' => $i <= $at,
            '<' => $i > $at,
            '<=' => $i >= $at,
            default => $i === $at,
        }, ARRAY_FILTER_USE_BOTH));
    }

    /** "2026-12-24", "-7d", "+2w", today() and the like, as a day of the person. */
    private function date(string $value, User $user): string
    {
        $today = CarbonImmutable::now($this->zone($user))->startOfDay();
        $found = match (strtolower($value)) {
            'today()' => $today,
            'startofweek()' => Week::first($today),
            'endofweek()' => Week::first($today)->addDays(6),
            'startofmonth()' => $today->startOfMonth(),
            'endofmonth()' => $today->endOfMonth(),
            default => null,
        };
        if ($found === null && preg_match('/^([+-]?)(\d{1,4})([dwm])\z/i', $value, $m) === 1) {
            $n = (int) $m[2] * ($m[1] === '-' ? -1 : 1);
            $found = match (strtolower($m[3])) {
                'w' => $today->addWeeks($n),
                'm' => $today->addMonthsNoOverflow($n),
                default => $today->addDays($n),
            };
        }
        if ($found === null && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $value;
        }

        return $found?->toDateString() ?? throw PqlError::at('date', $value);
    }

    private function zone(User $user): string
    {
        return $user->timezone ?? $this->tenant->current()->timezone;
    }

    private static function number(string $value): string
    {
        return preg_match('/^-?\d{1,14}(?:[.,]\d{1,4})?\z/', $value) === 1 ? str_replace(',', '.', $value) : throw PqlError::at('number', $value);
    }

    /** "1:30" or "1.5" as minutes. */
    private static function minutes(string $value): int
    {
        if (preg_match('/^(\d{1,5}):([0-5]\d)\z/', $value, $m) === 1) {
            return (int) $m[1] * 60 + (int) $m[2];
        }
        if (preg_match('/^(\d{1,5})(?:[.,](\d{1,2}))?\z/', $value, $m) === 1) {
            return intdiv(((int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0')) * 60 + 50, 100);
        }

        throw PqlError::at('number', $value);
    }
}
