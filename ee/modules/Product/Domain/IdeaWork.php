<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Product\Domain;

use App\Models\User;
use App\Support\Lists;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\ProductTasks;
use Modules\Work\Contracts\TaskChoices;

/**
 * An idea becomes a task, an epic or an initiative, or is linked to one that is there (S-2073). Title and text are taken
 * over as the person left them; who asked stays with the idea.
 *
 * @phpstan-type Work array{kind: 'task'|'initiative', id: string, key: string|null, title: string, state: string}
 */
final class IdeaWork
{
    public function __construct(private readonly Access $access, private readonly ProductTasks $tasks, private readonly TaskChoices $choices, private readonly Initiatives $initiatives, private readonly IdeaAnswers $answers, private readonly History $history) {}

    /** @return Work|null the work of an idea; null when there is none, or none the person may open */
    public function of(Idea $idea, User $user): ?array
    {
        if ($idea->issue_id !== null) {
            $row = $this->tasks->rows([$idea->issue_id], $user)[$idea->issue_id] ?? null;

            return $row === null ? null : ['kind' => 'task', 'id' => $row['id'], 'key' => $row['key'], 'title' => $row['title'], 'state' => $row['status_name']];
        }
        $initiative = $idea->initiative_id === null ? null : Initiative::query()->find($idea->initiative_id);

        return $initiative === null ? null : ['kind' => 'initiative', 'id' => $initiative->id, 'key' => null, 'title' => $initiative->title, 'state' => $initiative->state];
    }

    /** @return list<array{id: string, name: string, types: list<array{id: string, name: string, level: int}>}> projects of the product the person may make tasks in */
    public function projects(Product $product, User $user): array
    {
        $mine = self::projectsOf($product);
        $found = [];
        foreach ($this->choices->projects($user) as $project) {
            if (in_array($project['id'], $mine, true)) {
                $found[] = ['id' => $project['id'], 'name' => $project['name'], 'types' => $this->tasks->types($project['id'])];
            }
        }

        return $found;
    }

    /**
     * Makes the work once: when the idea has become something already, that is the answer.
     *
     * @param  string|null  $projectId  null makes an initiative
     * @param  bool  $plan  the idea is "planned" from now on
     * @return Work
     */
    public function make(Product $product, Idea $idea, ?string $projectId, ?string $typeId, string $title, ?string $text, bool $plan, User $actor): array
    {
        if ($projectId === null) {
            abort_unless($this->access->may($actor, 'product.manage'), 403);
        } else {
            abort_unless(in_array($projectId, array_column($this->projects($product, $actor), 'id'), true), 403);
        }
        DB::transaction(function () use ($product, $idea, $projectId, $typeId, $title, $text, $actor): void {
            $idea = Idea::query()->lockForUpdate()->findOrFail($idea->id);
            if (! $this->taken($idea)) {
                $this->put($idea, $projectId === null
                    ? ['initiative_id' => $this->initiatives->save($product, null, ['title' => $title, 'description' => $text, 'goal_id' => null, 'responsible_id' => null, 'state' => 'planned', 'starts_on' => null, 'ends_on' => null, 'horizon' => 'later'], $actor)->id]
                    : ['issue_id' => $this->tasks->create($projectId, (string) $typeId, $title, $text, $actor)], $actor);
            }
        }, 3);

        return $this->done($product, $idea, $plan, $actor);
    }

    /**
     * Links work that is there already.
     *
     * @return Work
     */
    public function link(Product $product, Idea $idea, string $taskId, bool $plan, User $actor): array
    {
        $row = $this->tasks->rows([$taskId], $actor)[$taskId] ?? null;
        if ($row === null || ! in_array($row['project_id'], self::projectsOf($product), true)) {
            throw ValidationException::withMessages(['task_id' => __('product:errors.task')]);
        }
        DB::transaction(function () use ($idea, $taskId, $actor): void {
            $idea = Idea::query()->lockForUpdate()->findOrFail($idea->id);
            if ($this->taken($idea) && $idea->issue_id !== $taskId) {
                throw ValidationException::withMessages(['task_id' => __('product:errors.idea_taken')]);
            }
            if ($idea->issue_id !== $taskId) {
                $this->put($idea, ['issue_id' => $taskId], $actor);
            }
        }, 3);

        return $this->done($product, $idea, $plan, $actor);
    }

    /** The work stays, only the two do not show each other any more. */
    public function unlink(Idea $idea, User $actor): void
    {
        DB::transaction(function () use ($idea, $actor): void {
            $idea = Idea::query()->lockForUpdate()->findOrFail($idea->id);
            if ($idea->issue_id !== null || $idea->initiative_id !== null) {
                $this->put($idea, [], $actor);
            }
        }, 3);
    }

    /** A task was deleted: its ideas stay, without it, and their history says so. */
    public function deleted(string $taskId, ?User $actor): void
    {
        foreach (Idea::query()->where('issue_id', $taskId)->get() as $idea) {
            $this->put($idea, [], $actor);
        }
    }

    /** @return list<string> */
    private static function projectsOf(Product $product): array
    {
        return Lists::strings(ProductProject::query()->where('product_id', $product->id)->pluck('project_id'));
    }

    private function taken(Idea $idea): bool
    {
        // An initiative that was deleted meanwhile is none any more.
        return $idea->issue_id !== null || ($idea->initiative_id !== null && Initiative::query()->whereKey($idea->initiative_id)->exists());
    }

    /** @param array{issue_id?: string, initiative_id?: string} $to */
    private function put(Idea $idea, array $to, ?User $actor): void
    {
        $before = $idea->issue_id ?? $idea->initiative_id;
        $idea->update(['issue_id' => $to['issue_id'] ?? null, 'initiative_id' => $to['initiative_id'] ?? null]);
        // What it was is not named: not everybody may open it.
        $this->history->note('idea', $idea, 'work', $before === null ? null : 'there', $to === [] ? null : 'there', $actor);
    }

    /** @return Work */
    private function done(Product $product, Idea $idea, bool $plan, User $actor): array
    {
        $work = $this->of($idea->refresh(), $actor) ?? abort(404);
        if ($plan && in_array($idea->state, ['new', 'considered'], true)) {
            $this->answers->decide($product, $idea, 'planned', $idea->answer, $idea->internal_note, [], $actor);
        }

        return $work;
    }
}
