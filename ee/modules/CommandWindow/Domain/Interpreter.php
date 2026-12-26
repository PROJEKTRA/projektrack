<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\CommandWindow\Domain;

use App\Ai\Gateway;
use App\Assistant\Action;
use App\Assistant\Actions;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Given;
use App\Assistant\Refused;
use App\Models\ApiToken;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;

/**
 * Turns a typed command into filled forms, one for each thing it asks for. Only
 * the typed text goes to the model. What it answers is taken only in exactly the
 * shapes the actions of the modules name; names and numbers are matched there,
 * among what the person may see and do. Nothing is changed: the person confirms,
 * and the action checks again.
 *
 * @phpstan-type Proposed array{action: string|null, title: string|null, name: string|null, makes: string|null, fields: list<\App\Assistant\Field>, message: string|null, note: string|null}
 */
final class Interpreter
{
    public const string USE_CASE = 'command_window.command';

    public const int MOST = 20;

    private const string TASK = <<<'TEXT'
        Today is %s. The command is what a person typed into the application. Answer with {"steps":[...],"more":false}. Each step is one of these JSON objects, with these keys and no others; a key is null when the command does not say it:
        %s
        {"action":"none","about":one of "tasks","projects","customers","invoices","quotes","time","expenses","absences","users","settings", or null}
        One step for each thing the command asks for, in the order in which they are needed: a new customer before their project, a project before its tasks. At most %d steps; "more" is true when there were more. A "ticket" is a task. Write names in their base form. Days are "YYYY-MM-DD"; a weekday means the coming one. Numbers are plain, such as 80.5, without currency. Use "none" for everything else, such as deleting, issuing, sending, cancelling, approving, payments or rights.
        TEXT;

    /** Where a person does what the assistant does not do: route, right and title. */
    private const array PAGES = [
        'tasks' => ['work.index', 'work.view', 'work:title'], 'projects' => ['projects.index', 'projects.view', 'projects:title'], 'customers' => ['crm.companies.index', 'crm.view', 'crm:title'], 'invoices' => ['invoices.index', 'invoices.view', 'invoices:title'], 'quotes' => ['quotes.index', 'quotes.view', 'quotes:title'],
        'time' => ['timesheets.index', 'timesheets.book', 'timesheets:title'], 'expenses' => ['expenses.index', 'expenses.submit', 'expenses:title'], 'absences' => ['absences.index', 'absences.request', 'absences:title'], 'users' => ['admin.users.index', 'core.users.manage', 'core:nav.users'], 'settings' => ['admin.settings.index', 'core.settings.manage', 'core:nav.admin_settings'],
    ];

