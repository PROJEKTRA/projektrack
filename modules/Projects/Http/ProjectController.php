<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Http\Controllers\Controller;
use App\Models\ProjectRole;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\JobRoleCatalog;
use Modules\Projects\Contracts\ProjectOrigin;
use Modules\Projects\Domain\Categories;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\KickoffList;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\Projects;

/**
 * Projects (S-0940): list, details, create and change.
 */
class ProjectController extends Controller
{
    public function index(Request $request, Projects $projects, ProjectView $view, CompanyDirectory $companies, TenantContext $tenant, ProjectFields $fields): Response
    {
        $user = $this->currentUser($request);
        $status = $request->query('status');
        $status = in_array($status, Project::STATUSES, true) ? $status : 'active';
        $query = $projects->visibleTo($user)->where('status', $status);
        // An exact match on own fields: ?field[<id>]=<value> (BL-052).
        $filters = $fields->filter($query, $request->query('field'), $user);
        $page = $query->orderBy('name')->orderBy('id')->paginate(50)->withQueryString();

        return Inertia::render('Projects::Projects', [
            'projects' => ['data' => $view->rows(array_values($page->items()), $user), 'prev_page_url' => $page->previousPageUrl(), 'next_page_url' => $page->nextPageUrl()],
            'status' => $status,
            'filters' => (object) $filters,
            'form' => self::form($user, $companies, $tenant, null),
        ]);
    }

    public function show(Request $request, string $project, ProjectView $view, CompanyDirectory $companies, TenantContext $tenant, ProjectOrigin $origin): Response
    {
        $user = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        $mayMembers = $user->can('projects.members.manage', $model);

        ['explained' => $explained] = $details = $view->details($model, $user, true);
        unset($details['explained']);

        return Inertia::render('Projects::Project', [
            'project' => $details,
            // How its figures are made, and what is missing (S-2045).
            'explained' => $explained,
            'origin' => $origin->of($model->id, $user),
            'form' => $form = self::form($user, $companies, $tenant, $model),
            // A copy is a new project: other customers and rights than the one it comes from.
            'copyForm' => $form['can']['copy'] ? self::form($user, $companies, $tenant, null) : null,
            'kickoff' => app(KickoffList::class)->read($model),
            // Leavers are not offered (BL-071).
            'users' => $mayMembers ? self::people() : [],
            'roles' => $mayMembers ? ProjectRole::query()->orderBy('id')->get()->map(fn (ProjectRole $r): array => ['value' => $r->id, 'text' => $view->roleName($r)])->all() : [],
            'contractTypes' => Contract::TYPES,
            'categories' => app(Categories::class)->options(),
            // The work roles a package can be assigned to (S-1710); empty where the rates module is off.
            'jobRoles' => app(JobRoleCatalog::class)->options(),
            'today' => now()->setTimezone($tenant->current()->timezone)->toDateString(),
        ]);
    }

    public function store(Request $request, ProjectInput $input, Projects $projects): RedirectResponse
    {
        $project = self::made($request, $input, $projects, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:saved')]);

        // A project made where a task is made goes back to it (BL-092).
        return $request->boolean('stay') ? back() : to_route('projects.show', $project->id);
    }

    /** Shared by the page and the API. */
    public static function made(Request $request, ProjectInput $input, Projects $projects, User $user): Project
    {
        $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();

        return $projects->create($input->validate($request, $user, null), $user, $lead->id, $input->custom($request, $user, null));
    }

    public function update(Request $request, string $project, ProjectInput $input, Projects $projects): RedirectResponse
    {
        $user = $this->currentUser($request);
        $model = Project::query()->findOrFail($project);
        $projects->update($model, $input->validate($request, $user, $model), $user, $input->custom($request, $user, $model), $input->currencyFree(...));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('projects:saved')]);

        return to_route('projects.show', $project);
    }

    /** @return list<array{value: string, text: string}> who can join a project */
    public static function people(): array
    {
        return array_values(User::query()->whereNotIn('user_type', ['portal', 'service'])->whereNull('deactivated_at')->orderBy('name')->get()->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all());
    }

    /** @return array{can: array<string, bool>, ...<string, mixed>} */
    public static function form(User $user, CompanyDirectory $companies, TenantContext $tenant, ?Project $project): array
    {
        $on = $project === null ? [] : [$project];
        $edit = $project === null ? $user->can('projects.create') : $user->can('projects.manage', $on);
        // Other customers are offered only to those who may change the customer.
        $choices = $edit && ($project === null || $user->can('projects.contracts.manage', $on)) ? $companies->choices() : [];
        if ($edit && $project !== null && ! in_array($project->company_id, array_column($choices, 'id'), true)) {
            $choices[] = ['id' => $project->company_id, 'number' => '', 'name' => $companies->names([$project->company_id])[$project->company_id] ?? ''];
        }

        return [
            'companies' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $choices),
            'billingModels' => Project::BILLING_MODELS,
            'statuses' => Project::STATUSES,
            'currency' => $tenant->current()->base_currency,
            'fields' => ProjectFields::meta(app(ProjectFields::class)->visible($user, $project)),
            ...($project === null ? [] : [
                'packageFields' => ProjectFields::meta(app(ProjectFields::class)->of('work_package')->visible($user, $project)),
                'contractFields' => ProjectFields::meta(app(ProjectFields::class)->of('contract')->visible($user, $project)),
            ]),
            'can' => [
                'edit' => $edit,
                'copy' => $project !== null && $edit && $user->can('projects.create'),
                // The own fields of projects (BL-052) are a setting of the company.
                'fields' => $user->can('core.settings.manage'),
                'money' => $user->can('projects.budget.view', $on),
                // The budget of money of a contract (S-1826).
                'sales' => $project !== null && app(Figures::class)->sees($user, $project->id)['sales'],
                // A rule for the light counts the budget of money, and the person may not see what is held against it (S-1921).
                'budget_locked' => $project !== null && app(ProjectInput::class)->budgetLocked($project, $user),
                'members' => $project !== null && $user->can('projects.members.manage', $on),
                'contracts' => $project !== null && $user->can('projects.contracts.manage', $on),
                'wbs' => $project !== null && $user->can('projects.wbs.manage', $on),
                // The planned cost of a work package (S-0942).
                'cost' => $project !== null && app(Figures::class)->sees($user, $project->id)['cost'],
            ],
        ];
    }
}
