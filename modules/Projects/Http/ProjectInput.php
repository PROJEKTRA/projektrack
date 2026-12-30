<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Http;

use App\Domain\Money\Amount;
use App\Domain\Money\Currencies;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ApprovedMinutes;
use Modules\Projects\Contracts\BilledWork;
use Modules\Projects\Contracts\PurchasedCosts;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Figures;
use Modules\Projects\Domain\HealthRules;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectFields;
use Modules\Projects\Domain\WorkPackage;

final class ProjectInput
{
    public function __construct(
        private readonly CompanyDirectory $companies,
        private readonly ApprovedMinutes $minutes,
        private readonly BilledWork $billed,
        private readonly PurchasedCosts $purchased,
        private readonly TenantContext $tenant,
        private readonly ProjectFields $fields,
        private readonly HealthRules $health,
        private readonly Figures $figures,
    ) {}

    /**
     * The own fields of the form (BL-052): what changes, checked. A required field
     * is asked for a new project and when it is sent; one the user may not see is refused.
     *
     * @return array<string, string|null>
     */
    public function custom(Request $request, User $user, ?Project $project): array
    {
        return $this->fields->read($request->input('fields'), $user, $project);
    }

    /** @return array<string, mixed> */
    public function validate(Request $request, User $user, ?Project $project): array
    {
        // An identifier in capitals is the same identifier; stored ones are lower case.
        if (is_string($request->input('company_id'))) {
            $request->merge(['company_id' => strtolower($request->input('company_id'))]);
        }
        $mayMoney = $user->can('projects.budget.view', $project === null ? [] : [$project]);
        abort_if($request->has('budget_minor') && ! $mayMoney, 403);
        // While a rule holds the value of the time against it, moving it until the light changes would tell that value (S-1921).
        abort_if($project !== null && $request->has('budget_minor') && $request->integer('budget_minor') !== ($project->budget_minor ?? 0) && $this->budgetLocked($project, $user), 403);
        // The hour budget one may not see is not overwritten either (BL-124); a new project
        // has none yet, so whoever may create it may set it.
        abort_if($project !== null && $request->has('budget_minutes') && ! $mayMoney, 403);
        // Nor when the health turns amber; the form sends the value it was given.
        abort_if($project !== null && ! $mayMoney && $request->has('amber_percent') && $request->integer('amber_percent') !== $project->amber_percent, 403);
        // Who pays, and in which currency, is not for project leads to change.
        abort_if($project !== null && ! $user->can('projects.contracts.manage', [$project])
            && ($request->input('company_id') !== $project->company_id || $request->input('currency') !== $project->currency || $request->input('billing_model') !== $project->billing_model), 403);

        /** @var array<string, mixed> $values */
        $values = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:191'],
            'company_id' => ['required', 'ulid', function (string $attribute, mixed $value, callable $fail) use ($project): void {
                // A project keeps its customer even when that one was archived.
                if (! is_string($value) || ($value !== $project?->company_id && ! $this->companies->isActive($value))) {
                    $fail(__('projects:errors.company'));
                }
            }],
            'status' => [$project === null ? 'missing' : 'sometimes', Rule::in(Project::STATUSES)],
            'billing_model' => ['required', Rule::in(Project::BILLING_MODELS)],
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'budget_minutes' => ['nullable', 'integer', 'between:0,60000000'],
            'budget_minor' => ['sometimes', 'nullable', 'integer', 'between:0,1000000000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}\z/', fn (string $attribute, mixed $value, callable $fail) => is_string($value) && Amount::isCurrency($value) ?: $fail(__('validation.in', ['attribute' => $attribute])),
                Rule::in(Currencies::allowed($this->tenant->current()->base_currency, $project?->currency)),
                // Stored minor units are never converted: once money or time is held, the currency stays (FIN-10).
                fn (string $attribute, mixed $value, callable $fail) => $project === null || $value === $project->currency || ! $this->holdsMoney($project) ?: $fail(__('projects:errors.currency_held'))],
            'amber_percent' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();

        return $values;
    }

    /** Whether a rule for the light counts the budget of money and the person may not see what is held against it. */
    public function budgetLocked(Project $project, User $user): bool
    {
        return ! $this->figures->sees($user, $project->id)['sales'] && $this->health->counts('budget', $project);
    }

    /** The currency is still free to change, asked again while nobody can enter an amount (Projects::update()). */
    public function currencyFree(Project $locked): void
    {
        if ($this->holdsMoney($locked)) {
            throw ValidationException::withMessages(['currency' => __('projects:errors.currency_held')]);
        }
    }

    /** Approved time, a planned cost, a budget amount, an invoice or a cost of a supplier in the currency of the project. */
    private function holdsMoney(Project $project): bool
    {
        return $project->budget_minor !== null
            || Contract::query()->where('project_id', $project->id)->whereNotNull('budget_minor')->exists()
            || WorkPackage::query()->where('project_id', $project->id)->whereNotNull('planned_cost_minor')->exists()
            || $this->minutes->byWorkPackage($project->id) !== []
            || $this->billed->hasInvoices($project->id)
            || $this->purchased->exist($project->id);
    }
}
