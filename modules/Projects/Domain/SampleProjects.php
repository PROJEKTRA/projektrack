<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\User;
use App\Samples\Samples;
use App\Samples\SampleSource;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;

/** Two invented projects with their work packages, without amounts and hours (S-1798). */
final class SampleProjects implements SampleSource
{
    /** Name of a project and its packages, as endings of projects:samples. */
    private const array PROJECTS = [
        'site' => ['site_plan', 'site_design', 'site_launch'],
        'move' => ['move_prepare', 'move_day', 'move_after'],
    ];

    public function __construct(private readonly Projects $projects, private readonly WorkBreakdown $packages, private readonly TenantContext $tenant, private readonly Permissions $permissions, private readonly RoleManager $roles, private readonly KickoffList $kickoff) {}

    public function module(): string
    {
        return 'projects';
    }

    public function place(): int
    {
        return 20;
    }

    public function right(): string
    {
        return 'projects.create';
    }

    public function tables(): array
    {
        return ['projects', 'work_packages'];
    }

    public function parts(): array
    {
        return ['project_members', 'project_job_roles', 'project_field_values', 'plan_dependencies', 'work_package_assignees', 'work_package_roles', 'project_checks'];
    }

    public function make(array $ids, User $actor, string $locale): array
    {
        $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
        $monday = CarbonImmutable::parse(now($this->tenant->current()->timezone)->toDateString(), 'UTC')->startOfWeek();
        $made = ['projects' => [], 'work_packages' => []];
        foreach (array_keys(self::PROJECTS) as $i => $key) {
            $project = $this->projects->create([
                'name' => Samples::mark(__("projects:samples.{$key}", [], $locale), $locale), 'company_id' => $ids['companies'][$i] ?? null, 'billing_model' => 'time_and_material',
                'start_date' => $monday->addWeeks($i)->toDateString(), 'end_date' => $monday->addWeeks($i + 6)->subDays(3)->toDateString(), 'currency' => $this->tenant->current()->base_currency,
            ], $actor, $lead->id, sample: true);
            $made['projects'][$project->id] = $project->name;
            foreach (self::PROJECTS[$key] as $n => $package) {
                $from = $monday->addWeeks($i + 2 * $n);
                $made['work_packages'][$this->packages->add($project, [
                    'name' => $name = __("projects:samples.{$package}", [], $locale), 'billable' => true, 'start_date' => $from->toDateString(), 'end_date' => $from->addDays(11)->toDateString(),
                ], null)->id] = $name;
            }
        }

        return $made;
    }

    public function names(array $ids): array
    {
        $names = [];
        foreach (Project::query()->whereIn('id', $ids['projects'] ?? [])->orderBy('number')->get(['id', 'name']) as $project) {
            // A point of one's own at the start is work of the company; ticking the given ones is trying out.
            $names[$project->id] = $this->kickoff->isUsual($project) ? $project->name : "{$project->name}: ".__('projects:kickoff.title');
        }
        foreach (WorkPackage::query()->whereIn('id', $ids['work_packages'] ?? [])->orderBy('id')->get(['id', 'name']) as $package) {
            $names[$package->id] = $package->name;
        }

        return $names;
    }

    public function remove(array $ids, User $actor): void
    {
        $projects = $ids['projects'] ?? [];
        $people = User::query()->whereIn('id', ProjectMember::query()->whereIn('project_id', $projects)->select('user_id'))->get();
        ProjectMember::query()->whereIn('project_id', $projects)->delete();
        // Packages below others go first; deeper paths are longer.
        foreach (WorkPackage::query()->whereIn('id', $ids['work_packages'] ?? [])->get()->sortByDesc(fn (WorkPackage $p): int => strlen($p->path)) as $package) {
            $package->delete();
        }
        ProjectCheck::query()->whereIn('project_id', $projects)->delete();
        Project::query()->whereIn('id', $projects)->delete();
        // Roles in projects count for the kind of user.
        $this->permissions->flush();
        foreach ($people as $person) {
            $this->roles->refreshUserType($person);
        }
    }
}
