<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\Figures;
use Modules\Work\Contracts\ProductTasks;

/**
 * Releases of a product (S-1933). The caller checks the permissions.
 *
 * @phpstan-import-type Shown from Progress
 *
 * @phpstan-type Values array{name: string, version: string|null, description: string|null, state: string, starts_on: string|null, planned_on: string|null}
 * @phpstan-type Row array{id: string, product: array{id: string, name: string, color: string}, label: string, name: string, version: string|null, description: string|null, state: string, starts_on: string|null, planned_on: string|null, released_on: string|null, late: bool, progress: Shown}
 */
final class ReleasePlan
{
    private const array NOTED = ['name', 'version', 'description', 'state', 'starts_on', 'planned_on'];

    public function __construct(private readonly History $history, private readonly AuditLog $audit, private readonly ProductTasks $tasks, private readonly Figures $figures, private readonly Progress $progress) {}

    public function find(Product $product, string $id): Release
    {
        return Release::query()->where('product_id', $product->id)->findOrFail($id);
    }

    /** @param Values $values */
    public function save(Product $product, ?Release $release, array $values, User $actor): Release
    {
        if ($release !== null && ! $release->open()) {
            throw ValidationException::withMessages(['release' => __('product:errors.release_closed')]);
        }

        return DB::transaction(function () use ($product, $release, $values, $actor): Release {
            $made = $release === null;
            $release ??= new Release(['product_id' => $product->id]);
            $release->fill($values);
            $this->history->save('release', $release, self::NOTED, $actor);
            $this->audit->record($made ? 'product.release_created' : 'product.release_changed', $release, ['name' => $release->label(), 'product' => $product->key], $actor);

            return $release;
        });
    }

    /** The release will not come. What is open in it goes to another one or to the backlog; nothing is deleted. */
    public function drop(Product $product, string $id, ?string $to, User $actor): void
    {
        DB::transaction(function () use ($product, $id, $to, $actor): void {
            $release = $this->locked($product, $id);
            $this->moveOpen($product, $release, $to, $actor);
            $release->state = 'dropped';
            $this->history->save('release', $release, ['state'], $actor);
            $this->audit->record('product.release_dropped', $release, ['name' => $release->label(), 'product' => $product->key], $actor);
        }, 3);
    }

    /** A dropped release is planned again; the tasks that left it do not come back by themselves. */
    public function takeUp(Product $product, string $id, User $actor): void
    {
        DB::transaction(function () use ($product, $id, $actor): void {
            $release = Release::query()->where('product_id', $product->id)->lockForUpdate()->findOrFail($id);
            if ($release->state !== 'dropped') {
                throw ValidationException::withMessages(['release' => __('product:errors.release_state')]);
            }
            $release->state = 'planned';
            $this->history->save('release', $release, ['state'], $actor);
        }, 3);
    }

    private function locked(Product $product, string $id): Release
    {
        $release = Release::query()->where('product_id', $product->id)->lockForUpdate()->findOrFail($id);
        if (! $release->open()) {
            throw ValidationException::withMessages(['release' => __('product:errors.release_closed')]);
        }

        return $release;
    }

    private function moveOpen(Product $product, Release $release, ?string $to, User $actor): void
    {
        if ($to !== null && ($to === $release->id || Release::query()->where('product_id', $product->id)->whereIn('state', Release::OPEN)->whereKey($to)->doesntExist())) {
            throw ValidationException::withMessages(['to' => __('product:errors.release_to')]);
        }
        $this->tasks->moveOpen($release->id, $to, $actor);
    }

    /**
     * Puts tasks in and takes out those that are in it now. The rights for the tasks are asked at each of them.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     */
    public function put(Release $release, array $add, array $remove, User $actor): void
    {
        if (! $release->open()) {
            throw ValidationException::withMessages(['tasks' => __('product:errors.release_closed')]);
        }
        DB::transaction(function () use ($release, $add, $remove, $actor): void {
            $this->tasks->release($add, $release->id, $actor);
            // Who was moved to another release meanwhile stays there.
            $in = array_column(array_filter($this->tasks->rows($remove, $actor), fn (array $t): bool => $t['release_id'] === $release->id), 'id');
            $this->tasks->release($in, null, $actor);
        });
    }

    /** @return list<array{id: string, name: string}> releases tasks can go to, by their day */
    public static function open(Product $product): array
    {
        return array_values(Release::query()->where('product_id', $product->id)->whereIn('state', Release::OPEN)->get()
            ->sortBy(fn (Release $r): string => ($r->planned_on?->toDateString() ?? '9999').$r->id)->map(fn (Release $r): array => ['id' => $r->id, 'name' => $r->label()])->all());
    }

    /** @return list<Row> those that are still to come first, by their day; then the last ones that went out */
    public function rows(Product $product, User $user): array
    {
        return $this->read($product, array_values(Release::query()->where('product_id', $product->id)->get()->sortBy(fn (Release $r): string => match (true) {
            $r->open() => '1'.($r->planned_on?->toDateString() ?? '9999').$r->id,
            default => '2'.(99999999 - (int) ($r->released_on?->format('Ymd') ?? '0')).$r->id,
        })->all()), $user);
    }

    /**
     * @param  list<Release>  $releases
     * @return list<Row>
     */
    public function read(Product $product, array $releases, User $user): array
    {
        $figures = $this->figures->releases(array_map(fn (Release $r): string => $r->id, $releases));

        $today = Access::today();

        return array_map(fn (Release $r): array => [
            'id' => $r->id, 'product' => ['id' => $product->id, 'name' => $product->name, 'color' => $product->color], 'label' => $r->label(), 'name' => $r->name, 'version' => $r->version, 'description' => $r->description, 'state' => $r->state,
            'starts_on' => $r->starts_on?->toDateString(), 'planned_on' => $r->planned_on?->toDateString(), 'released_on' => $r->released_on?->toDateString(),
            'late' => $r->open() && $r->planned_on !== null && $r->planned_on->toDateString() < $today,
            'progress' => $this->progress->of($product, $figures[$r->id] ?? [], $user),
        ], $releases);
    }
}
