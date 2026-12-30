<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Workflow\Http;

use App\Http\Controllers\Controller;
use App\Models\ProjectRole;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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

    /** How far a status may stand from the corner of the drawing. */
    private const int DRAWING = 7000;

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
        $details = self::details($workflow, $definitions, $items);
        $no = $request->query('version');
        $design = $this->currentUser($request)->can('workflow.design');
        $older = $no === null || $no === (string) $details['version'] ? null : self::version($workflow, is_string($no) && ctype_digit($no) ? (int) $no : 0, $definitions);
        // Who only looks learns the names of what this workflow uses, not of all there is.
        $used = json_encode([$details['transitions'], $older['transitions'] ?? []], JSON_THROW_ON_ERROR);
        $shown = fn (string $value): bool => $design || str_contains($used, $value);
        $needs = array_filter($items->needs(), $shown, ARRAY_FILTER_USE_KEY);
        if (! isset($needs[Workflow::APPROVAL]) && str_contains($used, '"'.Workflow::APPROVAL.'"')) {
            // Nobody can be asked any more: the way is closed, and the page says so.
            $needs[Workflow::APPROVAL] = (string) __('workflow:require.approval_off');
        }

        return Inertia::render('Workflow::Workflow', [
            'workflow' => $details,
            'older' => $older,
            'options' => [
                'categories' => Workflow::CATEGORIES, 'who' => Workflow::WHO, 'require' => Workflow::REQUIRE, 'assign' => Workflow::ASSIGN, 'tell' => Workflow::TELL,
                'needs' => array_map(fn (string $key, string $name): array => ['value' => $key, 'text' => $name], array_keys($needs), array_values($needs)),
                'roles' => array_values(ProjectRole::query()->orderBy('id')->get()->filter(fn (ProjectRole $r): bool => $shown($r->id))->map(fn (ProjectRole $r): array => ['value' => $r->id, 'text' => $r->label()])->all()),
            ],
            'canDesign' => $design,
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
        $current = WorkflowVersion::query()->findOrFail($definition->current_version_id)->content;
        // What a program does not send, because it does not know it, stays as it is.
        foreach (['statuses' => ['x', 'y'], 'transitions' => ['roles', 'other', 'tell']] as $list => $parts) {
            // A place in the drawing is one thing, the parts of a step are three.
            $keeps = fn (array $row): bool => $list === 'transitions' || array_intersect_key($row, array_flip($parts)) === [];
            $known = array_column($current[$list], null, 'key');
            if (is_array($given = $request->input($list))) {
                $request->merge([$list => array_map(fn (mixed $row): mixed => is_array($row) && is_string($row['key'] ?? null) && $keeps($row) ? $row + array_intersect_key($known[$row['key']] ?? [], array_flip($parts)) : $row, $given)]);
            }
        }
        $roles = Lists::strings(ProjectRole::query()->pluck('id'));
        $request->validate([
            'name' => ['required', 'string', 'max:120'], 'version' => ['required', 'integer', 'min:1'],
            'statuses' => ['required', 'list', 'max:30'], 'statuses.*.key' => ['required', 'string', self::KEY], 'statuses.*.name' => ['required', 'string', 'max:60'], 'statuses.*.category' => ['required', Rule::in(Workflow::CATEGORIES)],
            'statuses.*.x' => ['nullable', 'required_with:statuses.*.y', 'integer', 'between:0,'.self::DRAWING], 'statuses.*.y' => ['nullable', 'required_with:statuses.*.x', 'integer', 'between:0,'.self::DRAWING],
            'transitions' => ['present', 'list', 'max:100'], 'transitions.*.key' => ['required', 'string', self::KEY], 'transitions.*.name' => ['required', 'string', 'max:60'], 'transitions.*.from' => ['present', 'list', 'max:30'], 'transitions.*.from.*' => ['string', self::KEY],
            'transitions.*.to' => ['required', 'string', self::KEY], 'transitions.*.who' => ['required', Rule::in(Workflow::WHO)], 'transitions.*.require' => ['present', 'list'], 'transitions.*.require.*' => [Rule::in([...Workflow::REQUIRE, ...array_keys(app(WorkflowItems::class)->needs()), ...array_merge(...array_column($current['transitions'], 'require'))])], 'transitions.*.assign' => ['required', Rule::in(Workflow::ASSIGN)],
            'transitions.*.roles' => ['required_if:transitions.*.who,role', 'list', 'max:30'], 'transitions.*.roles.*' => [Rule::in($roles)], 'transitions.*.other' => ['sometimes', 'boolean'],
            'transitions.*.tell' => ['sometimes', 'list', 'max:30'], 'transitions.*.tell.*' => [Rule::in([...Workflow::TELL, ...array_map(fn (string $id): string => "role:{$id}", $roles)])],
            'replace' => ['sometimes', 'array', 'max:30'], 'replace.*' => ['nullable', 'string', self::KEY],
        ]);
        // Shipped names keep following the language while nobody writes over them, also when an older version comes back.
        $words = [];
        foreach (WorkflowVersion::query()->where('workflow_definition_id', $id)->orderBy('version_no')->get() as $version) {
            foreach ([...array_column($version->content['statuses'], 'name'), ...array_column($version->content['transitions'], 'name')] as $name) {
                $words[$definitions->word($name)] = $name;
            }
        }
        $words[$definitions->word($definition->name)] = $definition->name;
        $name = fn (mixed $value): string => is_string($value) ? ($words[trim($value)] ?? trim($value)) : '';
        $texts = fn (mixed $value): array => array_values(array_unique(array_filter(is_array($value) ? $value : [], is_string(...))));
        $text = fn (mixed $value): string => is_string($value) ? $value : '';
        $content = ['statuses' => [], 'transitions' => []];
        foreach ($request->array('statuses') as $s) {
            $s = is_array($s) ? $s : [];
            $content['statuses'][] = ['key' => $text($s['key'] ?? null), 'name' => $name($s['name'] ?? null), 'category' => $text($s['category'] ?? null), ...(isset($s['x'], $s['y']) && is_numeric($s['x']) && is_numeric($s['y']) ? ['x' => (int) $s['x'], 'y' => (int) $s['y']] : [])];
        }
        foreach ($request->array('transitions') as $t) {
            $t = is_array($t) ? $t : [];
            $content['transitions'][] = [
                'key' => $text($t['key'] ?? null), 'name' => $name($t['name'] ?? null), 'from' => $texts($t['from'] ?? null), 'to' => $text($t['to'] ?? null),
                'who' => $text($t['who'] ?? null), 'require' => $texts($t['require'] ?? null), 'assign' => $text($t['assign'] ?? null),
                ...array_filter(['roles' => ($t['who'] ?? null) === 'role' ? $texts($t['roles'] ?? null) : [], 'other' => filter_var($t['other'] ?? false, FILTER_VALIDATE_BOOLEAN), 'tell' => $texts($t['tell'] ?? null)]),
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

    /** @return array<string, mixed> a version as it was published */
    public static function version(string $id, int $no, Definitions $definitions): array
    {
        $workflow = $definitions->version($id, $no) ?? abort(404);

        // Said even when there is none: published again, a status then loses the place it has now.
        return ['id' => $workflow->id, 'version' => $no, 'statuses' => array_map(fn (array $s): array => ['x' => null, 'y' => null, ...$s], $workflow->statuses), 'transitions' => $workflow->transitions];
    }

    /** @return array{id: string, name: string, statuses: list<mixed>, transitions: list<mixed>, version: int, items: object, in_use: bool, own: bool, versions: list<mixed>} */
    public static function details(string $id, Definitions $definitions, WorkflowItems $items): array
    {
        $workflow = $definitions->find($id) ?? abort(404);
        $versions = WorkflowVersion::query()->where('workflow_definition_id', $id)->orderByDesc('version_no')->get(['id', 'tenant_id', 'version_no', 'published_by', 'created_at']);
        $names = User::query()->whereIn('id', $versions->pluck('published_by')->filter()->unique()->values())->pluck('name', 'id');

        return [
            'id' => $workflow->id, 'name' => $workflow->name, 'statuses' => $workflow->statuses, 'transitions' => $workflow->transitions,
            'version' => $versions->first()->version_no ?? 1, 'items' => (object) (Gate::allows('workflow.design') ? $items->countByStatus($id) : []), 'in_use' => $items->uses($id), 'own' => WorkflowDefinition::query()->findOrFail($id)->standard === null,
            'versions' => array_values($versions->map(fn (WorkflowVersion $v): array => ['version' => $v->version_no, 'published_at' => $v->created_at->toIso8601String(), 'published_by' => $names[$v->published_by] ?? null])->all()),
        ];
    }
}
