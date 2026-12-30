<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Tenancy\TenantContext;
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
 * @phpstan-type Row array{id: string, product: array{id: string, name: string, color: string}, label: string, name: string, version: string|null, description: string|null, state: string, starts_on: string|null, planned_on: string|null, released_on: string|null, late: bool, days_late: int|null, progress: Shown|null}
 */
final class ReleasePlan
{
    private const array NOTED = ['name', 'version', 'description', 'state', 'starts_on', 'planned_on'];

    public function __construct(private readonly History $history, private readonly AuditLog $audit, private readonly ProductTasks $tasks, private readonly Figures $figures, private readonly Progress $progress, private readonly ProductAutomation $automation, private readonly TenantContext $context, private readonly Burn $burn) {}

    public function find(Product $product, string $id): Release
    {
        return Release::query()->where('product_id', $product->id)->findOrFail($id);
    }

    /** @param Values $values */
    public function save(Product $product, ?Release $release, array $values, User $actor): Release
    {
        return DB::transaction(function () use ($product, $release, $values, $actor): Release {
            $made = $release === null;
            // Asked again with the row held: it may have gone out while somebody wrote.
            $release = $release === null ? new Release(['product_id' => $product->id]) : $this->locked($product, $release->id);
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
            $release = $this->locked($product, $id, $to);
            $this->tasks->moveOpen($release->id, $to, $actor);
            $release->state = 'dropped';
            $this->history->save('release', $release, ['state'], $actor);
            $this->audit->record('product.release_dropped', $release, ['name' => $release->label(), 'product' => $product->key], $actor);
        }, 3);
    }

    /**
     * The release is out. How it stands now is kept by project, before what is open goes on to another release or to
     * the backlog.
     */
    public function release(Product $product, string $id, string $day, ?string $to, User $actor): void
    {
        // Rebuilt before anything is locked: that can take a moment. The last day is counted again below.
        $days = $this->burn->days($product, $this->find($product, $id));
        DB::transaction(function () use ($product, $id, $day, $to, $actor, $days): void {
            $release = $this->locked($product, $id, $to);
            if ($day > Access::today()) {
                throw ValidationException::withMessages(['released_on' => __('product:errors.released_future')]);
            }
            $result = $this->progress->keep($product, $this->figures->releases([$release->id])[$release->id] ?? []);
            if ($days !== null) {
                $days[Access::today()] = $result;
                // Entered later: the picture ends on the day it went out.
                $days = array_filter($days, fn (string $d): bool => $d <= $day, ARRAY_FILTER_USE_KEY) ?: [$day => $result];
                $result = $days[array_key_last($days)];
            }
            $moved = $this->tasks->moveOpen($release->id, $to, $actor);
            $release->fill(['state' => 'released', 'released_on' => $day, 'closed_at' => now(), 'result' => $result, 'days' => $days, 'moved' => ['to' => $to, 'ids' => $moved]]);
            $this->history->save('release', $release, ['state', 'released_on'], $actor);
            $this->audit->record('product.released', $release, ['name' => $release->label(), 'product' => $product->key, 'day' => $day], $actor);
            $this->automation->released($product, $release, $actor->id);
        }, 3);
    }

    /** By mistake: on the same day it is in progress again, and the tasks that were moved come back when asked to. */
    public function takeBack(Product $product, string $id, bool $tasks, User $actor): void
    {
        DB::transaction(function () use ($product, $id, $tasks, $actor): void {
            $release = Release::query()->where('product_id', $product->id)->lockForUpdate()->findOrFail($id);
            if ($release->state !== 'released') {
                throw ValidationException::withMessages(['release' => __('product:errors.release_state')]);
            }
            if (! $this->closedToday($release)) {
                throw ValidationException::withMessages(['release' => __('product:errors.release_back')]);
            }
            if (ReleaseNotes::published($release)) {
                throw ValidationException::withMessages(['release' => __('product:errors.release_noted')]);
            }
            if ($tasks && $release->moved !== null) {
                $this->tasks->bringBack($release->moved['ids'], $release->moved['to'], $release->id, $actor);
            }
            $release->fill(['state' => 'in_progress', 'released_on' => null, 'closed_at' => null, 'result' => null, 'days' => null, 'moved' => null]);
            $this->history->save('release', $release, ['state', 'released_on'], $actor);
            $this->audit->record('product.release_taken_back', $release, ['name' => $release->label(), 'product' => $product->key], $actor);
        }, 3);
    }

