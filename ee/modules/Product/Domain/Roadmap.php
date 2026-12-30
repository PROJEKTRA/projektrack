<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\User;

/**
 * Initiatives and releases of one product or of all, over time and in three columns (S-1934, S-1935).
 *
 * @phpstan-import-type Row from Initiatives as InitiativeRow
 * @phpstan-import-type Row from ReleasePlan as ReleaseRow
 *
 * @phpstan-type Filters array{product?: string, goal?: string, state?: string, person?: string, view?: string, zoom?: string, lanes?: string}
 */
final class Roadmap
{
    public const array VIEWS = ['time', 'columns'];

    public const array ZOOMS = ['month', 'quarter'];

    public const array LANES = ['goal', 'product', 'team', 'person'];

    public function __construct(private readonly Initiatives $initiatives, private readonly ReleasePlan $releases) {}

    /**
     * @param  Filters  $filters
     * @param  bool  $counted  whether releases come with their progress
     * @return array{initiatives: list<InitiativeRow>, releases: list<ReleaseRow>}
     */
    public function read(array $filters, User $user, bool $counted = true): array
    {
        $products = $this->products($filters);
        $state = $filters['state'] ?? null;
        // Without a choice: all but the dropped ones, and in the columns only what is still to do.
        $states = $state !== null ? [$state] : (($filters['view'] ?? 'time') === 'columns' ? ['planned', 'in_progress'] : ['planned', 'in_progress', 'done']);
        $found = Initiative::query()->whereIn('product_id', array_keys($products))->whereIn('state', $states)
            ->when($filters['goal'] ?? null, fn ($q, string $goal) => $q->where('goal_id', $goal))
            ->when($filters['person'] ?? null, fn ($q, string $person) => $q->where('responsible_id', $person))
            ->with('items')->orderBy('position')->orderBy('id')->get()->groupBy('product_id');
        $initiatives = [];
        foreach ($found as $id => $some) {
            $initiatives = [...$initiatives, ...$this->initiatives->read($products[$id], array_values($some->all()), $user)];
        }
        // Read by product, shown in one order over all of them.
        usort($initiatives, fn (array $a, array $b): int => [$a['position'], $a['id']] <=> [$b['position'], $b['id']]);
        $releases = [];
        // A release has no goal and nobody responsible: with such a filter it says nothing.
        if (! isset($filters['goal']) && ! isset($filters['person'])) {
            $marks = Release::query()->select(Release::LISTED)->whereIn('product_id', array_keys($products))->whereIn('state', array_map(fn (string $s): string => $s === 'done' ? 'released' : $s, $states))->orderByRaw('case when planned_on is null then 1 else 0 end')->orderBy('planned_on')->orderBy('id')->get()->groupBy('product_id');
            foreach ($marks as $id => $some) {
                $releases = [...$releases, ...$this->releases->read($products[$id], array_values($some->all()), $user, $counted)];
            }
        }

        return ['initiatives' => $initiatives, 'releases' => $releases];
    }

    /**
     * @param  Filters  $filters
     * @return array<string, Product>
     */
    public function products(array $filters): array
    {
        $chosen = $filters['product'] ?? null;

        $products = [];
        // One that is closed is shown when somebody asks for it.
        foreach (Product::query()->when($chosen, fn ($q, string $id) => $q->whereKey($id), fn ($q) => $q->where('state', 'active'))->orderBy('name')->orderBy('id')->get() as $product) {
            $products[$product->id] = $product;
        }

        return $products;
    }
}
