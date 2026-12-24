<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\CommandWindow\Domain;

use App\Ai\Gateway;
use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Modules\Invoices\Contracts\BillableQuotes;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Work\Contracts\TaskChoices;

/**
 * Turns a typed command into a filled form. Only the typed text goes to the
 * model. What it answers is taken only in exactly the shapes below; names and
 * numbers are matched here, among what the person may see and do. Nothing is
 * changed: the person confirms, and the action of the module checks again.
 *
 * @phpstan-type Person array{value: string, text: string}
 * @phpstan-type Option array{value: string, text: string, type: string|null, people: list<Person>}
 * @phpstan-type Result array{outcome: 'proposal'|'cannot'|'not_allowed'|'no_match', message: string|null, action: string|null, title: string|null, from: string|null, to: string|null, options: list<Option>}
 * @phpstan-type Given array{action: string, project: string|null, title: string|null, task: string|null, person: string|null, from: string|null, to: string|null, quote: string|null}
 */
final class Interpreter
{
    public const string USE_CASE = 'command_window.command';

    /** @var array<string, list<string>> action => the fields it has, no others */
    private const array ACTIONS = [
        'create_task' => ['project', 'title'],
        'assign_task' => ['task', 'person'],
        'invoice_time' => ['project', 'from', 'to'],
        'invoice_quote' => ['quote'],
    ];

    private const string TASK = <<<'TEXT'
        Today is %s. The command is what a person typed into the application. Answer with exactly one of these JSON objects, with these keys and no others:
        {"action":"create_task","project":name or number of the project, or null,"title":title of the new task}
        {"action":"assign_task","task":key of the task such as "PORT-12", else words of its title, or null,"person":name of the person, "@me" for the person who types, or null}
        {"action":"invoice_time","project":name or number of the project, or null,"from":"YYYY-MM-DD" or null,"to":"YYYY-MM-DD" or null}
        {"action":"invoice_quote","quote":number of the accepted quote, else its customer or title, or null}
        {"action":"none"}
        A "ticket" is a task. Write names in their base form. Give "from" and "to" both or neither. Use "none" for everything else, such as deleting, issuing, sending, cancelling, payments or rights, and for more than one action at once.
        TEXT;

    /** What a token must be able to read for the matches of each action. */
    private const array SCOPES = ['create_task' => ['work:read'], 'assign_task' => ['work:read'], 'invoice_time' => ['invoices:read', 'projects:read'], 'invoice_quote' => ['quotes:read']];