    public function __construct(
        private readonly Gateway $gateway,
        private readonly Actions $actions,
        private readonly TenantModules $modules,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @param  array<string, string>  $page  ids of what the page shows
     * @return array{request: string, outcome: string, message: string|null, link: array{url: string, text: string}|null, more: bool, steps: list<Proposed>}
     */
    public function propose(string $command, User $user, array $page = []): array
    {
        $offered = $this->actions->offered($this->modules);
        $now = now($this->tenant->current()->timezone);
        $answer = $this->gateway->ask($user, self::USE_CASE, ['commands' => $command], sprintf(self::TASK, "{$now->toDateString()}, a {$now->englishDayOfWeek}", implode("\n", array_map(fn (Action $a): string => $a->shape(), $offered)), self::MOST));
        $given = is_array($answer->fields['steps'] ?? null) ? array_values($answer->fields['steps']) : [];
        $context = new Context($page);
        $steps = [];
        $link = null;
        $last = null;
        foreach (array_slice($given, 0, self::MOST) as $one) {
            $one = is_array($one) ? $one : [];
            $action = is_string($one['action'] ?? null) ? $offered[$one['action']] ?? null : null;
            try {
                $values = $action === null ? null : self::read($action, $one);
                if ($action === null || $values === null) {
                    $link ??= $this->page($user, $one['about'] ?? null);
                    throw new Refused('cannot');
                }
                if (! $action->may($user) || ! self::reaches($user, $action)) {
                    throw Refused::notAllowed();
                }
                $step = $action->propose($user, new Given($values), $context);
                $context->add(count($steps), $step);
                $steps[] = ['action' => $action->key(), 'title' => self::text("{$action->module()}:assistant.{$action->key()}"), 'name' => $step->name, 'makes' => $step->makes, 'fields' => $step->fields, 'message' => null, 'note' => $step->note];
            } catch (Refused $e) {
                $last = $e;
                $steps[] = ['action' => null, 'title' => $action === null ? null : self::text("{$action->module()}:assistant.{$action->key()}"), 'name' => null, 'makes' => null, 'fields' => [], 'message' => $e->getMessage() !== '' ? $e->getMessage() : self::text("command_window:{$e->why}"), 'note' => null];
            }
        }
        $filled = array_any($steps, fn (array $s): bool => $s['action'] !== null);
        // Nothing to take: the log says so at once.
        if (! $filled) {
            $this->gateway->decided($answer->request, false, null);
        }

        return [
            'request' => $answer->request, 'outcome' => $filled ? 'proposal' : ($last === null ? 'cannot' : $last->why),
            'message' => $filled ? null : ($steps[0]['message'] ?? self::text('command_window:cannot')), 'link' => $link,
            'more' => count($given) > self::MOST || ($answer->fields['more'] ?? false) === true, 'steps' => $filled ? $steps : [],
        ];
    }

    /** @param array<string, mixed> $values */
    public function run(string $key, User $user, array $values): Done
    {
        $action = $this->actions->offered($this->modules)[$key] ?? null;
        abort_if($action === null, 404);
        abort_unless($action->may($user) && self::reaches($user, $action), 403);

        return $action->run($user, $values);
    }

    /** An API token or app does only what its scopes allow, whatever the typed text asks for. */
    private static function reaches(User $user, Action $action): bool
    {
        $token = $user->currentAccessToken();

        return ! $token instanceof ApiToken || array_all($action->scopes(), fn (string $scope): bool => $token->can($scope));
    }

    /**
     * Strict: the keys of the action only, each of its kind or nothing.
     *
     * @param  array<array-key, mixed>  $given
     * @return array<string, string|true|list<array<string, string|null>>|null>|null null for anything unexpected
     */
    private static function read(Action $action, array $given): ?array
    {
        unset($given['action']);
        $takes = $action->takes();
        if (array_diff(array_keys($given), array_keys($takes)) !== []) {
            return null;
        }
        $values = [];
        foreach ($takes as $key => $kind) {
            $value = $kind === 'lines' ? self::lines($given[$key] ?? null) : self::value($given[$key] ?? null, $kind);
            if ($value === false) {
                return null;
            }
            $values[$key] = $value;
        }

        return $values;
    }

    /** @return string|bool|null false for a value of another kind; "yes" is true or null */
    private static function value(mixed $value, string $kind): string|bool|null
    {
        if ($kind === 'yes') {
            return $value === true ? true : ($value === null || $value === false ? null : false);
        }
        if (is_int($value) || is_float($value)) {
            $value = rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
        }
        if ($value !== null && (! is_string($value) || mb_strlen($value) > ($kind === 'long' ? 5000 : 255))) {
            return false;
        }
        $value = trim((string) $value);

        return match (true) {
            $value === '' => null,
            $kind === 'day' => preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : false,
            $kind === 'time' => preg_match('/^([01]\d|2[0-3]):[0-5]\d\z/', $value) === 1 ? $value : false,
            $kind === 'number' => preg_match('/^\d{1,10}(\.\d{1,4})?\z/', $value) === 1 ? $value : false,
            default => $value,
        };
    }

    /** @return list<array<string, string|null>>|false|null */
    private static function lines(mixed $value): array|false|null
    {
        if ($value === null || $value === []) {
            return null;
        }
        if (! is_array($value) || ! array_is_list($value) || count($value) > 50) {
            return false;
        }
        $lines = [];
        foreach ($value as $line) {
            if (! is_array($line) || array_diff(array_keys($line), ['description', 'quantity', 'unit', 'price']) !== []) {
                return false;
            }
            $read = ['description' => self::value($line['description'] ?? null, 'text'), 'quantity' => self::value($line['quantity'] ?? null, 'number'), 'unit' => self::value($line['unit'] ?? null, 'text'), 'price' => self::value($line['price'] ?? null, 'number')];
            if (in_array(false, $read, true)) {
                return false;
            }
            $lines[] = array_map(fn (string|bool|null $v): ?string => is_string($v) ? $v : null, $read);
        }

        return $lines;
    }

    /** @return array{url: string, text: string}|null */
    private function page(User $user, mixed $about): ?array
    {
        $page = is_string($about) ? self::PAGES[$about] ?? null : null;

        return $page !== null && app('router')->has($page[0]) && $user->can($page[1]) ? ['url' => route($page[0], [], false), 'text' => self::text($page[2])] : null;
    }

    private static function text(string $id): string
    {
        $text = __($id);

        return is_string($text) ? $text : $id;
    }
}