    /** Whether it was closed on this day, as the company counts days. */
    public function closedToday(Release $release): bool
    {
        return $release->closed_at !== null && $release->closed_at->setTimezone($this->context->current()->timezone)->toDateString() === Access::today();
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

    /** An open release and, held in one order so that two people never wait for each other, the one its tasks go to. */
    private function locked(Product $product, string $id, ?string $to = null): Release
    {
        $found = Release::query()->where('product_id', $product->id)->whereIn('id', array_filter([$id, $to]))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $release = $found->get($id) ?? abort(404);
        if (! $release->open()) {
            throw ValidationException::withMessages(['release' => __('product:errors.release_closed')]);
        }
        if ($to !== null && ($to === $id || $found->get($to)?->open() !== true)) {
            throw ValidationException::withMessages(['to' => __('product:errors.release_to')]);
        }

        return $release;
    }

    /**
     * Puts tasks in and takes out those that are in it now. The rights for the tasks are asked at each of them.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     */
    public function put(Release $release, array $add, array $remove, User $actor): void
    {
        DB::transaction(function () use ($release, $add, $remove, $actor): void {
            if (! Release::query()->lockForUpdate()->findOrFail($release->id)->open()) {
                throw ValidationException::withMessages(['tasks' => __('product:errors.release_closed')]);
            }
            $this->tasks->release($add, $release->id, $actor);
            // Who was moved to another release meanwhile stays there.
            $in = array_column(array_filter($this->tasks->rows($remove, $actor), fn (array $t): bool => $t['release_id'] === $release->id), 'id');
            $this->tasks->release($in, null, $actor);
        });
    }

    /** @return list<array{id: string, name: string}> releases tasks can go to, by their day */
    public static function open(Product $product): array
    {
        return array_values(Release::query()->where('product_id', $product->id)->whereIn('state', Release::OPEN)->get(Release::LISTED)
            ->sortBy(fn (Release $r): string => ($r->planned_on?->toDateString() ?? '9999').$r->id)->map(fn (Release $r): array => ['id' => $r->id, 'name' => $r->label()])->all());
    }

    /**
     * @param  int|null  $next  only so many that are still to come
     * @return list<Row> those that are still to come first, by their day; then the last ones that went out
     */
    public function rows(Product $product, User $user, ?int $next = null): array
    {
        $found = array_values(Release::query()->where('product_id', $product->id)->get(Release::LISTED)->sortBy(fn (Release $r): string => match (true) {
            $r->open() => '1'.($r->planned_on?->toDateString() ?? '9999').$r->id,
            default => '2'.(99999999 - (int) ($r->released_on?->format('Ymd') ?? '0')).$r->id,
        })->all());

        return $this->read($product, $next === null ? $found : array_slice(array_values(array_filter($found, fn (Release $r): bool => $r->open())), 0, $next), $user);
    }

    /**
     * @param  list<Release>  $releases
     * @param  bool  $counted  false where no progress is shown: counting reads every task
     * @return list<Row>
     */
    public function read(Product $product, array $releases, User $user, bool $counted = true): array
    {
        // One that is out shows how it stood that day and is not counted again.
        $figures = ! $counted ? [] : $this->figures->releases(array_values(array_map(fn (Release $r): string => $r->id, array_filter($releases, fn (Release $r): bool => $r->result === null))));
        $today = Access::today();

        return array_map(fn (Release $r): array => [
            'id' => $r->id, 'product' => ['id' => $product->id, 'name' => $product->name, 'color' => $product->color], 'label' => $r->label(), 'name' => $r->name, 'version' => $r->version, 'description' => $r->description, 'state' => $r->state,
            'starts_on' => $r->starts_on?->toDateString(), 'planned_on' => $r->planned_on?->toDateString(), 'released_on' => $r->released_on?->toDateString(),
            'late' => $r->open() && $r->planned_on !== null && $r->planned_on->toDateString() < $today,
            'days_late' => $r->released_on === null || $r->planned_on === null ? null : (int) $r->planned_on->diffInDays($r->released_on),
            // Once it is out, it shows how it stood that day.
            'progress' => ! $counted ? null : ($r->result === null ? $this->progress->of($product, $figures[$r->id] ?? [], $user) : $this->progress->read($r->result, $user)),
        ], $releases);
    }
}
