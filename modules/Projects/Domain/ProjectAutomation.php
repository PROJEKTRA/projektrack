<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Authorization\Permissions;
use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\Models\User;
use Modules\Crm\Contracts\CompanyDirectory;

/** What projects bring to rules. */
final class ProjectAutomation extends AutomationSource
{
    public function __construct(private readonly CompanyDirectory $companies, private readonly Permissions $permissions) {}

    public function triggers(): array
    {
        // No word and no field of these tells a budget: that has a right of its own (S-1886).
        $life = array_map(fn (string $what): array => ['key' => "projects.{$what}", 'label' => "projects:auto.{$what}", 'items' => null, 'permission' => 'projects.view', 'settings' => [], 'values' => ['project.number', 'project.name', 'project.customer']], ['created', 'held', 'resumed', 'closed']);
        $budget = fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'items' => null, 'permission' => 'projects.budget.view', 'settings' => [
            ['key' => 'reached', 'label' => 'projects:auto.reached', 'kind' => 'choice', 'required' => false, 'options' => array_map(fn (int $p): array => ['value' => (string) $p, 'text' => "{$p} %"], Budgets::THRESHOLDS)],
        ], 'values' => ['budget.contract', 'budget.percent', 'budget.project']];

        return [...$life, $budget('projects.budget', 'projects:auto.budget'), $budget('projects.quota', 'projects:auto.quota'), ['also' => ['rates.view_sales']] + $budget('projects.budget_money', 'projects:auto.budget_money')];
    }

    public function fields(string $trigger, User $user, ?string $projectId): array
    {
        if (str_starts_with($trigger, 'projects.budget') || $trigger === 'projects.quota') {
            return [];
        }

        return [
            ...($projectId === null && $this->permissions->allows($user, 'crm.view') ? [['key' => 'customer', 'label' => 'automation:field.customer', 'kind' => 'choices', 'options' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $this->companies->choices())]] : []),
            ['key' => 'billing', 'label' => 'automation:field.billing', 'kind' => 'choices', 'options' => array_map(fn (string $m): array => ['value' => $m, 'text' => (string) __("projects:billing.{$m}")], Project::BILLING_MODELS)],
        ];
    }

    /** @param string $what created, held, resumed or closed */
    public function raise(string $what, Project $project, string $actorId): void
    {
        event(new Happened("projects.{$what}", null, $project->id, $actorId, [], [
            'project.number' => $project->number, 'project.name' => $project->name, 'project.customer' => $this->companies->names([$project->company_id])[$project->company_id] ?? '',
        ], ['customer' => [$project->company_id], 'billing' => [$project->billing_model]]));
    }
}