    public function __construct(
        private readonly Gateway $gateway,
        private readonly TaskChoices $tasks,
        private readonly ProjectDirectory $projects,
        private readonly BillableQuotes $quotes,
        private readonly TenantModules $modules,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array{request: string, outcome: string, message: string|null, action: string|null, title: string|null, from: string|null, to: string|null, options: list<Option>} */
    public function propose(string $command, User $user): array
    {
        $answer = $this->gateway->ask($user, self::USE_CASE, ['commands' => $command], sprintf(self::TASK, $this->today()));
        $given = self::read($answer->fields);
        // An API token or app reads only what its scopes allow, whatever the typed text asks for.
        $token = $user->currentAccessToken();
        $unread = $token instanceof ApiToken ? array_filter(self::SCOPES[$given['action'] ?? ''] ?? [], fn (string $scope): bool => ! $token->can($scope)) : [];

        $result = $unread !== [] ? self::refusal('not_allowed') : match ($given['action'] ?? null) {
            'create_task' => $this->createTask($user, $given['project'], (string) $given['title']),
            'assign_task' => $this->assignTask($user, $given['task'], $given['person']),
            'invoice_time' => $this->invoiceTime($user, $given['project'], $given['from'], $given['to']),
            'invoice_quote' => $this->invoiceQuote($user, $given['quote']),
            default => self::refusal('cannot'),
        };
        // Nothing to take: the log says so at once.
        if ($result['outcome'] !== 'proposal') {
            $this->gateway->decided($answer->request, false, null);
        }

        return ['request' => $answer->request, ...$result];
    }

    /**
     * Strict: a known action with its own keys only, each a short text or nothing.
     *
     * @param  array<array-key, mixed>  $fields
     * @return Given|null null for anything unexpected
     */
    private static function read(array $fields): ?array
    {
        $action = $fields['action'] ?? null;
        if (! is_string($action) || ! isset(self::ACTIONS[$action]) || array_diff(array_keys($fields), ['action', ...self::ACTIONS[$action]]) !== []) {
            return null;
        }
        $given = ['action' => $action, 'project' => null, 'title' => null, 'task' => null, 'person' => null, 'from' => null, 'to' => null, 'quote' => null];
        foreach (self::ACTIONS[$action] as $key) {
            $value = $fields[$key] ?? null;
            if ($value !== null && (! is_string($value) || mb_strlen($value) > 255)) {
                return null;
            }
            $value = trim((string) $value);
            $given[$key] = $value === '' ? null : $value;
        }
        if ($action === 'create_task' && $given['title'] === null) {
            return null;
        }
        if ($action === 'invoice_time' && ($given['from'] !== null || $given['to'] !== null)
            && (! self::isDay($given['from']) || ! self::isDay($given['to']) || $given['from'] > $given['to'])) {
            return null;
        }

        return $given;
    }

    /** @return Result */
    private function createTask(User $user, ?string $wanted, string $title): array
    {
        if (! $this->modules->isEnabled('work')) {
            return self::refusal('cannot');
        }
        $projects = $this->tasks->projects($user);
        if ($projects === []) {
            // Whoever may everywhere and finds none has no project; everybody else may not.
            return $user->can('work.create') ? self::refusal('no_match', 'project') : self::refusal('not_allowed');
        }
        $options = [];
        foreach (self::matching($wanted, $projects, fn (array $p): array => [$p['number'], $p['name']]) as $project) {
            $type = $this->tasks->type($project['id']);
            if ($type !== null) {
                $options[] = self::option($project['id'], "{$project['number']} {$project['name']}", $type);
            }
        }

        return $options === [] ? self::refusal('no_match', 'project') : self::proposal('create_task', $options, title: $title);
    }

    /** @return Result */
    private function assignTask(User $user, ?string $task, ?string $person): array
    {
        if (! $this->modules->isEnabled('work')) {
            return self::refusal('cannot');
        }
        $found = $task === null ? [] : $this->tasks->find($user, $task);
        if ($found === []) {
            return self::refusal('no_match', 'task');
        }
        $options = [];
        $may = $others = false;
        foreach ($found as $one) {
            $may = $may || $one['people'] !== [];
            $others = $others || $one['others'];
            $people = [];
            foreach ($one['people'] as $id => $name) {
                $people[] = ['value' => (string) $id, 'text' => $name];
            }
            $people = match ($person) {
                null => $people,
                '@me' => array_values(array_filter($people, fn (array $p): bool => $p['value'] === $user->id)),
                default => self::matching($person, $people, fn (array $p): array => [$p['text']]),
            };
            if ($people !== []) {
                $options[] = self::option($one['id'], "{$one['key']} {$one['title']}", people: $people);
            }
        }
        if ($options !== []) {
            return self::proposal('assign_task', $options);
        }

        // Who may only take a task for themselves is told so, not that the other person is unknown.
        return $may && $others ? self::refusal('no_match', 'person') : self::refusal('not_allowed');
    }

    /** @return Result */
    private function invoiceTime(User $user, ?string $wanted, ?string $from, ?string $to): array
    {
        if (! $this->modules->isEnabled('invoices')) {
            return self::refusal('cannot');
        }
        if (! $user->can('invoices.view') || ! $user->can('invoices.create')) {
            return self::refusal('not_allowed');
        }
        // The projects the invoices page offers.
        $options = array_map(fn (array $p): array => self::option($p['id'], "{$p['number']} {$p['name']}"),
            self::matching($wanted, $this->projects->active(), fn (array $p): array => [$p['number'], $p['name']]));
        if ($options === []) {
            return self::refusal('no_match', 'project');
        }
        // Without a period the one that page offers: the month before.
        $last = now($this->tenant->current()->timezone)->startOfMonth()->subMonth();

        return self::proposal('invoice_time', $options, from: $from ?? $last->toDateString(), to: $to ?? $last->endOfMonth()->toDateString());
    }

    /** @return Result */
    private function invoiceQuote(User $user, ?string $wanted): array
    {
        if (! $this->quotes->offered($user) || ! $user->can('invoices.view')) {
            return self::refusal('not_allowed');
        }
        $options = array_map(fn (array $q): array => self::option($q['id'], "{$q['number']} {$q['company']}: {$q['title']}"),
            self::matching($wanted, $this->quotes->waiting($user), fn (array $q): array => [$q['number'], $q['company'], $q['title']]));

        return $options === [] ? self::refusal('no_match', 'quote') : self::proposal('invoice_quote', $options);
    }

    /**
     * Whole number or name first; else every one that has each typed word at the
     * start of one of its words. Without a name all of them: the person chooses.
     *
     * @template T
     *
     * @param  list<T>  $all
     * @param  callable(T): list<string>  $names
     * @return list<T>
     */
    private static function matching(?string $wanted, array $all, callable $names): array
    {
        if ($wanted === null) {
            return $all;
        }
        $wanted = self::fold($wanted);
        $exact = array_values(array_filter($all, fn (mixed $one): bool => in_array($wanted, array_map(self::fold(...), $names($one)), true)));
        $words = self::words($wanted);
        if ($exact !== [] || $words === []) {
            return $exact;
        }

        return array_values(array_filter($all, fn (mixed $one): bool => array_any($names($one), function (string $name) use ($words): bool {
            $have = self::words(self::fold($name));

            return array_all($words, fn (string $word): bool => array_any($have, fn (string $h): bool => str_starts_with($h, $word)));
        })));
    }

    /** Without case and, where the letters have a plain form, without diacritics. */
    private static function fold(string $text): string
    {
        $plain = Str::ascii($text);

        return mb_strtolower(trim($plain === '' ? $text : $plain));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function isDay(?string $day): bool
    {
        return $day !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $day, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function today(): string
    {
        return now($this->tenant->current()->timezone)->toDateString();
    }

    /**
     * @param  list<Person>  $people
     * @return Option
     */
    private static function option(string $value, string $text, ?string $type = null, array $people = []): array
    {
        return ['value' => $value, 'text' => $text, 'type' => $type, 'people' => $people];
    }

    /**
     * @param  list<Option>  $options
     * @return Result
     */
    private static function proposal(string $action, array $options, ?string $title = null, ?string $from = null, ?string $to = null): array
    {
        return ['outcome' => 'proposal', 'message' => null, 'action' => $action, 'title' => $title, 'from' => $from, 'to' => $to, 'options' => $options];
    }

    /**
     * @param  'cannot'|'not_allowed'|'no_match'  $why
     * @return Result
     */
    private static function refusal(string $why, ?string $what = null): array
    {
        $message = __($what === null ? "command_window:{$why}" : "command_window:{$why}.{$what}");

        return ['outcome' => $why, 'message' => is_string($message) ? $message : null, 'action' => null, 'title' => null, 'from' => null, 'to' => null, 'options' => []];
    }
}
