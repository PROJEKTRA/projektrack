<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\ProductTasks;

/**
 * Making and changing products (S-1932). The caller checks the permissions.
 *
 * @phpstan-type Values array{name: string, key: string, description: string|null, responsible_id: string|null, color: string, measure: string, ready_needs: list<string>}
 */
final class Products
{
    public function __construct(private readonly Access $access, private readonly AuditLog $audit, private readonly ProductTasks $tasks) {}

    /**
     * @param  Values  $values
     * @param  list<string>|null  $projects  null leaves them
     */
    public function save(?Product $product, array $values, ?array $projects, User $actor): Product
    {
        $values['key'] = mb_strtoupper($values['key']);
        if (Product::query()->where('key', $values['key'])->when($product !== null, fn ($q) => $q->whereKeyNot($product?->id))->exists()) {
            $this->taken();
        }
        $this->access->mustBeActive($values['responsible_id'], $product?->responsible_id);
        try {
            return DB::transaction(function () use ($product, $values, $projects, $actor): Product {
                $made = $product === null;
                $product ??= new Product(['state' => 'active']);
                $product->fill($values);
                if (! $made && $product->isDirty('name') && self::outside([$product->id]) !== []) {
                    $this->access->keepOutside($actor);
                }
                $product->save();
                if ($projects !== null) {
                    $this->projects($product, $projects, $actor, $made);
                }
                $this->audit->record($made ? 'product.created' : 'product.changed', $product, ['key' => $product->key, 'name' => $product->name], $actor);

                return $product;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Somebody took the key at the same moment.
            $this->taken();
        }
    }

    /**
     * The projects of a product as the person sees them: what they may not open stays as it is, and is not named.
     *
     * @param  list<string>  $wanted
     */
    public function projects(Product $product, array $wanted, User $actor, bool $new = false): void
    {
        $wanted = array_values(array_unique($wanted));
        $known = array_column($this->access->projects($wanted, $actor), 'id');
        // The same answer for a project one may not see and for one that is not there.
        if (array_diff($wanted, $known) !== []) {
            throw ValidationException::withMessages(['projects' => __('product:errors.project')]);
        }
        try {
            DB::transaction(function () use ($product, $wanted, $actor, $new): void {
                Product::query()->lockForUpdate()->findOrFail($product->id);
                $has = Lists::strings(ProductProject::query()->where('product_id', $product->id)->pluck('project_id'));
                $this->notElsewhere($product, $wanted, $actor);
                $gone = array_diff(array_column($this->access->projects($has, $actor), 'id'), $wanted);
                $this->free($product, array_values($gone), $actor);
                ProductProject::query()->where('product_id', $product->id)->whereIn('project_id', $gone)->delete();
                foreach (array_diff($wanted, $has) as $id) {
                    ProductProject::query()->create(['product_id' => $product->id, 'project_id' => $id]);
                }
                if (! $new && ($gone !== [] || array_diff($wanted, $has) !== [])) {
                    $this->audit->record('product.projects_changed', $product, ['key' => $product->key, 'added' => count(array_diff($wanted, $has)), 'removed' => count($gone)], $actor);
                }
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            // Somebody gave the project to another product at the same moment.
            $this->notElsewhere($product, $wanted, $actor, true);
            throw $e;
        }
    }

    /**
     * @param  list<string>  $wanted
     * @param  bool  $latest  also what others kept since this transaction began
     */
    private function notElsewhere(Product $product, array $wanted, User $actor, bool $latest = false): void
    {
        foreach (ProductProject::query()->whereIn('project_id', $wanted)->where('product_id', '!=', $product->id)->when($latest, fn ($q) => $q->lockForUpdate())->get() as $other) {
            throw ValidationException::withMessages(['projects' => __('product:errors.project_taken', [
                'project' => $this->access->projects([$other->project_id], $actor)[0]['name'] ?? '', 'product' => Product::query()->find($other->product_id)->name ?? '',
            ])]);
        }
    }

    /**
     * A project does not go while the plan counts on its tasks: its work would be missing from the sums without a word.
     *
     * @param  list<string>  $gone
     */
    private function free(Product $product, array $gone, User $actor): void
    {
        $open = Lists::strings(Release::query()->where('product_id', $product->id)->whereIn('state', Release::OPEN)->pluck('id'));
        $counts = $gone === [] ? [] : $this->tasks->releasedFrom($open, $gone);
        foreach (InitiativeItem::query()->whereIn('project_id', $gone)->whereIn('initiative_id', Initiative::query()->select('id'))->get() as $item) {
            $counts[$item->project_id] = ($counts[$item->project_id] ?? 0) + 1;
        }
        foreach ($counts as $project => $count) {
            // How many tasks is told only to who may see them.
            $seen = $this->tasks->projectIds($actor);
            $told = $seen === null || in_array($project, $seen, true);
            throw ValidationException::withMessages(['projects' => __($told ? 'product:errors.project_planned' : 'product:errors.project_planned_some', ['project' => $this->access->projects([$project], $actor)[0]['name'] ?? '', ...($told ? ['n' => $count] : [])])]);
        }
    }

    /** A closed product is read and no longer changed; its projects and tasks go on as they are. */
    public function close(Product $product, bool $closed, User $actor): void
    {
        $state = $closed ? 'closed' : 'active';
        if ($product->state !== $state) {
            // Opened again, its marked entries are outside again.
            if (! $closed && self::outside([$product->id]) !== []) {
                $this->access->keepOutside($actor);
            }
            $product->update(['state' => $state]);
            $this->audit->record($closed ? 'product.closed' : 'product.opened', $product, ['key' => $product->key], $actor);
        }
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> products with an entry that is shown outside, and those whose name customers read in the portal
     */
    public static function outside(array $ids): array
    {
        return array_values(array_unique(Lists::strings([...Initiative::query()->whereIn('product_id', $ids)->where('outside', true)->distinct()->pluck('product_id'), ...Product::query()->whereIn('id', $ids)->where('portal_open', true)->pluck('id')])));
    }

    /** Whether customers send ideas for it in the portal, and whether they see how many voted (S-2071). */
    public function portal(Product $product, bool $open, bool $votes, User $actor): void
    {
        $product->fill(['portal_open' => $open, 'portal_votes' => $votes]);
        if ($product->isDirty()) {
            $product->save();
            $this->audit->record('product.portal_changed', $product, ['key' => $product->key, 'open' => $open ? 'yes' : 'no', 'votes' => $votes ? 'yes' : 'no'], $actor);
        }
    }

    private function taken(): never
    {
        throw ValidationException::withMessages(['key' => __('product:errors.key_taken')]);
    }
}
