<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Http;

use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Automation\Domain\Conditions;
use Modules\Automation\Domain\Definition;
use Modules\Automation\Domain\Engine;
use Modules\Automation\Domain\Rule;
use Modules\Automation\Domain\Rules;
use Modules\Automation\Domain\Run;
use Modules\Projects\Contracts\ProjectDirectory;

/**
 * @phpstan-import-type Trigger from AutomationSource
 * @phpstan-import-type Action from AutomationSource
 * @phpstan-import-type Template from AutomationSource
 * @phpstan-import-type Content from Definition
 * @phpstan-import-type Entry from Run
 */
class RuleController extends Controller
{
    private const int RUNS = 50;

    public function index(Request $request, Rules $rules, Definition $definition): Response
    {
        $user = $this->currentUser($request);
        abort_if($rules->projects($user, 'automation.view') === [], 403);

        return Inertia::render('Automation::Rules', ['rules' => self::rows($rules, $definition, $user), 'canManage' => $rules->projects($user, 'automation.manage') !== []]);
    }

    public function create(Request $request, Rules $rules, Definition $definition): Response
    {
        $user = $this->currentUser($request);
        $ids = $rules->projects($user, 'automation.manage');
        abort_if($ids === [], 403);
        $project = $ids === null ? null : $ids[0];

        return Inertia::render('Automation::Rule', ['rule' => null, 'runs' => [], 'projects' => self::projects($rules, $user), 'everywhere' => $ids === null, 'choices' => self::offered($definition, $user, $project), 'canManage' => true, 'templates' => self::templates($definition, $user, $project)]);
    }

    public function choices(Request $request, Rules $rules, Definition $definition): JsonResponse
    {
        $user = $this->currentUser($request);
        $project = self::project($request, $rules, $user);

        return response()->json(self::offered($definition, $user, $project));
    }

    public function show(Request $request, string $rule, Rules $rules, Definition $definition): Response
    {
        $user = $this->currentUser($request);
        $model = $rules->find($rule, $user);

        return Inertia::render('Automation::Rule', [
            'rule' => self::details($model, $rules, $user), 'runs' => self::log($model, $user), 'projects' => self::projects($rules, $user, $model), 'everywhere' => $rules->projects($user, 'automation.manage') === null,
            'choices' => self::offered($definition, $user, $model->project_id), 'canManage' => self::manages($rules, $user, $model),
        ]);
    }

    public function store(Request $request, Rules $rules): RedirectResponse
    {
        $rule = self::save($request, null, $rules, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('automation:toast.saved_off')]);

