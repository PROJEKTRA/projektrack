<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Response as Page;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\Backlog;
use Modules\Product\Domain\Goals;
use Modules\Product\Domain\Initiatives;
use Modules\Product\Domain\Product;
use Modules\Product\Domain\ProductProject;
use Modules\Product\Domain\Products;
use Modules\Product\Domain\Progress;
use Modules\Product\Domain\ReleasePlan;
use Modules\Work\Contracts\ProductTasks;
use Symfony\Component\HttpFoundation\Response;

/**
 * Products and their projects (S-1932).
 *
 * @phpstan-import-type Values from Products
 */
class ProductController extends Screen
{
    private const array ROW = ['type' => 'object', 'required' => ['id', 'key', 'name', 'state'], 'properties' => [
        'id' => ['type' => 'string'], 'key' => ['type' => 'string'], 'name' => ['type' => 'string'], 'description' => ['type' => ['string', 'null']], 'state' => ['type' => 'string', 'enum' => ['active', 'closed']], 'color' => ['type' => 'string', 'enum' => Product::COLORS], 'measure' => ['type' => 'string', 'enum' => Progress::MEASURES], 'ready_needs' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => Backlog::NEEDS]],
        'outside' => [...self::FLAG, 'description' => 'It has entries on shared roadmaps; its name is then changed only by who may share.'],
        'responsible' => self::NAMED, 'projects' => ['type' => 'array', 'description' => 'Only the projects the token user may open.', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'name' => ['type' => 'string']]]],
    ]];

    private const array INPUT = ['type' => 'object', 'required' => ['name', 'key'], 'properties' => [
        'name' => ['type' => 'string', 'maxLength' => 120], 'key' => ['type' => 'string', 'pattern' => '^[A-Za-z][A-Za-z0-9]{1,9}$'], 'description' => ['type' => ['string', 'null']], 'responsible_id' => ['type' => ['string', 'null'], 'description' => 'Left out of a new product: the token user.'], 'color' => ['type' => 'string', 'enum' => Product::COLORS], 'measure' => ['type' => 'string', 'enum' => Progress::MEASURES, 'description' => 'What sums of the product count. Changing it changes no task.'], 'ready_needs' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => Backlog::NEEDS], 'description' => 'What a task needs before it can be "ready".'],
        'projects' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Ids of projects. Only for a new product; later with PUT /products/{product}/projects.'],
    ]];

    #[ApiOperation(summary: 'Products of the company, the active ones first, then by name.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['products'], 'properties' => ['products' => ['type' => 'array', 'items' => self::ROW]]], tag: 'product')]
    public function index(Request $request, Access $access): Page|Response
    {
        $user = $this->currentUser($request);

        return $this->show('Product::Products', ['products' => self::rows(array_values(Product::query()->with('projects')->orderBy('state')->orderBy('name')->orderBy('id')->get()->all()), $access, $user)], [
            'may' => ['manage' => $access->may($user, 'product.manage')], ...self::choices($access, $user),
        ]);
    }

    #[ApiOperation(summary: 'One product.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['product'], 'properties' => ['product' => self::ROW]], tag: 'product')]
    public function overview(Request $request, string $product, Access $access, Goals $goals, Initiatives $initiatives, ReleasePlan $plan): Page|Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);

        return $this->show('Product::Product', ['product' => self::rows([$model], $access, $user)[0]], [
            'may' => ['manage' => $access->may($user, 'product.manage'), 'share' => $access->mayShare($user)],
            // Where the product stands; each list has its own page and its own endpoint.
            'goals' => fn (): array => array_slice(array_values(array_filter($goals->rows($model, $user), fn (array $g): bool => $g['state'] === 'open')), 0, 5),
            'initiatives' => fn (): array => array_slice(array_values(array_filter($initiatives->rows($model, $user), fn (array $i): bool => $i['horizon'] === 'now' && ! in_array($i['state'], ['done', 'dropped'], true))), 0, 5),
            'releases' => fn (): array => array_slice(array_values(array_filter($plan->rows($model, $user), fn (array $r): bool => in_array($r['state'], ['planned', 'in_progress'], true))), 0, 3),
            ...self::choices($access, $user),
        ]);
    }

    #[ApiOperation(summary: 'Create a product.', scope: 'product:write', permission: 'product.manage', response: ['type' => 'object', 'required' => ['id'], 'properties' => ['id' => ['type' => 'string']]], status: 201, request: self::INPUT, tag: 'product')]
    public function store(Request $request, Access $access, Products $products): Response
    {
        $user = $this->currentUser($request);
        $made = $products->save(null, self::values($request, $user), self::list($request, 'projects'), $user);

        return $this->done(['id' => $made->id], 'product:toast.created', route('product.show', $made->id, false), 201);
    }

    #[ApiOperation(summary: 'Change a product. A closed one is refused.', scope: 'product:write', permission: 'product.manage', response: ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]], request: self::INPUT, tag: 'product')]
    public function update(Request $request, string $product, Access $access, Products $products): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $products->save($model, self::values($request, null, $model), null, $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Set the projects that work for a product. A project works for one product. Projects of the product the token user may not open stay in it and are not named.', scope: 'product:write', permission: 'product.manage', response: ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['projects'], 'properties' => ['projects' => ['type' => 'array', 'items' => ['type' => 'string']]]], tag: 'product')]
    public function projects(Request $request, string $product, Access $access, Products $products): Response
    {
        $user = $this->currentUser($request);
        $model = $access->changeable($product, $user);
        $request->validate(['projects' => ['present', 'list', 'max:200'], 'projects.*' => ['string', 'ulid']]);
        $products->projects($model, self::list($request, 'projects'), $user);

        return $this->done(toast: 'product:toast.saved');
    }

    #[ApiOperation(summary: 'Close a product, or open it again. A closed one can be read and not changed; its projects and tasks stay as they are.', scope: 'product:write', permission: 'product.manage', response: ['type' => 'object', 'required' => ['done'], 'properties' => ['done' => ['type' => 'boolean']]], request: ['type' => 'object', 'required' => ['closed'], 'properties' => ['closed' => ['type' => 'boolean']]], tag: 'product')]
    public function close(Request $request, string $product, Access $access, Products $products): Response
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user, 'product.manage');
        $request->validate(['closed' => ['required', 'boolean']]);
        $products->close($model, $request->boolean('closed'), $user);

        return $this->done(toast: $request->boolean('closed') ? 'product:toast.closed' : 'product:toast.opened');
    }

    #[ApiOperation(summary: 'Find tasks and epics of the projects of a product to put them somewhere: at most 20, open ones first. Query: q (words of the title or a key such as APP-12).', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['tasks'], 'properties' => ['tasks' => ['type' => 'array', 'items' => self::TASK]]], tag: 'product')]
    public function find(Request $request, string $product, Access $access, ProductTasks $tasks): JsonResponse
    {
        $user = $this->currentUser($request);
        $model = $access->product($product, $user);
        $request->validate(['q' => ['nullable', 'string', 'max:200']]);

        return response()->json(['tasks' => $tasks->search(Lists::strings($model->projects()->pluck('project_id')), $request->string('q')->toString(), $user)]);
    }

    /**
     * @param  list<Product>  $products
     * @return list<array{id: string, key: string, name: string, description: string|null, state: string, color: string, measure: string, ready_needs: list<string>, outside: bool, responsible: array{id: string, name: string}|null, projects: list<array{id: string, name: string}>}>
     */
    public static function rows(array $products, Access $access, User $user): array
    {
        $people = $access->names(array_map(fn (Product $p): ?string => $p->responsible_id, $products));
        $outside = Products::outside(array_map(fn (Product $p): string => $p->id, $products));

        return array_map(fn (Product $p): array => [
            'id' => $p->id, 'key' => $p->key, 'name' => $p->name, 'description' => $p->description, 'state' => $p->state, 'color' => $p->color, 'measure' => $p->measure, 'ready_needs' => $p->ready_needs ?? [], 'outside' => in_array($p->id, $outside, true),
            'responsible' => $p->responsible_id === null ? null : ['id' => $p->responsible_id, 'name' => $people[$p->responsible_id] ?? ''],
            'projects' => $access->projects($p->projects->map(fn (ProductProject $link): string => $link->project_id), $user),
        ], $products);
    }

    /** @return array<string, mixed> what the form of a product offers, only to who may use it */
    private static function choices(Access $access, User $user): array
    {
        return $access->may($user, 'product.manage') ? ['projects' => $access->choices($user), 'people' => $access->people(), 'colors' => Product::COLORS, 'measures' => Progress::MEASURES, 'needs' => Backlog::NEEDS] : [];
    }

    /** @return Values */
    private static function values(Request $request, ?User $maker, ?Product $now = null): array
    {
        $request->validate([
            'name' => ['required', 'string', 'max:120'], 'key' => ['required', 'string', 'regex:/^[a-z][a-z0-9]{1,9}\z/i'], 'description' => ['nullable', 'string', 'max:5000'],
            'responsible_id' => ['nullable', 'string', 'ulid'], 'color' => ['sometimes', Rule::in(Product::COLORS)], 'measure' => ['sometimes', Rule::in(Progress::MEASURES)], 'ready_needs' => ['sometimes', 'list'], 'ready_needs.*' => [Rule::in(Backlog::NEEDS)], 'projects' => ['sometimes', 'list', 'max:200'], 'projects.*' => ['string', 'ulid'],
        ], ['key.regex' => __('product:errors.key_form')], ['name' => __('product:field.name'), 'key' => __('product:field.key')]);

        return [
            'name' => (string) self::text($request, 'name'), 'key' => (string) self::text($request, 'key'), 'description' => self::text($request, 'description'),
            'responsible_id' => self::text($request, 'responsible_id') ?? $maker?->id, 'color' => self::text($request, 'color') ?? $now->color ?? Product::COLORS[0], 'measure' => self::text($request, 'measure') ?? $now->measure ?? 'points', 'ready_needs' => $request->has('ready_needs') ? array_values(array_unique(self::list($request, 'ready_needs'))) : $now->ready_needs ?? [],
        ];
    }
}
