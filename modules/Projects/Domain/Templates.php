<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Authorization\Permissions;
use App\Models\ProjectRole;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use JsonException;
use Modules\Projects\Contracts\TemplateParts;
use Modules\Projects\Contracts\TemplateTools;

/**
 * The gallery of project templates (PRD-TPL-01, PRD-PROJ-08): shipped ones
 * and those of the company, as portable JSON. A template holds packages,
 * milestones, dependencies, how many people of each role it needs, the list
 * of its start and what other modules add; never people, customers, hours
 * booked or amounts.
 *
 * @phpstan-type Card array{key: string, own: bool, name: string, description: string, category: string, billing_model: string, packages: list<string>, milestones: int, tasks: int, rules: int, days: int, team: list<array{role: string, name: string, count: int}>}
 */
final class Templates
{
    public const int FORMAT = 1;

    public const int MAX_BYTES = 1048576;

    private const int MAX_OWN = 200;

    private const int MAX_ROWS = 300;

    /** People a template can ask for. */
    private const int MAX_TEAM = 50;

    private const array CATEGORIES = ['customer', 'team', 'product', 'business', 'own'];

    /** @var list<ProjectRole>|null */
    private ?array $roles = null;

    /** @var array<string, int> what the last copy or kept template had no place for, by kind */
    private array $left = [];

