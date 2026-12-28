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
use App\Assistant\Step;
use App\Models\User;
use Illuminate\Http\Request;
use Modules\Work\Contracts\TaskChoices;
use Modules\Work\Domain\Access;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueReader;
use Modules\Work\Domain\Issues;

/** "Ticket for Emir: renew the certificate, due Friday" (S-1862). */
final class CreateTask implements Action
{
    /** @var array<string, list<array{value: string, text: string}>> by project: twenty tasks ask for the same people */
    private array $teams = [];

    public function __construct(private readonly TaskChoices $tasks, private readonly Access $access, private readonly Issues $issues, private readonly IssueReader $reader) {}

    public function key(): string
    {
        return 'create_task';
    }

    public function module(): string
    {
        return 'work';
    }

    public function shape(): string
    {
        return '{"action":"create_task","project":name or number of the project,"title":title of the new task,"description":more about it,"person":who does it, "@me" for the person who types,"due":day,"priority":one of "highest","high","normal","low","lowest"}';
    }

    public function takes(): array
    {
        return ['project' => 'name', 'title' => 'text', 'description' => 'long', 'person' => 'name', 'due' => 'day', 'priority' => 'word'];
    }

    public function scopes(): array
    {
        return ['work:read', 'work:write'];
    }

    public function may(User $user): bool
    {
        // Whoever may everywhere, or makes the project first, and finds none has no project; everybody else may not.
        return $user->can('work.create') || $user->can('projects.create') || $this->tasks->projects($user) !== [];
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $context->assume('project', self::projectOf($context->page('issue')));
        $projects = array_map(fn (array $p): array => Names::option($p['id'], "{$p['number']} {$p['name']}", $p['number'], $p['name']), $this->tasks->projects($user));
        $project = $context->choice('project', 'project', 'work:field.project', $given->text('project'), $projects, 'work:assistant.no_project')->from($given, 'project');
        $fields = [$project, Field::of('title', 'work:field.title', $given->text('title'), true)->from($given, 'title'), Field::of('description', 'work:field.description', $given->text('description'), kind: 'long')->from($given, 'description')];
        if ($given->text('person') !== null) {
            [$people, $chosen, $notes] = $this->people($user, array_column($project->options, 'value'), (string) $given->text('person'));
            $fields[] = Field::choiceBy('assignee_id', 'work:field.assignee', 'project', $people, false, $chosen, $notes)->from($given, 'person');
        }
        // Also a day that cannot be read for certain: the field stays empty and says so.
        if ($given->text('due') !== null || $given->doubt('due') !== null) {
            $fields[] = Field::of('due_date', 'work:field.due_date', $given->text('due'), kind: 'day')->from($given, 'due');
        }
        if (($priority = $given->one('priority', Issue::PRIORITIES)) !== null) {
            $fields[] = self::priority($priority)->from($given, 'priority');
        }

        return new Step($fields, $given->text('title'), note: $given->unsure(['person' => 'work:field.assignee']));
    }

    public function run(User $user, array $values): Done
    {
        $project = is_string($values['project'] ?? null) ? $values['project'] : '';
        $this->access->project($project, $user, 'work.create');
        $request = Request::create('/', 'POST', [...array_diff_key($values, ['project' => 0]), 'issue_type_id' => $this->tasks->type($project)]);
        $issue = IssueController::create($request, $project, $this->access, $this->issues, $user);

        return new Done($issue->id, "{$this->reader->key($issue)} {$issue->title}", route('work.show', $issue->id, false));
    }

    public static function priority(string $value): Field
    {
        return Field::choice('priority', 'work:field.priority', Field::words('work:priority.', Issue::PRIORITIES), value: $value);
    }

    /**
     * What to know about the people a name fits: several, or one whose name only begins so, such as Emira for "Emir".
     *
     * @param  non-empty-list<array{value: string, text: string}>  $found
     */
    public static function unclear(string $wanted, array $found): ?string
    {
        return match (true) {
            count($found) > 1 => (string) __('core:assistant.several'),
            $wanted !== '@me' && ! Names::said($wanted, $found[0]['text']) => (string) __('core:assistant.partly'),
            default => null,
        };
    }

    private static function projectOf(?string $issue): ?string
    {
        $id = $issue === null ? null : Issue::query()->whereKey($issue)->value('project_id');

        return is_string($id) ? $id : null;
    }

    /**
     * Who it can be given to, per project, who is meant, and what to know. A name that fits nobody or several leaves the
     * choice open, and only where it fits one person for certain the others are not offered.
     *
     * @param  list<string>  $projects
     * @return array{array<string, list<array{value: string, text: string}>>, array<string, string>, array<string, string>}
     */
    private function people(User $user, array $projects, string $wanted): array
    {
        $self = [['value' => $user->id, 'text' => $user->name]];
        [$by, $chosen, $notes] = [[], [], []];
        foreach ($projects as $id) {
            // Of a project that is not made yet only the person who makes it is known.
            $all = str_starts_with($id, '@') || ! $this->access->may($user, 'work.assign', $id) ? $self
                : $this->teams[$id] ??= array_map(fn (string $value, string $text): array => ['value' => $value, 'text' => $text], array_keys($people = $this->access->people($id)), array_values($people));
            $found = $wanted === '@me' ? array_values(array_filter($all, fn (array $p): bool => $p['value'] === $user->id)) : Names::matching($wanted, $all, fn (array $p): array => [$p['text']]);
            $note = $found === [] ? (string) __('work:assistant.no_person') : self::unclear($wanted, $found);
            $by[$id] = $note === null ? $found : [...$found, ...array_values(array_filter($all, fn (array $p): bool => ! in_array($p, $found, true)))];
            if (count($found) === 1) {
                $chosen[$id] = $found[0]['value'];
            }
            if ($note !== null) {
                $notes[$id] = $note;
            }
        }

        return [$by, $chosen, $notes];
    }
}
