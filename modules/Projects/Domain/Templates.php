<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\ProjectRole;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use JsonException;
use Modules\Projects\Contracts\TemplateParts;
use Modules\Projects\Contracts\TemplateTools;

/**
 * The gallery of project templates (PRD-TPL-01, PRD-PROJ-08): shipped ones
 * and those of the company, as portable JSON. A template holds packages,
 * milestones, dependencies and what other modules add; never people,
 * customers, hours booked or amounts.
 *
 * @phpstan-type Card array{key: string, own: bool, name: string, description: string, category: string, billing_model: string, packages: list<string>, milestones: int, tasks: int, rules: int, days: int}
 */
final class Templates
{
    public const int FORMAT = 1;

    public const int MAX_BYTES = 1048576;

    private const int MAX_OWN = 200;

    private const int MAX_ROWS = 300;

    private const array CATEGORIES = ['customer', 'team', 'product', 'business', 'own'];

    public function __construct(
        private readonly Projects $projects,
        private readonly WorkBreakdown $packages,
        private readonly Plan $plan,
        private readonly TemplateParts $parts,
        private readonly ProjectFields $fields,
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
     */
    public function start(string $key, array $values, User $actor, mixed $fields = null): Project
    {
        $payload = $this->payload($key);
        $custom = $this->fields->readForStart($fields, $actor);
        $tools = $this->tools(is_string($values['start_date'] ?? null) ? $values['start_date'] : null, $actor);
        $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();

        return DB::transaction(function () use ($payload, $values, $actor, $tools, $lead, $custom): Project {
            $project = $this->projects->create($values, $actor, $lead->id, $custom);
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
                    'service_category' => in_array($row['category'] ?? null, WorkPackage::CATEGORIES, true) ? $row['category'] : null,
                ], self::id($refs, $row['parent'] ?? null));
                self::keep($refs, $row['ref'] ?? null, "package:{$package->id}");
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
        $read = $this->plan->read($project, $actor, false);
        $days = array_filter([$project->start_date?->toDateString(), ...array_column($read['items'], 'from')], is_string(...));
        $tools = $this->tools($days === [] ? null : min($days), $actor);
        $refs = [];
        $packages = [];
        foreach (WorkPackage::query()->where('project_id', $project->id)->orderBy('path')->limit(self::MAX_ROWS)->get() as $i => $p) {
            $refs["package:{$p->id}"] = 'p'.($i + 1);
            $packages[] = [
                'ref' => 'p'.($i + 1), 'parent' => $p->parent_id === null ? null : $refs["package:{$p->parent_id}"] ?? null, 'name' => $p->name,
                'start' => $tools->number($p->start_date?->toDateString()), 'end' => $tools->number($p->end_date?->toDateString()),
                'minutes' => $p->planned_minutes, 'billable' => $p->billable, 'category' => $p->service_category,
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

        return $this->store([
            'format' => self::FORMAT, 'name' => $name, 'description' => $description ?? '', 'category' => 'own', 'billing_model' => $project->billing_model,
            'packages' => $packages, 'milestones' => $milestones, 'links' => $links, 'parts' => (object) $parts,
        ], $actor);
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

        return $this->store(array_intersect_key($payload, array_flip(['format', 'name', 'description', 'category', 'billing_model', 'packages', 'milestones', 'links', 'parts'])), $actor);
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
        ];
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
