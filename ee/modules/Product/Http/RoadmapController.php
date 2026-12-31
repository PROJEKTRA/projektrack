<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Http;

use App\Api\ApiOperation;
use App\SavedViews\SavedViews;
use Illuminate\Http\Request;
use Inertia\Response as Page;
use Modules\Product\Domain\Access;
use Modules\Product\Domain\Goal;
use Modules\Product\Domain\Initiative;
use Modules\Product\Domain\Product;
use Modules\Product\Domain\Roadmap;
use Symfony\Component\HttpFoundation\Response;

/** The roadmap of one product or of all of them (S-1934, S-1935). */
class RoadmapController extends Screen
{
    /** The page shows releases as marks, without their progress. */
    protected const bool COUNTED = false;

    #[ApiOperation(summary: 'Initiatives and releases of one product or of all active ones. Filters: product, goal, person (responsible), state. Without a state dropped ones are left out, and with view=columns also those that are done.', scope: 'product:read', permission: 'product.view', response: ['type' => 'object', 'required' => ['initiatives', 'releases'], 'properties' => ['initiatives' => ['type' => 'array', 'items' => InitiativeController::ROW], 'releases' => ['type' => 'array', 'items' => ReleaseController::ROW]]], tag: 'product')]
    public function index(Request $request, Access $access, Roadmap $roadmap, RoadmapViews $views): Page|Response
    {
        $user = $this->currentUser($request);
        /** @var array<string, string> $filters */
        $filters = $views->fit($request->query(), $user, '');
        $data = $roadmap->read($filters, $user, static::COUNTED);

        return $this->show('Product::Roadmap', $data, [
            'filters' => (object) $filters,
            'product' => isset($filters['product']) ? $access->heading(Product::query()->findOrFail($filters['product'])) : null,
            'products' => array_values(Product::query()->orderBy('name')->orderBy('id')->get()->map(fn (Product $p): array => $access->heading($p))->all()),
            'goals' => array_values(Goal::query()->when($filters['product'] ?? null, fn ($q, string $id) => $q->where('product_id', $id))->orderBy('title')->orderBy('id')->get(['id', 'title'])->map(fn (Goal $g): array => ['id' => $g->id, 'name' => $g->title])->all()),
            'people' => array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names = $access->names(Initiative::query()->whereNotNull('responsible_id')->distinct()->pluck('responsible_id'))), array_values($names)),
            'may' => ['manage' => $access->may($user, 'product.manage'), 'share' => $access->mayShare($user)],
            'today' => Access::today(),
            'saved' => app(SavedViews::class)->bar('roadmap', $user, $request),
        ]);
    }
}
