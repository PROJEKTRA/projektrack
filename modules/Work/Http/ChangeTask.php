<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Names;
use App\Assistant\Refused;
use App\Assistant\Step;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\TaskFinder;

/** "Assign PORT-12 to Amar", "PORT-12 is done", "move the due day of the backup to Friday" (S-1862). */
final class ChangeTask implements Action
{
    public function __construct(private readonly TaskFinder $tasks, private readonly Access $access, private readonly Issues $issues, private readonly IssueReader $reader) {}

    public function key(): string
    {
        return 'change_task';
    }

    public function module(): string
    {
        return 'work';
    }

    public function shape(): string
    {
        return '{"action":"change_task","task":key of the task such as "PORT-12", else words of its title,"person":who gets it, "@me" for the person who types,"status":its new status in the words of the command,"due":day,"priority":one of "highest","high","normal","low","lowest"}';
    }

    public function takes(): array
    {
        return ['task' => 'text', 'person' => 'text', 'status' => 'text', 'due' => 'day', 'priority' => 'text'];
    }

    public function scopes(): array
    {
        return ['work:read', 'work:write'];
    }

    public function may(User $user): bool
    {
        return $this->access->projectIds($user) !== [];
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $here = $context->page('issue');
        $wanted = $given->text('task');
        $found = $wanted !== null ? $this->tasks->matching($user, $wanted) : ($here === null ? [] : array_values($this->access->visible(Issue::query(), $user)->whereKey($here)->get()->all()));
        if ($found === []) {
            throw Refused::noMatch('work:assistant.no_task');
        }
        $people = $given->text('person') === null ? null : $this->people($user, $found, (string) $given->text('person'));
        [$status, $steps, $notes] = $given->text('status') === null ? [null, [], []] : $this->status($user, $found, (string) $given->text('status'));
        // Only tasks on which everything that was said can be done.
        $found = array_values(array_filter($found, fn (Issue $i): bool => ($people === null || isset($people[$i->id])) && ($status === null || isset($status[$i->id]))
            && ($given->text('due') === null && $given->text('priority') === null || $this->access->may($user, 'work.edit', $i->project_id))));
        if ($found === []) {
            throw Refused::notAllowed();
        }
        $fields = [Field::choice('task', 'work:assistant.task', array_map(fn (Issue $i): array => ['value' => $i->id, 'text' => "{$this->reader->key($i)} {$i->title}"], $found))];
        if ($people !== null) {
            $fields[] = Field::choiceBy('assignee_id', 'work:field.assignee', 'task', $people, noteBy: array_filter(array_map(fn (array $found): ?string => CreateTask::unclear((string) $given->text('person'), $found), $people), is_string(...)));
        }
        if ($status !== null) {
            $fields[] = Field::choiceBy('transition', 'work:field.status', 'task', $status, chosenBy: $steps, noteBy: $notes);
        }
        if ($given->text('due') !== null) {
            $fields[] = Field::of('due_date', 'work:field.due_date', $given->text('due'), true, 'day');
        }
        if (($priority = $given->one('priority', Issue::PRIORITIES)) !== null) {
            $fields[] = CreateTask::priority($priority);
        }
        if (count($fields) === 1) {
            throw new Refused('cannot');
        }

        return new Step($fields);
    }

    public function run(User $user, array $values): Done
    {
        $id = is_string($values['task'] ?? null) ? $values['task'] : '';
        // Together or not at all.
        $issue = DB::transaction(function () use ($user, $values, $id): Issue {
            $issue = $this->access->issue($id, $user);
            $row = array_intersect_key($values, ['assignee_id' => 0, 'due_date' => 0, 'priority' => 0]);
            if ($row !== []) {
                $issue = IssueController::change(Request::create('/', 'PATCH', $row), $id, $this->access, $this->issues, $user);
            }

            return isset($values['transition']) ? IssueController::transition(Request::create('/', 'POST', ['transition' => $values['transition']]), $id, $this->access, $this->issues, $user) : $issue;
        });

        return new Done($issue->id, "{$this->reader->key($issue)} {$issue->title}", route('work.show', $issue->id, false));
    }

    /**
     * @param  list<Issue>  $issues
     * @return array<string, non-empty-list<array{value: string, text: string}>> only the tasks that can go to one of them
     */
    private function people(User $user, array $issues, string $wanted): array
    {
        $by = [];
        $others = false;
        foreach ($issues as $issue) {
            $may = $this->access->may($user, 'work.assign', $issue->project_id);
            $others = $others || $may;
            // Whoever works on tasks may take one that nobody has.
            $people = $may ? [...$this->access->people($issue->project_id), $user->id => $user->name] : ($issue->assignee_id === null && $this->access->may($user, 'work.transition', $issue->project_id) ? [$user->id => $user->name] : []);
            $all = array_map(fn (string|int $id, string $name): array => ['value' => (string) $id, 'text' => $name], array_keys($people), array_values($people));
            $found = $wanted === '@me' ? array_values(array_filter($all, fn (array $p): bool => $p['value'] === $user->id)) : Names::matching($wanted, $all, fn (array $p): array => [$p['text']]);
            if ($found !== []) {
                $by[$issue->id] = $found;
            }
        }
        if ($by === []) {
            // Who may only take a task for themselves is told so, not that the other person is unknown.
            throw $others ? Refused::noMatch('work:assistant.no_person') : Refused::notAllowed();
        }

        return $by;
    }

    /**
     * @param  list<Issue>  $issues
     * @return array{array<string, list<array{value: string, text: string}>>, array<string, string>, array<string, string>} steps of the workflow that lead there and ask for nothing more, the one that is meant, and what to know
     */
    private function status(User $user, array $issues, string $wanted): array
    {
        [$by, $chosen, $notes] = [[], [], []];
        foreach ($issues as $issue) {
            $all = $this->reader->steps($issue, $user);
            // Said in other words, or in another language: the person chooses among all.
            $found = Names::matching($wanted, $all, fn (array $t): array => [$t['to'], $t['name']]);
            $steps = $found ?: $all;
            if ($steps !== []) {
                $by[$issue->id] = array_map(fn (array $t): array => ['value' => $t['key'], 'text' => $t['to']], $steps);
                if (count($found) === 1) {
                    $chosen[$issue->id] = $found[0]['key'];
                } elseif ($found === []) {
                    $notes[$issue->id] = (string) __('work:assistant.no_status');
                }
            }
        }

        return $by === [] ? throw Refused::noMatch('work:assistant.no_status') : [$by, $chosen, $notes];
    }
}
