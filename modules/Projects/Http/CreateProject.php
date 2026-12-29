<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Assistant\Action;
use App\Assistant\Context;
use App\Assistant\Done;
use App\Assistant\Field;
use App\Assistant\Given;
use App\Assistant\Names;
use App\Assistant\Step;
use App\Models\ProjectRole;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\Projects;

/** "Project Website for Demo d.o.o., from 1 March" (S-1862). */
final class CreateProject implements Action
{
    public function __construct(private readonly ProjectInput $input, private readonly Projects $projects, private readonly CompanyDirectory $companies, private readonly TenantContext $tenant) {}

    public function key(): string
    {
        return 'create_project';
    }

    public function module(): string
    {
        return 'projects';
    }

    public function shape(): string
    {
        return '{"action":"create_project","name":name of the new project,"customer":name or number of the customer,"start":day,"end":day,"billing":one of "time_and_material","fixed_price","retainer","hour_package","mixed","internal"}';
    }

    public function takes(): array
    {
        return ['name' => 'text', 'customer' => 'name', 'start' => 'day', 'end' => 'day', 'billing' => 'word'];
    }

    public function scopes(): array
    {
        return ['projects:read', 'projects:write', 'crm:read'];
    }

    public function may(User $user): bool
    {
        return $user->can('projects.create');
    }

    public function propose(User $user, Given $given, Context $context): Step
    {
        $companies = array_map(fn (array $c): array => Names::option($c['id'], "{$c['number']} {$c['name']}", $c['number'], $c['name']), $this->companies->choices());

        return new Step([
            Field::of('name', 'projects:field.name', $given->text('name'), true)->from($given, 'name'),
            $context->choice('company', 'company_id', 'projects:field.company', $given->text('customer'), $companies, 'projects:assistant.no_company')->from($given, 'customer'),
            Field::choice('billing_model', 'projects:field.billing_model', Field::words('projects:billing.', Project::BILLING_MODELS), value: $given->one('billing', Project::BILLING_MODELS) ?? ($given->document() ? null : 'time_and_material'))->from($given, 'billing'),
            Field::of('start_date', 'projects:field.start_date', $given->text('start'), kind: 'day')->from($given, 'start'),
            Field::of('end_date', 'projects:field.end_date', $given->text('end'), kind: 'day')->from($given, 'end'),
        ], $given->text('name'), 'project');
    }

    public function run(User $user, array $values): Done
    {
        $company = is_string($values['company_id'] ?? null) ? $values['company_id'] : '';
        $values['currency'] = $this->companies->billing($company, now($this->tenant->current()->timezone)->toDateString())['currency'] ?? $this->tenant->current()->base_currency;
        $request = Request::create('/', 'POST', $values);
        $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
        $project = $this->projects->create($this->input->validate($request, $user, null), $user, $lead->id, $this->input->custom($request, $user, null));

        return new Done($project->id, "{$project->number} {$project->name}", route('projects.show', $project->id, false));
    }
}