    public function __construct(
        private readonly Projects $projects,
        private readonly WorkBreakdown $packages,
        private readonly Plan $plan,
        private readonly TemplateParts $parts,
        private readonly ProjectFields $fields,
        private readonly Members $members,
        private readonly KickoffList $kickoff,
        private readonly Permissions $permissions,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    /** @return list<Card> own ones first */
    public function cards(User $user): array
    {
        $cards = [];
        foreach (ProjectTemplate::query()->orderByDesc('id')->get(['id', 'tenant_id', 'outline']) as $own) {
            $cards[] = $this->card($own->id, $own->outline, true, $user);
        }
        foreach (['fixed_price', 'time_material', 'retainer', 'website', 'lms', 'rollout', 'service_desk', 'scrum', 'kanban', 'product_roadmap', 'event', 'onboarding', 'marketing'] as $key) {
            $cards[] = $this->card($key, self::shipped($key) ?? [], false, $user);
        }

        return $cards;
    }

    /** @return array<array-key, mixed> */
    public function payload(string $key): array
    {
        return ProjectTemplate::query()->find(strtolower($key))->payload ?? self::shipped($key) ?? abort(404);
    }

    /**
     * @param  array<string, mixed>  $values  of the new project, checked
     * @param  mixed  $fields  the own fields of the company (BL-104), by field id, as the form sends them: checked here, before anything is made
     * @param  list<array{user_id: string, project_role_id: string}>  $team  people chosen for the places of the template (S-1806)
     */
    public function start(string $key, array $values, User $actor, mixed $fields = null, array $team = []): Project
    {
        return DB::transaction(function () use ($key, $values, $actor, $fields, $team): Project {
            $project = $this->make($this->file($key, $actor), $values, $actor, $fields);
            // Whoever starts a project leads it; it still takes the right over members to add others.
            abort_unless($team === [] || $this->permissions->allows($actor, 'projects.members.manage', $project->id), 403);
            foreach ($team as $i => $person) {
                $this->members->join($project, $person['user_id'], $person['project_role_id'], $actor, "team.{$i}.user_id");
            }

            return $project;
        });
    }

    /**
     * A new project with the plan and tasks of another one, by the same way as a template that is kept nowhere (S-1804).
     *
     * @param  array<string, mixed>  $values
     */
    public function copy(Project $source, array $values, User $actor, mixed $fields = null): Project
    {
        return DB::transaction(function () use ($source, $values, $actor, $fields): Project {
            // As a file would hold it, so both ways read the same.
            /** @var array<array-key, mixed> $payload */
            $payload = json_decode((string) json_encode($this->contentOf($source, $source->name, null, $actor)), true, flags: JSON_THROW_ON_ERROR);
            $project = $this->make($payload, $values, $actor, $fields);
            $this->audit->record('projects.project.copied', $project, ['number' => $project->number, 'from' => $source->number], $actor);

            return $project;
        });
    }

    /** Whether the actor, who leads what they start, may choose people for it. */
    public function mayChoosePeople(User $actor): bool
    {
        return $this->permissions->allows($actor, 'projects.members.manage')
            || in_array('projects.members.manage', ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->permissionKeys(), true);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @param  array<string, mixed>  $values
     */
    private function make(array $payload, array $values, User $actor, mixed $fields): Project
    {
        $custom = $this->fields->readForStart($fields, $actor);
        $tools = $this->tools(is_string($values['start_date'] ?? null) ? $values['start_date'] : null, $actor);
        $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();

        return DB::transaction(function () use ($payload, $values, $actor, $tools, $lead, $custom): Project {
            // Without a list the usual one; one that is empty stays empty.
            $points = ! is_array($payload['kickoff'] ?? null) ? null : array_values(array_filter(array_map(fn (array $row): ?string => $tools->text($row['text'] ?? null, 191), TemplateTools::rows($payload['kickoff'], KickoffList::MAX)), is_string(...)));
            $project = $this->projects->create($values, $actor, $lead->id, $custom, $points);
            $refs = [];
            foreach (TemplateTools::rows($payload['packages'] ?? null, self::MAX_ROWS) as $row) {
                $name = $tools->text($row['name'] ?? null, 191);
                if ($name === null) {
                    continue;
                }
                [$start, $end] = [$tools->day($row['start'] ?? null), $tools->day($row['end'] ?? null)];
                $minutes = $row['minutes'] ?? null;
                $package = $this->packages->add($project, [
                    'name' => $name, 'billable' => ($row['billable'] ?? true) !== false, 'start_date' => $start, 'end_date' => $end !== null && $start !== null && $end < $start ? $start : $end,
                    'planned_minutes' => is_int($minutes) && $minutes > 0 && $minutes <= 60000000 ? $minutes : null,
                    'service_category' => is_string($row['category'] ?? null) && isset(app(Categories::class)->all()[$row['category']]) ? $row['category'] : null,
                ], self::id($refs, $row['parent'] ?? null));
                self::keep($refs, $row['ref'] ?? null, "package:{$package->id}");
                // Own fields (S-1811): without those the starter may not see, or that are gone or no longer fit.
                $this->fields->of('work_package')->write($package, $this->fields->of('work_package')->fitting($row['fields'] ?? null, $actor, $project));
            }
            foreach (TemplateTools::rows($payload['milestones'] ?? null, self::MAX_ROWS) as $row) {
                [$name, $day] = [$tools->text($row['name'] ?? null, 191), $tools->day($row['day'] ?? null)];
                if ($name !== null && $day !== null) {
                    $milestone = $this->plan->milestone($project, ['name' => $name, 'due_date' => $day, 'work_package_id' => self::id($refs, $row['package'] ?? null), 'billing_relevant' => ($row['billing'] ?? false) === true], null, $actor);
                    self::keep($refs, $row['ref'] ?? null, "milestone:{$milestone->id}");
                }
            }
            $parts = is_array($payload['parts'] ?? null) ? $payload['parts'] : [];
            foreach ($this->parts->all() as $module => $part) {
                if (is_array($parts[$module] ?? null)) {
                    $refs += $part->apply($parts[$module], $project->id, $refs, $tools, $actor);
                }
            }
            foreach (TemplateTools::rows($payload['links'] ?? null, self::MAX_ROWS) as $row) {
                $from = $refs[TemplateTools::ref($row['from'] ?? null) ?? ''] ?? null;
                $to = $refs[TemplateTools::ref($row['to'] ?? null) ?? ''] ?? null;
                $kind = $row['kind'] ?? 'FS';
                $lag = $row['lag'] ?? 0;
                if ($from === null || $to === null || ! in_array($kind, PlanDependency::KINDS, true) || ! is_int($lag) || abs($lag) > PlanDependency::MAX_LAG) {
                    continue;
                }
                try {
                    $this->plan->link($project, $from, $to, $kind, $lag, $actor);
                } catch (ValidationException) {
                    // A circle in a file somebody wrote: the project is worth more than the arrow.
                }
            }

            return $project;
        });
    }

    /** Make a template of a project. */
    public function keepFrom(Project $project, string $name, ?string $description, User $actor): ProjectTemplate
    {
        return $this->store($this->contentOf($project, $name, $description, $actor), $actor);
    }

    /** @return array<string, mixed> what a template of the project holds */
    private function contentOf(Project $project, string $name, ?string $description, User $actor): array
    {
        $read = $this->plan->read($project, $actor, false);
        $days = array_filter([$project->start_date?->toDateString(), ...array_column($read['items'], 'from')], is_string(...));
        $tools = $this->tools($days === [] ? null : min($days), $actor);
        $refs = [];
        $packages = [];
        $rows = WorkPackage::query()->where('project_id', $project->id)->orderBy('path')->limit(self::MAX_ROWS)->get();
        foreach (['packages' => WorkPackage::class, 'milestones' => Milestone::class, 'links' => PlanDependency::class] as $kind => $model) {
            $tools->left[$kind] = max(0, $model::query()->where('project_id', $project->id)->count() - self::MAX_ROWS);
        }
        $own = $this->fields->of('work_package')->values(Lists::strings($rows->pluck('id')->all()), $this->fields->of('work_package')->visible($actor, $project));
        foreach ($rows as $i => $p) {
            $refs["package:{$p->id}"] = 'p'.($i + 1);
            $packages[] = [
                'ref' => 'p'.($i + 1), 'parent' => $p->parent_id === null ? null : $refs["package:{$p->parent_id}"] ?? null, 'name' => $p->name,
                'start' => $tools->number($p->start_date?->toDateString()), 'end' => $tools->number($p->end_date?->toDateString()),
                'minutes' => $p->planned_minutes, 'billable' => $p->billable, 'category' => $p->service_category,
                ...(isset($own[$p->id]) ? ['fields' => $own[$p->id]] : []),
            ];
        }
        $milestones = [];
        foreach (Milestone::query()->where('project_id', $project->id)->orderBy('due_date')->limit(self::MAX_ROWS)->get() as $i => $m) {
            $refs["milestone:{$m->id}"] = 'm'.($i + 1);
            $milestones[] = ['ref' => 'm'.($i + 1), 'package' => $m->work_package_id === null ? null : $refs["package:{$m->work_package_id}"] ?? null, 'name' => $m->name, 'day' => $tools->number($m->due_date->toDateString()), 'billing' => $m->billing_relevant];
        }
        $parts = [];
        foreach ($this->parts->all() as $module => $part) {
            $parts[$module] = $part->take($project->id, $refs, $tools, $actor);
        }
        $links = [];
        foreach (PlanDependency::query()->where('project_id', $project->id)->orderBy('id')->limit(self::MAX_ROWS)->get() as $l) {
            if (isset($refs[$l->predecessor], $refs[$l->successor])) {
                $links[] = ['from' => $refs[$l->predecessor], 'to' => $refs[$l->successor], 'kind' => $l->kind, 'lag' => $l->lag_days];
            }
        }

        $this->left = array_filter($tools->left);

        $roles = ProjectRole::query()->get()->keyBy('id');
        $team = array_values(ProjectMember::query()->where('project_id', $project->id)->whereNull('left_on')->get()->groupBy('project_role_id')
            ->map(fn (Collection $members, string $role): array => ['role' => $roles->get($role)->key ?? '', 'name' => $roles->get($role)?->label() ?? '', 'count' => $members->count()])->sortBy('role')->all());

        return [
            'format' => self::FORMAT, 'name' => $name, 'description' => $description ?? '', 'category' => 'own', 'billing_model' => $project->billing_model,
            'packages' => $packages, 'milestones' => $milestones, 'links' => $links, 'parts' => (object) $parts,
            'team' => $team, 'kickoff' => array_map(fn (string $text): array => ['text' => $text], $this->kickoff->texts($project)),
        ];
    }

    /** What the last copy or kept template had to leave out, as a sentence; null when all of it went along. */
    public function leftOut(): ?string
    {
        return $this->left === [] ? null : (string) __('projects:templates.left_out', ['limit' => self::MAX_ROWS, 'packages' => 0, 'milestones' => 0, 'links' => 0, 'tasks' => 0, 'rules' => 0, ...$this->left]);
    }

    /** A template from a file. What is in it is read with care when a project is made, not here. */
    public function import(string $json, User $actor): ProjectTemplate
    {
        try {
            $payload = strlen($json) > self::MAX_BYTES ? null : json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $payload = null;
        }
        if (! is_array($payload) || ($payload['format'] ?? null) !== self::FORMAT || $this->tools(null, $actor)->text($payload['name'] ?? null, 191) === null) {
            throw ValidationException::withMessages(['file' => __('projects:errors.template_file')]);
        }

        return $this->store(array_intersect_key($payload, array_flip(['format', 'name', 'description', 'category', 'billing_model', 'packages', 'milestones', 'links', 'parts', 'team', 'kickoff'])), $actor);
    }

    /**
     * The template as a file for the person: without the restricted own fields they may not see (S-1811).
     *
     * @return array<array-key, mixed>
     */
    public function file(string $key, User $user): array
    {
        $payload = $this->payload($key);
        if (is_array($payload['packages'] ?? null)) {
            $payload['packages'] = array_map(function (mixed $row) use ($user): mixed {
                if (is_array($row) && isset($row['fields'])) {
                    $row['fields'] = $this->fields->of('work_package')->fitting($row['fields'], $user, null);
                    if ($row['fields'] === []) {
                        unset($row['fields']);
                    }
                }

                return $row;
            }, $payload['packages']);
        }

        return $payload;
    }

    public function delete(string $id, User $actor): void
    {
        $template = ProjectTemplate::query()->findOrFail(strtolower($id));
        DB::transaction(function () use ($template, $actor): void {
            $template->delete();
            $this->audit->record('projects.template.deleted', $template, ['name' => $this->tools(null, $actor)->text($template->payload['name'] ?? null, 191)], $actor);
        });
    }

    /** @param array<array-key, mixed> $payload */
    private function store(array $payload, User $actor): ProjectTemplate
    {
        if (ProjectTemplate::query()->count() >= self::MAX_OWN) {
            throw ValidationException::withMessages(['file' => __('projects:errors.template_many', ['limit' => self::MAX_OWN]), 'name' => __('projects:errors.template_many', ['limit' => self::MAX_OWN])]);
        }

        return DB::transaction(function () use ($payload, $actor): ProjectTemplate {
            $template = ProjectTemplate::query()->create(['payload' => $payload, 'outline' => ProjectTemplate::outlineOf($payload)]);
            $this->audit->record('projects.template.saved', $template, ['name' => $this->tools(null, $actor)->text($payload['name'] ?? null, 191)], $actor);

            return $template;
        });
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return Card
     */
    private function card(string $key, array $payload, bool $own, User $user): array
    {
        $tools = $this->tools(null, $user);
        $packages = TemplateTools::rows($payload['packages'] ?? null, self::MAX_ROWS);
        $ends = array_filter([...array_column($packages, 'end'), ...array_column(TemplateTools::rows($payload['milestones'] ?? null, self::MAX_ROWS), 'day')], is_int(...));
        $category = $payload['category'] ?? null;
        $billing = $payload['billing_model'] ?? null;
        $parts = is_array($payload['parts'] ?? null) ? $payload['parts'] : [];
        $work = is_array($parts['work'] ?? null) ? $parts['work'] : [];
        $automation = is_array($parts['automation'] ?? null) && isset($this->parts->all()['automation']) ? $parts['automation'] : [];

        return [
            'key' => $key, 'own' => $own, 'name' => $tools->text($payload['name'] ?? null, 191) ?? '', 'description' => $tools->text($payload['description'] ?? null, 500) ?? '',
            'category' => $own || ! is_string($category) || ! in_array($category, self::CATEGORIES, true) ? 'own' : $category,
            'billing_model' => is_string($billing) && in_array($billing, Project::BILLING_MODELS, true) ? $billing : 'time_and_material',
            'packages' => array_values(array_filter(array_map(fn (array $p): ?string => $tools->text($p['name'] ?? null, 191), $packages), is_string(...))),
            'milestones' => count(TemplateTools::rows($payload['milestones'] ?? null, self::MAX_ROWS)), 'tasks' => count(TemplateTools::rows($work['tasks'] ?? null, self::MAX_ROWS)),
            'rules' => count(TemplateTools::rows($automation['rules'] ?? null, self::MAX_ROWS)), 'days' => $ends === [] ? 0 : max($ends) + 1,
            'team' => $this->places($payload, $tools),
        ];
    }

    /**
     * The places of a template by the roles this company has. Whoever starts the project takes one of its leads.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<array{role: string, name: string, count: int}>
     */
    private function places(array $payload, TemplateTools $tools): array
    {
        $rows = TemplateTools::rows($payload['team'] ?? null, self::MAX_TEAM);
        $this->roles ??= $rows === [] ? null : array_values(ProjectRole::query()->orderBy('id')->get()->all());
        $places = [];
        $left = self::MAX_TEAM;
        foreach ($rows as $row) {
            $name = $tools->text($row['name'] ?? null, 191);
            // An own role of another company is known here only by its name.
            $role = array_find($this->roles ?? [], fn (ProjectRole $r): bool => $r->is_system ? $r->key === ($row['role'] ?? null) : $r->label() === $name);
            $count = is_int($row['count'] ?? null) ? min($row['count'], $left) - ($role?->key === 'project_lead' ? 1 : 0) : 0;
            if ($role !== null && $count > 0 && ! isset($places[$role->id])) {
                $places[$role->id] = ['role' => $role->id, 'name' => $role->label(), 'count' => $count];
                $left -= $count;
            }
        }

        return array_values($places);
    }

    private function tools(?string $first, User $user): TemplateTools
    {
        return new TemplateTools($first ?? now()->setTimezone($this->tenant->current()->timezone)->toDateString(), array_values(array_filter([$user->locale, $this->tenant->current()->default_locale])));
    }

    /** @return array<array-key, mixed>|null */
    private static function shipped(string $key): ?array
    {
        $file = dirname(__DIR__)."/resources/templates/{$key}.json";
        $payload = preg_match('/\A[a-z_]{1,40}\z/', $key) === 1 && File::exists($file) ? json_decode(File::get($file), true) : null;

        return is_array($payload) ? $payload : null;
    }

    /** @param array<string, string> $refs */
    private static function keep(array &$refs, mixed $ref, string $key): void
    {
        $name = TemplateTools::ref($ref);
        if ($name !== null) {
            $refs[$name] ??= $key;
        }
    }

    /**
     * The id of the package a name stands for.
     *
     * @param  array<string, string>  $refs
     */
    private static function id(array $refs, mixed $ref): ?string
    {
        $key = $refs[TemplateTools::ref($ref) ?? ''] ?? '';

        return str_starts_with($key, 'package:') ? substr($key, 8) : null;
    }
}
