<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** What must be settled at the start of a project: a short list that folds away when it is done (S-1805). */
final class KickoffList
{
    public const int MAX = 30;

    private const array USUAL = ['meeting', 'people', 'communication', 'access', 'report'];

    public function __construct(private readonly Strings $strings, private readonly TenantContext $tenant, private readonly AuditLog $audit) {}

    /** @param list<string>|null $texts of a template; null for the usual five in the language of the company */
    public function begin(Project $project, ?array $texts = null): void
    {
        $texts = $texts !== null ? array_slice($texts, 0, self::MAX) : $this->usual($this->tenant->current()->default_locale);
        foreach ($texts as $i => $text) {
            ProjectCheck::query()->create(['project_id' => $project->id, 'text' => $text, 'sort_order' => $i + 1]);
        }
    }

    /** Whether nobody wrote a point of their own: the usual ones may be gone or ticked. */
    public function isUsual(Project $project): bool
    {
        // The language of the company may be another one by now.
        $usual = array_merge(...array_map($this->usual(...), app(TenantLanguages::class)->forOrganization()));

        return array_diff($this->texts($project), $usual) === [];
    }

    /** @return list<string> */
    private function usual(string $locale): array
    {
        return array_map(fn (string $key): string => $this->strings->get("projects:kickoff.usual.{$key}", [], $locale), self::USUAL);
    }

    /** @return list<string> */
    public function texts(Project $project): array
    {
        return array_values(self::points($project)->map(fn (ProjectCheck $c): string => $c->text)->all());
    }

    /** @return array{closed: bool, points: list<array{id: string, text: string, done_at: string|null, done_by: string|null}>} */
    public function read(Project $project): array
    {
        $points = self::points($project);
        $names = User::query()->whereIn('id', $points->pluck('done_by')->filter()->all())->pluck('name', 'id');

        return ['closed' => $project->checks_closed_at !== null, 'points' => array_values($points->map(fn (ProjectCheck $c): array => [
            'id' => $c->id, 'text' => $c->text, 'done_at' => $c->done_at?->toIso8601String(), 'done_by' => is_string($name = $names[$c->done_by ?? ''] ?? null) ? $name : null,
        ])->all())];
    }

    /**
     * The whole list as it should stand; a point that is not in it is removed, what was ticked stays ticked.
     *
     * @param  list<array{id?: string|null, text: string}>  $points
     */
    public function save(Project $project, array $points, User $actor): void
    {
        DB::transaction(function () use ($project, $points, $actor): void {
            Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();
            $kept = [];
            foreach ($points as $i => $point) {
                $values = ['text' => $point['text'], 'sort_order' => $i + 1];
                $id = $point['id'] ?? null;
                if ($id === null) {
                    $kept[] = ProjectCheck::query()->create(['project_id' => $project->id, ...$values])->id;
                } else {
                    $known = ProjectCheck::query()->where('project_id', $project->id)->findOrFail(strtolower($id));
                    $known->update($values);
                    $kept[] = $known->id;
                }
            }
            ProjectCheck::query()->where('project_id', $project->id)->whereNotIn('id', $kept)->delete();
            $this->audit->record('projects.kickoff.saved', $project, ['number' => $project->number, 'points' => count($kept)], $actor);
        });
    }

    public function tick(Project $project, string $id, bool $done, User $actor): void
    {
        DB::transaction(function () use ($project, $id, $done, $actor): void {
            $point = ProjectCheck::query()->where('project_id', $project->id)->lockForUpdate()->findOrFail($id);
            if (($point->done_at !== null) === $done) {
                return;
            }
            $point->update(['done_at' => $done ? now() : null, 'done_by' => $done ? $actor->id : null]);
            $this->audit->record('projects.kickoff.ticked', $project, ['number' => $project->number, 'point' => $point->id, 'done' => $done], $actor);
        });
    }

    public function close(Project $project, bool $closed, User $actor): void
    {
        if (($project->checks_closed_at !== null) === $closed) {
            return;
        }
        DB::transaction(function () use ($project, $closed, $actor): void {
            $project->forceFill(['checks_closed_at' => $closed ? now() : null])->save();
            $this->audit->record('projects.kickoff.closed', $project, ['number' => $project->number, 'closed' => $closed], $actor);
        });
    }

    /** @return Collection<int, ProjectCheck> */
    private static function points(Project $project): Collection
    {
        return ProjectCheck::query()->where('project_id', $project->id)->orderBy('sort_order')->orderBy('id')->get();
    }
}
