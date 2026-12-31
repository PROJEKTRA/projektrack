<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Settings\Settings;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\ProductTasks;

/**
 * One order over the open tasks of all projects of a product (S-1938). What a person may not open is not counted
 * among the places he sees; it keeps its place beside the task it stood after. The caller checks the permissions for
 * the product.
 *
 * @phpstan-import-type Row from ProductTasks as TaskRow
 *
 * @phpstan-type Place array{id: string, key: string, title: string, was: int, now: int}
 */
final class Backlog
{
    public const int PER_PAGE = 100;

    /** What "ready" can ask for. */
    public const array NEEDS = ['description', 'checklist', 'estimate'];

    public function __construct(private readonly ProductTasks $tasks, private readonly Settings $settings, private readonly AuditLog $audit, private readonly TenantContext $context) {}

    /**
     * @param  array{project?: string|null, refinement?: string|null}  $filters
     * @return array{rows: list<array<string, mixed>>, page: int, pages: int, total: int, all: int, hidden: int}
     */
    public function read(Product $product, array $filters, int $page, User $user): array
    {
        $order = $this->order($product);
        $seen = $this->seen($order, $user);
        $states = BacklogItem::query()->where('product_id', $product->id)->where('refinement', '!=', 'new')->pluck('refinement', 'issue_id');
        $places = array_flip(array_keys($seen));
        $project = $filters['project'] ?? null;
        $state = $filters['refinement'] ?? null;
        $chosen = array_keys(array_filter($seen, fn (string $of, string $id): bool => ($project === null || $of === $project) && ($state === null || ($states[$id] ?? 'new') === $state), ARRAY_FILTER_USE_BOTH));
        $pages = max(1, (int) ceil(count($chosen) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $rows = $this->tasks->rows(array_slice($chosen, ($page - 1) * self::PER_PAGE, self::PER_PAGE), $user);

        return [
            'rows' => array_values(array_map(fn (array $t): array => [...$t, 'place' => $places[$t['id']] + 1, 'refinement' => $states[$t['id']] ?? 'new'], $rows)),
            'page' => $page, 'pages' => $pages, 'total' => count($chosen), 'all' => count($seen),
            // How many there are besides is only told where the company shows whole figures.
            'hidden' => $this->settings->get('product.whole_figures') === true ? count($order) - count($seen) : 0,
        ];
    }

    /** @param int $place among the tasks the person sees, from 1 */
    public function move(Product $product, string $issueId, int $place, User $actor): void
    {
        DB::transaction(function () use ($product, $issueId, $place, $actor): void {
            Product::query()->lockForUpdate()->findOrFail($product->id);
            $order = $this->order($product);
            $seen = array_keys($this->seen($order, $actor));
            abort_unless(in_array($issueId, $seen, true), 404);
            $others = array_values(array_diff($seen, [$issueId]));
            $all = array_values(array_diff(array_keys($order), [$issueId]));
            // Before the one that stands at this place, or right after the last one he sees.
            $next = $others[$place - 1] ?? null;
            $last = array_last($others);
            $at = match (true) {
                $next !== null => array_search($next, $all, true),
                $last !== null => array_search($last, $all, true) + 1,
                default => 0,
            };
            array_splice($all, (int) $at, 0, [$issueId]);
            $this->keep($product, $all);
        }, 3);
    }

    public function refine(Product $product, string $issueId, string $state, User $actor): void
    {
        abort_unless(isset($this->seen($this->order($product), $actor)[$issueId]), 404);
        $missing = $state === 'ready' ? $this->missing($product, $issueId, $actor) : [];
        if ($missing !== []) {
            throw ValidationException::withMessages(['refinement' => __('product:errors.not_ready', ['missing' => implode(', ', array_map(fn (string $m): string => __("product:ready.{$m}"), $missing))])]);
        }
        BacklogItem::query()->updateOrCreate(['product_id' => $product->id, 'issue_id' => $issueId], ['refinement' => $state]);
    }

    /** @return list<string> what the product asks for and the task does not have */
    private function missing(Product $product, string $issueId, User $user): array
    {
        $task = $this->tasks->rows([$issueId], $user)[$issueId];
        $has = [...$this->tasks->described($issueId), 'estimate' => match ($product->measure) {
            'sizes' => $task['size'], 'minutes' => $task['minutes'], default => $task['points'],
        } !== null];

        return array_values(array_filter(self::NEEDS, fn (string $need): bool => in_array($need, $product->ready_needs ?? [], true) && ! $has[$need]));
    }

    /**
     * The open tasks of a project, where they stand in it and where they would stand with the order of the product.
     *
     * @return list<Place>
     */
    public function preview(Product $product, string $projectId, User $user): array
    {
        $was = array_flip(array_column($this->tasks->open([$projectId]), 'id'));
        $rows = $this->tasks->rows($this->inProject($product, $projectId), $user);

        return array_map(fn (array $t, int $n): array => ['id' => $t['id'], 'key' => $t['key'], 'title' => $t['title'], 'was' => $was[$t['id']] + 1, 'now' => $n + 1], array_values($rows), array_keys(array_values($rows)));
    }

    /** The project takes over the order of the product. Needs the right to order tasks in the project. */
    public function take(Product $product, string $projectId, User $actor): void
    {
        DB::transaction(function () use ($product, $projectId, $actor): void {
            Product::query()->lockForUpdate()->findOrFail($product->id);
            $before = $this->tasks->reorder($projectId, $this->inProject($product, $projectId), $actor);
            // Taken twice on one day, the way back leads to the order of the morning.
            if ($this->taken($projectId) === null) {
                OrderTake::query()->where('project_id', $projectId)->delete();
                OrderTake::query()->create(['product_id' => $product->id, 'project_id' => $projectId, 'actor_id' => $actor->id, 'before' => $before]);
            }
            $this->audit->record('product.order_taken', $product, ['product' => $product->key, 'project' => $projectId], $actor);
        }, 3);
    }

    /** Back to the order of before, on the same day. */
    public function giveBack(Product $product, string $projectId, User $actor): void
    {
        DB::transaction(function () use ($product, $projectId, $actor): void {
            Product::query()->lockForUpdate()->findOrFail($product->id);
            $take = $this->taken($projectId);
            if ($take === null) {
                throw ValidationException::withMessages(['project' => __('product:errors.order_back')]);
            }
            $this->tasks->reorder($projectId, $take->before, $actor);
            $take->delete();
            $this->audit->record('product.order_returned', $product, ['product' => $product->key, 'project' => $projectId], $actor);
        }, 3);
    }

    /** What can still be undone: only on the day it was done, as the company counts days. */
    public function taken(string $projectId): ?OrderTake
    {
        $take = OrderTake::query()->where('project_id', $projectId)->first();

        return $take !== null && $take->created_at->setTimezone($this->context->current()->timezone)->toDateString() === Access::today() ? $take : null;
    }

    /** @return list<string> */
    private function inProject(Product $product, string $projectId): array
    {
        return array_keys(array_filter($this->order($product), fn (string $project): bool => $project === $projectId));
    }

    /** @return array<string, string> open task => project; those with a place first, then the others as in their projects */
    private function order(Product $product): array
    {
        $open = [];
        foreach ($this->tasks->open(Lists::strings($product->projects()->pluck('project_id'))) as $task) {
            $open[$task['id']] = $task['project_id'];
        }
        $placed = [];
        foreach (Lists::strings(BacklogItem::query()->where('product_id', $product->id)->whereNotNull('position')->orderBy('position')->orderBy('id')->pluck('issue_id')) as $id) {
            if (isset($open[$id])) {
                $placed[$id] = $open[$id];
            }
        }

        return [...$placed, ...array_diff_key($open, $placed)];
    }

    /**
     * @param  array<string, string>  $order
     * @return array<string, string>
     */
    private function seen(array $order, User $user): array
    {
        // Whose name one may know is not yet whose tasks one may see.
        $projects = $this->tasks->projectIds($user);

        return $projects === null ? $order : array_filter($order, fn (string $project): bool => in_array($project, $projects, true));
    }

    /** @param list<string> $order */
    private function keep(Product $product, array $order): void
    {
        /** @var array<string, int|null> $now */
        $now = BacklogItem::query()->where('product_id', $product->id)->pluck('position', 'issue_id')->all();
        $changed = [];
        foreach ($order as $n => $id) {
            if (($now[$id] ?? null) !== $n + 1) {
                $changed[] = ['id' => (new BacklogItem)->newUniqueId(), 'tenant_id' => $product->tenant_id, 'product_id' => $product->id, 'issue_id' => $id, 'position' => $n + 1, 'refinement' => 'new'];
            }
        }
        foreach (array_chunk($changed, 200) as $some) {
            BacklogItem::query()->upsert($some, ['tenant_id', 'product_id', 'issue_id'], ['position']);
        }
    }
}
