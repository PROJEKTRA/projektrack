<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Rates\Http;

use App\Domain\Money\Amount;
use App\Http\Controllers\Controller;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Domain\SurchargeRule;
use Modules\Rates\Domain\Surcharges;

/**
 * @phpstan-import-type SurchargeData from Surcharges
 */
class SurchargeController extends Controller
{
    public function index(CompanyDirectory $companies, ProjectDirectory $projects, TenantContext $tenant): Response
    {
        $active = $projects->active();
        $packages = [];
        foreach ($projects->outline(array_column($active, 'id')) as $id => $outline) {
            $number = array_column($active, 'number', 'id')[$id] ?? '';
            foreach ($outline['packages'] as $p) {
                $packages[] = ['value' => $p['id'], 'text' => "{$number}: {$p['code']} {$p['name']}"];
            }
        }

        return Inertia::render('Rates::Surcharges', [
            'rules' => self::rows($companies, $projects),
            'kinds' => [...SurchargeRule::BY_DAY, ...SurchargeRule::BY_PACKAGE],
            'byPackage' => SurchargeRule::BY_PACKAGE,
            'scopes' => array_reverse(SurchargeRule::SCOPES),
            'choices' => [
                'company' => array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $c['name']], $companies->choices()),
                'project' => array_map(fn (array $p): array => ['value' => $p['id'], 'text' => "{$p['number']} {$p['name']}"], $active),
                'work_package' => $packages,
            ],
            'currency' => $tenant->current()->base_currency,
            'today' => now($tenant->current()->timezone)->toDateString(),
        ]);
    }

    public function store(Request $request, Surcharges $surcharges): RedirectResponse
    {
        $surcharges->add(self::input($request), $this->currentUser($request));

        return to_route('rates.surcharges.index');
    }

    public function end(Request $request, string $surcharge, Surcharges $surcharges): RedirectResponse
    {
        $request->validate(['valid_to' => ['required', 'date_format:Y-m-d']]);
        $surcharges->end(SurchargeRule::query()->findOrFail($surcharge), $request->string('valid_to')->toString(), $this->currentUser($request));

        return to_route('rates.surcharges.index');
    }

    /** @return list<array<string, mixed>> shared with the API */
    public static function rows(CompanyDirectory $companies, ProjectDirectory $projects): array
    {
        $rules = SurchargeRule::query()->orderBy('kind')->orderBy('scope')->orderByDesc('valid_from')->get();
        $ids = fn (string $scope): array => array_values($rules->where('scope', $scope)->map(fn (SurchargeRule $r): string => (string) $r->scope_id)->unique()->all());
        $names = [
            ...$companies->names($ids('company')),
            ...array_map(fn (array $p): string => "{$p['number']} {$p['name']}", $projects->projects($ids('project'))),
            ...array_map(fn (array $p): string => "{$p['project']}: {$p['code']} {$p['name']}", $projects->workPackages($ids('work_package'))),
        ];

        return array_values($rules->map(fn (SurchargeRule $r): array => [
            ...$r->only(['id', 'kind', 'scope', 'scope_id', 'mode', 'value', 'currency']), 'name' => $names[$r->scope_id ?? ''] ?? '',
            'valid_from' => $r->valid_from->toDateString(), 'valid_to' => $r->valid_to?->toDateString(),
        ])->all());
    }

    /** @return SurchargeData shared with the API */
    public static function input(Request $request): array
    {
        /** @var array{kind: string, scope: string, scope_id?: string|null, mode: string, value: string, currency?: string|null, valid_from: string} $data */
        $data = Validator::make($request->all(), [
            'kind' => ['required', Rule::in([...SurchargeRule::BY_DAY, ...SurchargeRule::BY_PACKAGE])],
            'scope' => ['required', Rule::in(SurchargeRule::SCOPES)],
            'scope_id' => ['nullable', 'required_unless:scope,tenant', 'ulid'],
            'mode' => ['required', Rule::in(['percent', 'amount'])],
            'value' => ['required', 'string', 'regex:/^\d{1,6}([.,]\d{1,4})?\z/'],
            'currency' => ['nullable', 'required_if:mode,amount', 'string', fn (string $attribute, mixed $value, callable $fail) => is_string($value) && preg_match('/^[A-Z]{3}\z/', $value) === 1 && Amount::isCurrency($value) ?: $fail(__('rates:errors.currency'))],
            'valid_from' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
        ])->validate();
        $id = $data['scope'] === 'tenant' ? null : strtolower((string) ($data['scope_id'] ?? ''));
        // A time entry has no clock time, so a work package stands for night and on-call work.
        if (in_array($data['kind'], SurchargeRule::BY_PACKAGE, true) && $data['scope'] !== 'work_package') {
            throw ValidationException::withMessages(['scope' => __('rates:errors.surcharge_package')]);
        }
        $value = str_replace(',', '.', $data['value']);
        if ($data['mode'] === 'percent' && BigDecimal::of($value)->isGreaterThan(1000)) {
            throw ValidationException::withMessages(['value' => __('rates:errors.surcharge_percent')]);
        }
        $known = match ($data['scope']) {
            'tenant' => true,
            'company' => app(CompanyDirectory::class)->names([(string) $id]) !== [],
            'project' => app(ProjectDirectory::class)->projects([(string) $id]) !== [],
            default => app(ProjectDirectory::class)->workPackages([(string) $id]) !== [],
        };
        if (! $known) {
            throw ValidationException::withMessages(['scope_id' => __('rates:errors.scope')]);
        }

        return ['kind' => $data['kind'], 'scope' => $data['scope'], 'scope_id' => $id, 'mode' => $data['mode'], 'value' => $value, 'currency' => $data['mode'] === 'amount' ? $data['currency'] ?? null : null, 'valid_from' => $data['valid_from']];
    }
}