        return to_route('automation.show', $rule->id);
    }

    public function update(Request $request, string $rule, Rules $rules): RedirectResponse
    {
        self::save($request, $rule, $rules, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('automation:toast.saved')]);

        return back();
    }

    public function switch(Request $request, string $rule, Rules $rules): RedirectResponse
    {
        self::turn($request, $rule, $rules, $this->currentUser($request));

        return back();
    }

    public function destroy(Request $request, string $rule, Rules $rules): RedirectResponse
    {
        $user = $this->currentUser($request);
        $rules->delete($rules->find($rule, $user, 'automation.manage'), $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('automation:toast.deleted')]);

        return to_route('automation.index');
    }

    public function try(Request $request, Rules $rules, Definition $definition, Engine $engine, Automations $automations): JsonResponse
    {
        return response()->json(self::trial($request, $rules, $definition, $engine, $automations, $this->currentUser($request)));
    }

    public function start(Request $request, string $rule, Engine $engine): RedirectResponse
    {
        $user = $this->currentUser($request);
        $run = self::launch($request, $rule, $engine, $user);
        $last = self::readsLog(Rule::query()->findOrFail($run->automation_rule_id), $user) ? array_last($run->log) : null;
        Inertia::flash('toast', match ($run->status) {
            'done' => ['type' => 'success', 'message' => __('automation:toast.ran')],
            'waiting' => ['type' => 'success', 'message' => __('automation:toast.waits')],
            'skipped' => ['type' => 'info', 'message' => __('automation:toast.skipped')],
            default => ['type' => 'error', 'message' => $last['what'] ?? __('automation:toast.stopped')],
        });

        return back();
    }

    // Shared by the web routes and the API.

    public static function save(Request $request, ?string $id, Rules $rules, User $user): Rule
    {
        $request->validate(['name' => ['required', 'string', 'max:120'], 'trigger' => ['required', 'string', 'max:64'], 'on' => ['sometimes', 'array'], 'conditions' => ['sometimes', 'nullable', 'list'], 'query' => ['sometimes', 'nullable', 'string', 'max:4000'], 'steps' => ['required', 'list'], 'version' => [$id === null ? 'prohibited' : 'required', 'integer']]);

        return $rules->save($id, $request->string('name')->trim()->toString(), self::project($request, $rules, $user), self::content($request), $id === null ? null : $request->integer('version'), $user);
    }

    public static function turn(Request $request, string $id, Rules $rules, User $user): void
    {
        $request->validate(['enabled' => ['required', 'boolean']]);
        $rules->switch($rules->find($id, $user, 'automation.manage'), $request->boolean('enabled'), $user);
    }

    /** @return array{item: string|null, holds: bool, log: list<Entry>} */
    public static function trial(Request $request, Rules $rules, Definition $definition, Engine $engine, Automations $automations, User $user): array
    {
        $request->validate(['item' => ['nullable', 'string', 'max:40']]);
        $project = self::project($request, $rules, $user);
        $content = $definition->check(self::content($request), $user, $project);
        $items = $definition->trigger($content['trigger'])['items'] ?? null;
        $item = null;
        if ($items !== null) {
            $item = $automations->source($items)?->item($request->string('item')->toString(), $user);
            if ($item === null || ($project !== null && $item['project_id'] !== $project)) {
                throw ValidationException::withMessages(['item' => __('automation:errors.item')]);
            }
        }

        return $engine->trial($content, $request->string('name')->trim()->toString(), $item['project_id'] ?? $project, $item['id'] ?? null, $user);
    }

    public static function launch(Request $request, string $id, Engine $engine, User $user): Run
    {
        $request->validate(['item' => ['required', 'string', 'max:40']]);

        return $engine->start(Rule::query()->findOrFail($id), $request->string('item')->toString(), $user);
    }

    /** @return list<Template> those whose trigger the person may use */
    public static function templates(Definition $definition, User $user, ?string $project): array
    {
        $triggers = array_column($definition->triggers($user, $project), 'key');
        $found = [];
        foreach (app(Automations::class)->sources() as $source) {
            array_push($found, ...array_filter($source->templates(), fn (array $t): bool => in_array($t['content']['trigger'], $triggers, true)));
        }

        return $found;
    }

    /** @return array{triggers: list<array<string, mixed>>, actions: list<Action>} */
    public static function offered(Definition $definition, User $user, ?string $project): array
    {
        $conditions = app(Conditions::class);

        return ['triggers' => array_map(fn (array $t): array => [...$t, 'fields' => $conditions->fields($t, $user, $project), 'words' => array_map(fn (string $w): array => ['value' => $w, 'text' => (string) __("automation:word.{$w}")], $definition->words($t))], $definition->triggers($user, $project)), 'actions' => $definition->actions($user, $project)];
    }

    /** @return list<array<string, mixed>> */
    public static function rows(Rules $rules, Definition $definition, User $user): array
    {
        $found = $rules->visible($user)->get();
        $projects = app(ProjectDirectory::class)->projects(array_values(array_unique(array_filter($found->map(fn (Rule $r): ?string => $r->project_id)->all()))));
        $names = User::query()->whereIn('id', $found->pluck('owner_id')->unique()->values())->pluck('name', 'id');

        return array_values($found->map(function (Rule $r) use ($definition, $rules, $user, $projects, $names): array {
            $content = $rules->version($r)->content;
            $last = $definition->knows($content, $user, $r->project_id) ? Run::query()->where('automation_rule_id', $r->id)->where('status', '!=', 'skipped')->latest('id')->first() : null;

            return [
                'id' => $r->id, 'name' => $r->name, 'project' => $r->project_id === null ? null : $projects[$r->project_id]['name'] ?? '', 'owner' => $names[$r->owner_id] ?? '', 'enabled' => $r->enabled, 'paused' => $r->paused,
                'trigger' => $definition->trigger($r->trigger)['label'] ?? null, 'last_run' => $last?->created_at->toIso8601String(), 'last_status' => $last?->status, 'next_run' => $r->enabled ? $r->next_run_at?->toIso8601String() : null, 'manage' => self::manages($rules, $user, $r),
                'wrong' => (object) $definition->wrong($content['steps']),
            ];
        })->all());
    }

    /** @return array<string, mixed> */
    public static function details(Rule $rule, Rules $rules, User $user): array
    {
        $version = $rules->version($rule);
        $hidden = ! app(Definition::class)->knows($version->content, $user, $rule->project_id);

        return ['id' => $rule->id, 'name' => $rule->name, 'project_id' => $rule->project_id, 'owner' => User::query()->find($rule->owner_id)->name ?? '', 'enabled' => $rule->enabled, 'paused' => $rule->paused, 'version' => $version->version_no, 'next_run' => $rule->enabled ? $rule->next_run_at?->toIso8601String() : null, 'conditions' => [], ...$version->content, ...($hidden ? ['conditions' => []] : []), 'hidden' => $hidden, 'wrong' => (object) app(Definition::class)->wrong($version->content['steps'])];
    }

    /** Who may read what a rule did: its steps run with the rights of its owner and can name what others may not know. */
    public static function readsLog(Rule $rule, User $user): bool
    {
        return app(Permissions::class)->allows($user, 'automation.logs.view', $rule->project_id) && app(Definition::class)->knows(app(Rules::class)->version($rule)->content, $user, $rule->project_id);
    }

    /** @return list<array<string, mixed>>|null the last runs; null for who may not see them */
    public static function log(Rule $rule, User $user): ?array
    {
        if (! self::readsLog($rule, $user)) {
            return null;
        }
        $runs = Run::query()->where('automation_rule_id', $rule->id)->latest('id')->limit(self::RUNS)->get();
        $names = User::query()->whereIn('id', $runs->pluck('actor_id')->filter()->unique()->values())->pluck('name', 'id');

        return array_values($runs->map(fn (Run $r): array => ['id' => $r->id, 'status' => $r->status, 'item' => $r->item, 'person' => $names[$r->actor_id] ?? null, 'version' => $r->version_no, 'at' => $r->created_at->toIso8601String(), 'resume_at' => $r->resume_at?->toIso8601String(), 'log' => $r->log])->all());
    }

    public static function project(Request $request, Rules $rules, User $user): ?string
    {
        $id = $request->string('project_id')->toString();
        $ids = $rules->projects($user, 'automation.manage');
        abort_unless($ids === null || in_array($id, $ids, true), 403);
        if ($id !== '' && app(ProjectDirectory::class)->projects([$id]) === []) {
            throw ValidationException::withMessages(['project_id' => __('automation:errors.choice')]);
        }

        return $id === '' ? null : $id;
    }

    /** @return array<array-key, mixed> */
    private static function content(Request $request): array
    {
        return ['trigger' => $request->input('trigger'), 'on' => $request->input('on'), 'query' => $request->input('query'), ...($request->exists('conditions') ? ['conditions' => $request->input('conditions')] : []), 'steps' => $request->input('steps')];
    }

    private static function manages(Rules $rules, User $user, Rule $rule): bool
    {
        $ids = $rules->projects($user, 'automation.manage');

        return $ids === null || in_array($rule->project_id, $ids, true);
    }

    /** @return list<array{id: string, name: string}> where the person may make rules, and where this one is */
    private static function projects(Rules $rules, User $user, ?Rule $rule = null): array
    {
        $ids = $rules->projects($user, 'automation.manage');

        return array_values(array_map(fn (array $p): array => ['id' => $p['id'], 'name' => $p['name']], array_filter(app(ProjectDirectory::class)->all(), fn (array $p): bool => $ids === null || in_array($p['id'], $ids, true) || $p['id'] === $rule?->project_id)));
    }
}
