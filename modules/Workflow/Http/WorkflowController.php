<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Workflow\Contracts\Workflow;
use Modules\Workflow\Contracts\WorkflowItems;
use Modules\Workflow\Domain\Definitions;
use Modules\Workflow\Domain\Templates;
use Modules\Workflow\Domain\WorkflowDefinition;
use Modules\Workflow\Domain\WorkflowVersion;

/**
 * @phpstan-import-type Content from Definitions
 */
class WorkflowController extends Controller
{
    private const string KEY = 'regex:/^[a-z0-9_]{1,40}\z/';

    public function index(Request $request, Definitions $definitions, WorkflowItems $items): Response
    {
        return Inertia::render('Workflow::Workflows', [
            'workflows' => self::rows($definitions, $items),
            'templates' => Templates::keys(),
            'canDesign' => $this->currentUser($request)->can('workflow.design'),
        ]);
    }

    public function store(Request $request, Definitions $definitions): RedirectResponse
    {
        return to_route('workflow.show', self::create($request, $definitions, $this->currentUser($request))->id);
    }

    public function show(Request $request, string $workflow, Definitions $definitions, WorkflowItems $items): Response
    {
        return Inertia::render('Workflow::Workflow', [
            'workflow' => self::details($workflow, $definitions, $items),
            'options' => ['categories' => Workflow::CATEGORIES, 'who' => Workflow::WHO, 'require' => Workflow::REQUIRE, 'assign' => Workflow::ASSIGN],
            'canDesign' => $this->currentUser($request)->can('workflow.design'),
        ]);
    }

    public function publish(Request $request, string $workflow, Definitions $definitions): RedirectResponse
    {
        self::release($request, $workflow, $definitions, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('workflow:toast.published')]);

        return to_route('workflow.show', $workflow);
    }

    public function destroy(Request $request, string $workflow, Definitions $definitions): RedirectResponse
    {
        $definitions->delete($workflow, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('workflow:toast.deleted')]);

        return to_route('workflow.index');
    }

    // Shared by the web routes and the API.

    public static function create(Request $request, Definitions $definitions, User $user): WorkflowDefinition
    {
        $request->validate(['name' => ['required', 'string', 'max:120'], 'template' => ['required', Rule::in(Templates::keys())]]);

        return $definitions->create($request->string('name')->trim()->toString(), $request->string('template')->toString(), $user);
    }

    public static function release(Request $request, string $id, Definitions $definitions, User $user): void
    {
        $definition = WorkflowDefinition::query()->findOrFail($id);
        $request->validate([
            'name' => ['required', 'string', 'max:120'], 'version' => ['required', 'integer', 'min:1'],
            'statuses' => ['required', 'list', 'max:30'], 'statuses.*.key' => ['required', 'string', self::KEY], 'statuses.*.name' => ['required', 'string', 'max:60'], 'statuses.*.category' => ['required', Rule::in(Workflow::CATEGORIES)],
            'transitions' => ['present', 'list', 'max:100'], 'transitions.*.key' => ['required', 'string', self::KEY], 'transitions.*.name' => ['required', 'string', 'max:60'], 'transitions.*.from' => ['present', 'list', 'max:30'], 'transitions.*.from.*' => ['string', self::KEY],
            'transitions.*.to' => ['required', 'string', self::KEY], 'transitions.*.who' => ['required', Rule::in(Workflow::WHO)], 'transitions.*.require' => ['present', 'list'], 'transitions.*.require.*' => [Rule::in(Workflow::REQUIRE)], 'transitions.*.assign' => ['required', Rule::in(Workflow::ASSIGN)],
            'replace' => ['sometimes', 'array', 'max:30'], 'replace.*' => ['nullable', 'string', self::KEY],
        ]);
        // Shipped names keep following the language while nobody writes over them.
        $current = WorkflowVersion::query()->findOrFail($definition->current_version_id)->content;
        $words = [];
        foreach ([$definition->name, ...array_column($current['statuses'], 'name'), ...array_column($current['transitions'], 'name')] as $name) {
            $words[$definitions->word($name)] = $name;
        }
        $name = fn (mixed $value): string => is_string($value) ? ($words[trim($value)] ?? trim($value)) : '';
        $texts = fn (mixed $value): array => array_values(array_unique(array_filter(is_array($value) ? $value : [], is_string(...))));
        $text = fn (mixed $value): string => is_string($value) ? $value : '';
        $content = ['statuses' => [], 'transitions' => []];
        foreach ($request->array('statuses') as $s) {
            $s = is_array($s) ? $s : [];
            $content['statuses'][] = ['key' => $text($s['key'] ?? null), 'name' => $name($s['name'] ?? null), 'category' => $text($s['category'] ?? null)];
        }
        foreach ($request->array('transitions') as $t) {
            $t = is_array($t) ? $t : [];
            $content['transitions'][] = [
                'key' => $text($t['key'] ?? null), 'name' => $name($t['name'] ?? null), 'from' => $texts($t['from'] ?? null), 'to' => $text($t['to'] ?? null),
                'who' => $text($t['who'] ?? null), 'require' => $texts($t['require'] ?? null), 'assign' => $text($t['assign'] ?? null),
            ];
        }
        $replace = [];
        foreach ($request->array('replace') as $from => $to) {
            if (is_string($to) && $to !== '') {
                $replace[(string) $from] = $to;
            }
        }
        $definitions->publish($id, $name($request->input('name')), $content, $replace, $request->integer('version'), $user);
    }

    /** @return list<array{id: string, name: string, statuses: list<string>, version: int, in_use: bool, own: bool}> */
    public static function rows(Definitions $definitions, WorkflowItems $items): array
    {
        return array_map(function (array $choice) use ($definitions, $items): array {
            $definition = WorkflowDefinition::query()->findOrFail($choice['id']);

            return [
                ...$choice, 'statuses' => array_column($definitions->find($choice['id'])->statuses ?? [], 'name'),
                'version' => WorkflowVersion::query()->findOrFail($definition->current_version_id)->version_no, 'in_use' => $items->uses($choice['id']), 'own' => $definition->standard === null,
            ];
        }, $definitions->choices());
    }

    /** @return array<string, mixed> */
    public static function details(string $id, Definitions $definitions, WorkflowItems $items): array
    {
        $workflow = $definitions->find($id) ?? abort(404);
        $versions = WorkflowVersion::query()->where('workflow_definition_id', $id)->orderByDesc('version_no')->get(['id', 'tenant_id', 'version_no', 'published_by', 'created_at']);
        $names = User::query()->whereIn('id', $versions->pluck('published_by')->filter()->unique()->values())->pluck('name', 'id');

        return [
            'id' => $workflow->id, 'name' => $workflow->name, 'statuses' => $workflow->statuses, 'transitions' => $workflow->transitions,
            'version' => $versions->first()->version_no ?? 1, 'items' => (object) $items->countByStatus($id), 'in_use' => $items->uses($id), 'own' => WorkflowDefinition::query()->findOrFail($id)->standard === null,
            'versions' => array_values($versions->map(fn (WorkflowVersion $v): array => ['version' => $v->version_no, 'published_at' => $v->created_at->toIso8601String(), 'published_by' => $names[$v->published_by] ?? null])->all()),
        ];
    }
}
