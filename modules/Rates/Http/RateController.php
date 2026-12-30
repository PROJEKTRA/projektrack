<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Http;

use App\Audit\AuditLog;
use App\Domain\Money\Amount;
use App\Domain\Money\Currencies;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Contracts\TimeValues;
use Modules\Rates\Domain\ExchangeRate;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\Margins;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\UserJobRole;
use Modules\Timesheets\Contracts\ApprovedTime;
use Modules\Timesheets\Contracts\BookingRoleGiven;

class RateController extends Controller
{
    /** Scopes offered in the form; the others follow the same rules. */
    private const array OFFERED = ['tenant', 'job_role', 'user', 'company', 'project', 'contract'];

    /** Levels on which a rate can hold for one job role only (BL-038, S-1719). */
    private const string WITH_ROLE = 'project,company,contract';

    public function index(Request $request, CompanyDirectory $companies, ProjectDirectory $projects, TenantContext $tenant): Response
    {
        $costs = $this->currentUser($request)->can('rates.view_cost');
        $rules = RateRule::query()->when(! $costs, fn ($q) => $q->where('kind', 'sales'))->orderBy('kind')->orderBy('scope')->orderBy('scope_id')->orderByDesc('valid_from')->get();
        $ids = fn (string $scope): array => array_values($rules->where('scope', $scope)->map(fn (RateRule $r): string => (string) $r->scope_id)->unique()->all());
        // A rate for one job role inside a project says which.
        $jobs = [];
        foreach (JobRole::query()->get() as $job) {
            $jobs[$job->id] = " · {$job->name}";
        }
        $contracts = [];
        foreach ($ids('contract') as $id) {
            $contract = $projects->contract($id);
            if ($contract !== null) {
                $contracts[$id] = $contract;
            }
        }
        $ofContracts = $projects->projects(array_values(array_unique(array_column($contracts, 'project_id'))));
        $names = [
            ...array_map(fn (array $c): string => $c['number'].' · '.($ofContracts[$c['project_id']]['name'] ?? ''), $contracts),
            ...$companies->names($ids('company')),
            ...array_column($projects->projects($ids('project')), 'name', 'id'),
            ...JobRole::query()->whereIn('id', $ids('job_role'))->get()->mapWithKeys(fn (JobRole $r): array => [$r->id => $r->name])->all(),
            ...User::query()->whereIn('id', $ids('user'))->get()->mapWithKeys(fn (User $u): array => [$u->id => $u->name])->all(),
        ];

        return Inertia::render('Rates::Rates', [
            'rules' => $rules->map(fn (RateRule $r): array => [
                'id' => $r->id, 'kind' => $r->kind, 'scope' => $r->scope, 'name' => ($names[$r->scope_id ?? ''] ?? '').($jobs[$r->job_role_id ?? ''] ?? ''), 'rate' => $r->rate, 'currency' => $r->currency,
                'valid_from' => $r->valid_from->toDateString(), 'valid_to' => $r->valid_to?->toDateString(),
            ])->all(),
            'exchange' => ExchangeRate::query()->orderByDesc('rate_date')->orderBy('from_currency')->limit(50)->get()->map(fn (ExchangeRate $e): array => ['id' => $e->id, 'from' => $e->from_currency, 'to' => $e->to_currency, 'rate' => $e->rate, 'date' => $e->rate_date->toDateString()])->all(),
            'kinds' => $costs ? ['sales', 'cost'] : ['sales'],
            'scopes' => self::OFFERED,
            'choices' => [
                'tenant' => [],
                'job_role' => JobRole::query()->whereNull('retired_at')->orderBy('name')->get()->map(fn (JobRole $r): array => ['value' => $r->id, 'text' => $r->name])->all(),
                'user' => User::query()->whereNotIn('user_type', ['portal', 'service'])->orderBy('name')->get()->map(fn (User $u): array => ['value' => $u->id, 'text' => $u->name])->all(),
                'company' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()),
                'project' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => $p['name']], $projects->active()),
                'contract' => self::contracts($projects),
            ],
            'currency' => $tenant->current()->base_currency,
            'today' => now($tenant->current()->timezone)->toDateString(),
            'assignments' => $this->assignments(),
            'projectRoles' => $this->projectRoles($projects, now($tenant->current()->timezone)->toDateString()),
            // From Admin > Users (BL-071): the rate dialog opens for this person; another tenant's id finds nobody.
            'person' => is_string($request->query('user')) ? User::query()->whereKey($request->query('user'))->value('id') : null,
            // From a client, a contract (S-1721) or a project (S-1831): the dialog opens with that level chosen.
            'prefill' => self::prefill($request, $companies, $projects),
        ]);
    }

    /** @return array{scope: string, scope_id: string}|null */
    private static function prefill(Request $request, CompanyDirectory $companies, ProjectDirectory $projects): ?array
    {
        $company = $request->string('company')->lower()->toString();
        if ($company !== '') {
            return $companies->names([$company]) === [] ? null : ['scope' => 'company', 'scope_id' => $company];
        }
        $project = $request->string('project')->lower()->toString();
        if ($project !== '') {
            return $projects->projects([$project]) === [] ? null : ['scope' => 'project', 'scope_id' => $project];
        }
        $contract = $request->string('contract')->lower()->toString();

        return $contract !== '' && $projects->contract($contract) !== null ? ['scope' => 'contract', 'scope_id' => $contract] : null;
    }

    /**
     * Who works as which job role from when to when, the latest first (BL-038).
     *
     * @return list<array{id: string, user: string, role: string, valid_from: string, valid_to: string|null}>
     */
    private function assignments(): array
    {
        $rows = UserJobRole::query()->orderByDesc('valid_from')->orderBy('id')->limit(200)->get();
        $users = User::query()->whereIn('id', $rows->pluck('user_id')->unique()->values())->pluck('name', 'id');
        $roles = JobRole::query()->whereIn('id', $rows->pluck('job_role_id')->unique()->values())->pluck('name', 'id');

        $name = fn (mixed $value): string => is_string($value) ? $value : '';

        return array_values($rows->map(fn (UserJobRole $r): array => [
            'id' => $r->id, 'user' => $name($users->get($r->user_id)), 'role' => $name($roles->get($r->job_role_id)),
            'valid_from' => $r->valid_from->toDateString(), 'valid_to' => $r->valid_to?->toDateString(),
        ])->all());
    }

    /**
     * Who works in which job in which project (BL-113).
     *
     * @return list<array{id: string, project: string, user: string, role: string, priced: bool}>
     */
    private function projectRoles(ProjectDirectory $projects, string $today): array
    {
        $rows = ProjectJobRole::query()->whereNull('removed_at')->orderByDesc('id')->limit(500)->get();
        $own = RateRule::query()->where('kind', 'sales')->whereDate('valid_from', '<=', $today)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))
            ->whereIn('scope', ['contract', 'project', 'company', 'user', 'job_role', 'tenant'])->get();
        $projectIds = Lists::strings($rows->pluck('project_id')->unique()->values());
        $inProjects = $projects->projects($projectIds);
        $outline = $projects->outline($projectIds);
        $users = User::query()->whereIn('id', $rows->pluck('user_id')->unique()->values())->pluck('name', 'id');
        $roles = JobRole::query()->whereIn('id', $rows->pluck('job_role_id')->unique()->values())->pluck('name', 'id');
        // The order of the resolver (Rates::resolveOn): a rate for this job counts, a general one before it hides it.
        $priced = function (ProjectJobRole $r) use ($own, $inProjects, $outline): bool {
            // A rate of one of the project's contracts prices the packages linked to it (S-1719).
            $contracts = array_column($outline[$r->project_id]['contracts'] ?? [], 'id');
            if ($own->contains(fn (RateRule $rule): bool => $rule->scope === 'contract' && in_array($rule->scope_id, $contracts, true) && $rule->job_role_id === $r->job_role_id)) {
                return true;
            }
            $levels = ['project' => $r->project_id, 'company' => $inProjects[$r->project_id]['company_id'] ?? null, 'user' => $r->user_id, 'job_role' => $r->job_role_id, 'tenant' => null];
            foreach ($levels as $scope => $id) {
                $level = $own->filter(fn (RateRule $rule): bool => $rule->scope === $scope && $rule->scope_id === $id);
                if ($level->contains(fn (RateRule $rule): bool => $rule->job_role_id === $r->job_role_id)) {
                    return true;
                }
                if ($level->contains(fn (RateRule $rule): bool => $rule->job_role_id === null)) {
                    return $scope === 'job_role';
                }
            }

            return false;
        };
        $name = fn (mixed $value): string => is_string($value) ? $value : '';

        return array_values($rows->map(fn (ProjectJobRole $r): array => [
            'id' => $r->id, 'project' => $inProjects[$r->project_id]['name'] ?? '', 'user' => $name($users->get($r->user_id)), 'role' => $name($roles->get($r->job_role_id)),
            'priced' => $priced($r),
        ])->sortBy(['project', 'user', 'id'])->all());
    }

    public function store(Request $request, Rates $rates, CompanyDirectory $companies, ProjectDirectory $projects): RedirectResponse
    {
        self::addRule($request, $rates, $companies, $projects, $this->currentUser($request));

        return to_route('rates.index');
    }

    /** Shared by the web route and the API. */
    public static function addRule(Request $request, Rates $rates, CompanyDirectory $companies, ProjectDirectory $projects, User $actor): RateRule
    {
        $request->validate([
            'kind' => ['sometimes', Rule::in(['sales', 'cost'])],
            'scope' => ['required', Rule::in(self::OFFERED)],
            'scope_id' => ['nullable', 'required_unless:scope,tenant', 'ulid'],
            'job_role_id' => ['nullable', 'ulid', 'prohibited_unless:scope,'.self::WITH_ROLE],
            'rate' => ['required', 'string', 'regex:/^\d{1,10}([.,]\d{1,4})?\z/'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}\z/', fn (string $attribute, mixed $value, callable $fail) => is_string($value) && Amount::isCurrency($value) ?: $fail(__('rates:errors.currency')), Rule::in(self::currencies())],
            // A day no database takes would end in a server error.
            'valid_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before:2100-01-01'],
        ]);
        $kind = $request->string('kind', 'sales')->toString();
        abort_if($kind === 'cost' && ! $actor->can('rates.view_cost'), 403);
        if ($kind === 'sales') {
            self::mustBePositive($request->string('rate')->toString());
        }
        $scope = $request->string('scope')->toString();
        $id = $scope === 'tenant' ? null : $request->string('scope_id')->lower()->toString();
        $known = match ($scope) {
            'tenant' => true,
            'user' => User::query()->whereKey($id)->exists(),
            'job_role' => JobRole::query()->whereKey($id)->whereNull('retired_at')->exists(),
            'company' => $companies->names([(string) $id]) !== [],
            'contract' => $projects->contract((string) $id) !== null,
            default => $projects->projects([(string) $id]) !== [],
        };
        if (! $known) {
            throw ValidationException::withMessages(['scope_id' => __('rates:errors.scope')]);
        }
        // A rate of a project, client or contract can hold for one job role only (BL-038, S-1719).
        $role = $request->filled('job_role_id') ? $request->string('job_role_id')->lower()->toString() : null;
        if ($role !== null && ! JobRole::query()->whereKey($role)->whereNull('retired_at')->exists()) {
            throw ValidationException::withMessages(['job_role_id' => __('rates:errors.scope')]);
        }

        return $rates->add($scope, $id, str_replace(',', '.', $request->string('rate')->toString()), $request->string('currency')->toString(), $request->string('valid_from')->toString(), $actor, $kind, $role);
    }

    /** Work that costs the customer nothing is marked as not billable; a sales rate of 0 is a slip (S-1831). */
    private static function mustBePositive(string $rate): void
    {
        if (BigDecimal::of(str_replace(',', '.', $rate))->isZero()) {
            throw ValidationException::withMessages(['rate' => __('rates:errors.sales_zero')]);
        }
    }

    /** "consultant" beside "Consultant" would split the rates of one role (S-1831). */
    private static function mustDiffer(string $name, ?string $than = null): void
    {
        $plain = fn (string $value): string => mb_strtolower((string) preg_replace('/\s+/u', ' ', trim($value)));
        foreach (JobRole::query()->when($than !== null, fn ($q) => $q->whereKeyNot($than))->get(['id', 'name']) as $role) {
            if ($plain($role->name) === $plain($name)) {
                throw ValidationException::withMessages(['name' => __('rates:errors.role_similar', ['name' => $role->name])]);
            }
        }
    }

    public function jobRole(Request $request, TenantContext $tenant, AuditLog $audit): RedirectResponse
    {
        self::addJobRole($request, $tenant, $audit, $this->currentUser($request));

        return back();
    }

    /** Shared by the web route and the API. */
    public static function addJobRole(Request $request, TenantContext $tenant, AuditLog $audit, User $actor): JobRole
    {
        $request->validate(['name' => ['required', 'string', 'max:120']]);
        self::mustDiffer($request->string('name')->toString());
        // After it: some databases take "a" and "A" for the same, and this message does not name the role there is.
        $request->validate(['name' => [Rule::unique('job_roles', 'name')->where('tenant_id', $tenant->id())]]);
        // The role and its audit entry: both or neither.
        $role = DB::transaction(function () use ($request, $audit, $actor): JobRole {
            $role = JobRole::query()->create(['name' => $request->string('name')->toString()]);
            $audit->record('rates.job_role.added', $role, [], $actor);

            return $role;
        });

        return $role;
    }

    /** Rename a role or retire it (S-1721). Shared by the web route and the API; the role is looked up before anything is checked. */
    public static function changeJobRole(Request $request, string $id, TenantContext $tenant, AuditLog $audit, User $actor): JobRole
    {
        $found = JobRole::query()->findOrFail(strtolower($id));
        $request->validate(['name' => ['required', 'string', 'max:120'], 'retired' => ['sometimes', 'boolean']]);
        // Two that were alike before can still be retired under the name they have.
        if ($request->string('name')->toString() !== $found->name) {
            self::mustDiffer($request->string('name')->toString(), $found->id);
        }
        $request->validate(['name' => [Rule::unique('job_roles', 'name')->where('tenant_id', $tenant->id())->ignore($found->id)]]);

        return DB::transaction(function () use ($request, $found, $audit, $actor): JobRole {
            $role = JobRole::query()->whereKey($found->id)->lockForUpdate()->firstOrFail();
            $name = $request->string('name')->toString();
            if ($role->name !== $name) {
                $audit->record('rates.job_role.updated', $role, ['from' => $role->name, 'to' => $name], $actor);
                $role->name = $name;
            }
            if ($request->has('retired') && $request->boolean('retired') !== ($role->retired_at !== null)) {
                $role->retired_at = $request->boolean('retired') ? now() : null;
                $audit->record($request->boolean('retired') ? 'rates.job_role.retired' : 'rates.job_role.restored', $role, [], $actor);
            }
            $role->save();

            return $role;
        });
    }

    public function updateJobRole(Request $request, string $role, TenantContext $tenant, AuditLog $audit): RedirectResponse
    {
        self::changeJobRole($request, $role, $tenant, $audit, $this->currentUser($request));

        return back();
    }

    /** A retired role gives nothing new (S-1721); what it already gave stays. */
    private static function mustBeActive(JobRole $role): void
    {
        if ($role->retired_at !== null) {
            throw ValidationException::withMessages(['job_role_id' => __('rates:errors.role_retired')]);
        }
    }

    /** From a day on somebody works as; the role before ends the day before. */
    public function assign(Request $request, AuditLog $audit): RedirectResponse
    {
        self::assignRole($request, $audit, $this->currentUser($request));

        return back();
    }

    /** Shared by the page and the API. */
    public static function assignRole(Request $request, AuditLog $audit, User $actor): UserJobRole
    {
        $request->validate(['user_id' => ['required', 'ulid'], 'job_role_id' => ['required', 'ulid'], 'valid_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before:2100-01-01']]);
        $user = User::query()->whereNotIn('user_type', ['portal', 'service'])->findOrFail($request->string('user_id')->lower()->toString());
        $role = JobRole::query()->findOrFail($request->string('job_role_id')->lower()->toString());
        self::mustBeActive($role);
        $from = $request->string('valid_from')->toString();

        return DB::transaction(function () use ($user, $role, $from, $audit, $actor): UserJobRole {
            User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            // Read again under a lock: a retire at the same moment must not slip a new assignment through.
            self::mustBeActive(JobRole::query()->whereKey($role->id)->lockForUpdate()->firstOrFail());
            if (UserJobRole::query()->where('user_id', $user->id)->whereDate('valid_from', '>=', $from)->exists()) {
                throw ValidationException::withMessages(['valid_from' => __('rates:errors.later_role')]);
            }
            // Also one that would end later: otherwise it counts again when the new one ends.
            UserJobRole::query()->where('user_id', $user->id)->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', $from))->update(['valid_to' => CarbonImmutable::parse($from, 'UTC')->subDay()->toDateString()]);
            $row = UserJobRole::query()->create(['user_id' => $user->id, 'job_role_id' => $role->id, 'valid_from' => $from]);
            $audit->record('rates.job_role.assigned', $row, ['user' => $user->id, 'role' => $role->id, 'from' => $from], $actor);

            return $row;
        });
    }

    /** A job of a person in one project; its rates are those of the job role (BL-113). */
    public function projectRole(Request $request, ProjectDirectory $projects, AuditLog $audit): RedirectResponse
    {
        self::addProjectRole($request, $projects, $audit, $this->currentUser($request));

        return back();
    }

    public function removeProjectRole(Request $request, string $assignment, AuditLog $audit): RedirectResponse
    {
        self::dropProjectRole($assignment, $audit, $this->currentUser($request));

        return back();
    }

    /** Shared by the web route and the API. */
    public static function addProjectRole(Request $request, ProjectDirectory $projects, AuditLog $audit, User $actor): ProjectJobRole
    {
        $request->validate(['project_id' => ['required', 'ulid'], 'user_id' => ['required', 'ulid'], 'job_role_id' => ['required', 'ulid']]);
        $project = $request->string('project_id')->lower()->toString();
        abort_unless(isset($projects->projects([$project])[$project]), 404);
        $user = User::query()->whereNotIn('user_type', ['portal', 'service'])->findOrFail($request->string('user_id')->lower()->toString());
        $role = JobRole::query()->findOrFail($request->string('job_role_id')->lower()->toString());
        self::mustBeActive($role);

        // The change and its audit entry: both or neither.
        return DB::transaction(function () use ($project, $user, $role, $audit, $actor): ProjectJobRole {
            // The person first, then the role: the order deleting a role takes them, so the two never block each other.
            User::query()->whereKey($user->id)->lockForUpdate()->first(['id', 'tenant_id']);
            self::mustBeActive(JobRole::query()->whereKey($role->id)->lockForUpdate()->firstOrFail());
            $row = ProjectJobRole::query()->firstOrCreate(['project_id' => $project, 'user_id' => $user->id, 'job_role_id' => $role->id]);
            if ($row->wasRecentlyCreated || $row->removed_at !== null) {
                $row->update(['removed_at' => null]);
                $audit->record('rates.project_role.added', $row, ['user' => $user->id, 'role' => $role->id, 'project' => $project], $actor);
                event(new BookingRoleGiven($user->id, $project));
            }

            return $row;
        });
    }

    /** Booked time keeps the job it was booked in. Shared by the web route and the API. */
    public static function dropProjectRole(string $assignment, AuditLog $audit, User $actor): ProjectJobRole
    {
        return DB::transaction(function () use ($assignment, $audit, $actor): ProjectJobRole {
            $row = ProjectJobRole::query()->whereNull('removed_at')->lockForUpdate()->findOrFail(strtolower($assignment));
            $row->update(['removed_at' => now()]);
            $audit->record('rates.project_role.removed', $row, ['user' => $row->user_id, 'role' => $row->job_role_id, 'project' => $row->project_id], $actor);

            return $row;
        });
    }

    /** A job role ends on a day (BL-038). */
    public function endRole(Request $request, string $assignment, Rates $rates): RedirectResponse
    {
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d', 'before:2100-01-01']]);
        $rates->endJobRole(UserJobRole::query()->findOrFail(strtolower($assignment)), $request->string('valid_to')->toString(), $this->currentUser($request));

        return back();
    }

    /** The sales rate of one entry before its approval (BL-038). */
    public function entryRate(Request $request, string $entry, Rates $rates): RedirectResponse
    {
        self::setEntryRate($request, $entry, $rates, $this->currentUser($request));

        return back();
    }

    /** Shared by the web route and the API. */
    public static function setEntryRate(Request $request, string $entry, Rates $rates, User $actor): void
    {
        $request->validate([
            'rate' => ['required', 'string', 'regex:/^\d{1,10}([.,]\d{1,4})?\z/'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}\z/', fn (string $attribute, mixed $value, callable $fail) => is_string($value) && Amount::isCurrency($value) ?: $fail(__('rates:errors.currency')), Rule::in(self::currencies())],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);
        self::mustBePositive($request->string('rate')->toString());
        $rates->setEntryRate(strtolower($entry), str_replace(',', '.', $request->string('rate')->toString()), $request->string('currency')->toString(), $request->string('reason')->toString(), $actor);
    }

    /** Give a value to approved time of the period that has none, by the rates of its days. */
    public function valueMissing(Request $request, ProjectDirectory $projects, ApprovedTime $time, TimeValues $values): RedirectResponse
    {
        self::value($request, $projects, $time, $values, $this->currentUser($request));

        return to_route('rates.margin', ['from' => $request->string('from')->toString(), 'to' => $request->string('to')->toString()]);
    }

    /** Shared by the web route and the API: how many entries got a value. */
    public static function value(Request $request, ProjectDirectory $projects, ApprovedTime $time, TimeValues $values, User $user): int
    {
        $request->validate(['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']]);
        $valued = 0;
        foreach ($projects->all() as $project) {
            $valued += $values->valueMissing($time->between($project['id'], $request->string('from')->toString(), $request->string('to')->toString()), $user);
        }

        return $valued;
    }

    public function margin(Request $request, Margins $margins, TenantContext $tenant): Response
    {
        $start = CarbonImmutable::parse(now($tenant->current()->timezone)->startOfMonth()->subMonth()->toDateString(), 'UTC');
        $date = fn (string $key, string $default): string => is_string($v = $request->query($key)) && preg_match('/^20\d{2}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])\z/', $v) === 1 && CarbonImmutable::parse($v, 'UTC')->toDateString() === $v ? $v : $default;
        $from = $date('from', $start->toDateString());
        $to = $date('to', $start->endOfMonth()->toDateString());

        // Time not approved yet takes a rate of its own only with its own permission and the right to see sales rates (BL-038).
        $override = $this->currentUser($request)->can('rates.override_entry') && $this->currentUser($request)->can('rates.view_sales');

        return Inertia::render('Rates::Margin', [
            'from' => $from, 'to' => $to, 'rows' => $margins->between($from, $to), 'entries' => $margins->entries($from, $to), 'can' => $this->currentUser($request)->can('rates.manage'),
            'open' => $override ? $margins->open($from, $to) : [], 'canOverride' => $override,
        ]);
    }

    public function exchange(Request $request, TenantContext $tenant, AuditLog $audit): RedirectResponse
    {
        self::addExchange($request, $tenant, $audit, $this->currentUser($request));

        return to_route('rates.index');
    }

    /** A stored exchange rate of a day; BAM and EUR are fixed by law and not editable. Shared by the web route and the API. */
    public static function addExchange(Request $request, TenantContext $tenant, AuditLog $audit, User $actor): ExchangeRate
    {
        $currency = ['required', 'string', 'regex:/^[A-Z]{3}\z/', fn (string $attribute, mixed $value, callable $fail) => is_string($value) && Amount::isCurrency($value) ?: $fail(__('rates:errors.currency')), Rule::in(self::currencies())];
        $request->validate([
            'from_currency' => $currency, 'to_currency' => [...$currency, 'different:from_currency'],
            'rate' => ['required', 'string', 'regex:/^\d{1,9}([.,]\d{1,10})?\z/'],
            'rate_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:1970-01-01', 'before_or_equal:'.now($tenant->current()->timezone)->toDateString()],
        ]);
        $pair = [$request->string('from_currency')->toString(), $request->string('to_currency')->toString()];
        $rate = str_replace(',', '.', $request->string('rate')->toString());
        $date = $request->string('rate_date')->toString();
        if (array_diff($pair, ['EUR', 'BAM']) === []) {
            throw ValidationException::withMessages(['rate' => __('rates:errors.fixed')]);
        }
        // Above 0 and at most 1000000, which every pair of ISO 4217 currencies stays within.
        if (! BigDecimal::of($rate)->isPositive() || BigDecimal::of($rate)->isGreaterThan(1_000_000)) {
            throw ValidationException::withMessages(['rate' => __('rates:errors.exchange')]);
        }

        // A typing error can be replaced; values already frozen stay as they are.
        return DB::transaction(function () use ($pair, $rate, $date, $actor, $audit): ExchangeRate {
            $old = ExchangeRate::query()->where('from_currency', $pair[0])->where('to_currency', $pair[1])->whereDate('rate_date', $date)->lockForUpdate()->first();
            ExchangeRate::query()->whereKey($old?->id)->delete();
            $row = ExchangeRate::query()->create(['from_currency' => $pair[0], 'to_currency' => $pair[1], 'rate' => $rate, 'rate_date' => $date, 'created_by' => $actor->id]);
            $audit->record('rates.exchange.added', $row, ['pair' => implode('/', $pair), 'rate' => $rate, 'replaces' => $old?->rate, 'date' => $date], $actor);

            return $row;
        });
    }

    /**
     * The offered currencies plus those already in use: the base currency and the
     * currencies of the projects, in which rates and values are kept.
     *
     * @return list<string>
     */
    private static function currencies(): array
    {
        return Currencies::allowed(app(TenantContext::class)->current()->base_currency, ...array_column(app(ProjectDirectory::class)->all(), 'currency'));
    }

    public function end(Request $request, string $rule, Rates $rates): RedirectResponse
    {
        self::endRule($request, $rule, $rates, $this->currentUser($request));

        return to_route('rates.index');
    }

    /** Shared by the web route and the API. */
    public static function endRule(Request $request, string $rule, Rates $rates, User $actor): RateRule
    {
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d', 'before:2100-01-01']]);
        $model = RateRule::query()->findOrFail(strtolower($rule));
        abort_if($model->kind === 'cost' && ! $actor->can('rates.view_cost'), 404);
        $rates->end($model, $request->string('valid_to')->toString(), $actor);

        return $model;
    }

    /**
     * The contracts of the active projects, each named with its project.
     *
     * @return list<array{value: string, text: string}>
     */
    private static function contracts(ProjectDirectory $projects): array
    {
        $active = $projects->active();
        $outline = $projects->outline(array_column($active, 'id'));
        $choices = [];
        foreach ($active as $project) {
            foreach ($outline[$project['id']]['contracts'] ?? [] as $contract) {
                $choices[] = ['value' => $contract['id'], 'text' => $contract['number'].' · '.$project['name']];
            }
        }

        return $choices;
    }
}
