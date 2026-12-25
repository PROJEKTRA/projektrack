<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Ai\Http;

use App\Ai\UseCase;
use App\Ai\UseCases;
use App\Api\ApiOperation;
use App\Audit\AuditLog;
use App\Domain\Money\Amount;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Ai\Domain\AiGateway;
use Modules\Ai\Domain\AiRequest;
use Modules\Ai\Domain\AiSetting;
use Modules\Ai\Domain\ModelClient;
use Modules\Ai\Domain\Provider;
use Modules\Ai\Domain\UseCaseSetting;

/**
 * Admin > AI: switch, providers, what they are used for, and the usage.
 *
 * @phpstan-type Sum array{use_case: string, model: string, person: string, requests: int, tokens: int, cost_minor: int, rule: bool}
 */
class AiController extends Controller
{
    public function index(Request $request, UseCases $cases, TenantContext $tenant): Response
    {
        $settings = AiSetting::current();
        $currency = $tenant->current()->base_currency;
        $kept = UseCaseSetting::query()->get()->keyBy('use_case');
        $month = self::month($request, $tenant);

        return Inertia::render('Ai::Ai', [
            'settings' => [
                ...$settings->only(['enabled', 'redact', 'day_requests', 'user_day_requests']), 'month_cost' => self::amount($settings->month_cost, $currency), 'user_month_cost' => self::amount($settings->user_month_cost, $currency),
                'accepted_at' => $settings->accepted_at?->toIso8601String(), 'accepted_by' => $settings->accepted_by === null ? null : User::query()->find($settings->accepted_by)?->name,
            ],
            'providers' => Provider::query()->orderBy('name')->get()->map(fn (Provider $p): array => [
                ...$p->only(['id', 'name', 'kind', 'url', 'model', 'key_print']), 'input_price' => self::amount($p->input_price, $currency), 'output_price' => self::amount($p->output_price, $currency),
            ])->all(),
            'uses' => array_map(fn (UseCase $c): array => [
                'key' => $c->key, 'label' => $c->label(), 'risk' => $c->risk, 'required' => $c->required, 'optional' => $c->optional,
                'enabled' => $kept->get($c->key)->enabled ?? false, 'provider_id' => $kept->get($c->key)->provider_id ?? '', 'categories' => $kept->get($c->key)->categories ?? [], 'day_requests' => $kept->get($c->key)?->day_requests, 'month_cost' => self::amount($kept->get($c->key)?->month_cost, $currency),
            ], $cases->all()),
            'currency' => $currency,
            'month' => $month,
            'spent' => self::minor((int) self::within($month, $tenant)->sum('cost_micro')),
            'usage' => self::sums($month, $tenant),
            'latest' => AiRequest::query()->orderByDesc('created_at')->orderByDesc('id')->limit(30)->get()->map(fn (AiRequest $r): array => [
                ...$r->only(['id', 'use_case', 'provider', 'model', 'categories', 'status', 'accepted']), 'rule' => $r->rule_id !== null, 'at' => $r->created_at->toIso8601String(),
                'person' => User::query()->find($r->user_id)->name ?? '',
            ])->all(),
        ]);
    }

    public function update(Request $request, AuditLog $audit, TenantContext $tenant): RedirectResponse
    {
        $user = $this->currentUser($request);
        $settings = AiSetting::current();
        $request->validate([
            'enabled' => ['required', 'boolean'], 'redact' => ['required', 'boolean'], 'month_cost' => ['nullable', 'string', 'regex:'.Amount::pattern($tenant->current()->base_currency)], 'user_month_cost' => ['nullable', 'string', 'regex:'.Amount::pattern($tenant->current()->base_currency)],
            'day_requests' => ['nullable', 'integer', 'min:1', 'max:100000'], 'user_day_requests' => ['nullable', 'integer', 'min:1', 'max:100000'],
            // Switching on sends data to somebody else: said every time, not once and forgotten.
            'confirmed' => [Rule::requiredIf($request->boolean('enabled') && ! $settings->enabled), 'nullable', ...($request->boolean('enabled') && ! $settings->enabled ? ['accepted'] : [])],
        ], ['confirmed.*' => __('ai:errors.confirm')]);
        if ($request->boolean('enabled') && ! $settings->enabled) {
            $settings->fill(['accepted_by' => $user->id, 'accepted_at' => now()]);
        }
        $settings->fill([
            'enabled' => $request->boolean('enabled'), 'redact' => $request->boolean('redact'), 'month_cost' => self::cents($request, 'month_cost', $tenant), 'user_month_cost' => self::cents($request, 'user_month_cost', $tenant),
            'day_requests' => $request->filled('day_requests') ? $request->integer('day_requests') : null, 'user_day_requests' => $request->filled('user_day_requests') ? $request->integer('user_day_requests') : null,
        ]);
        $changes = $settings->getDirty();
        $settings->save();
        $audit->record('ai.settings_changed', $settings, ['changes' => $changes], $user);

        return $this->saved();
    }

    public function store(Request $request, AuditLog $audit, TenantContext $tenant): RedirectResponse
    {
        $provider = Provider::query()->create(self::provider($request, $tenant, null));
        $audit->record('ai.provider_added', $provider, $provider->only(['name', 'kind', 'url', 'model', 'key_print']), $this->currentUser($request));

        return $this->saved();
    }

    public function change(Request $request, string $provider, AuditLog $audit, TenantContext $tenant): RedirectResponse
    {
        $found = Provider::query()->findOrFail($provider);
        $found->update(self::provider($request, $tenant, $found));
        $audit->record('ai.provider_changed', $found, $found->only(['name', 'kind', 'url', 'model', 'key_print']), $this->currentUser($request));

        return $this->saved();
    }

    public function destroy(Request $request, string $provider, AuditLog $audit): RedirectResponse
    {
        $found = Provider::query()->findOrFail($provider);
        DB::transaction(function () use ($found): void {
            UseCaseSetting::query()->where('provider_id', $found->id)->update(['provider_id' => null, 'enabled' => false]);
            $found->delete();
        });
        $audit->record('ai.provider_deleted', $found, $found->only(['name']), $this->currentUser($request));

        return to_route('ai.index');
    }

    public function try(Request $request, string $provider, AiGateway $gateway): RedirectResponse
    {
        $gateway->try(Provider::query()->findOrFail($provider), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('ai:toast.answered')]);

        return to_route('ai.index');
    }

    public function use(Request $request, string $use, UseCases $cases, AuditLog $audit, TenantContext $tenant): RedirectResponse
    {
        $case = $cases->find($use) ?? abort(404);
        $on = $request->boolean('enabled');
        $request->validate([
            'enabled' => ['required', 'boolean'], 'provider_id' => ['nullable', Rule::requiredIf($on), Rule::in(Provider::query()->pluck('id')->all())],
            'categories' => ['present', 'array'], 'categories.*' => [Rule::in([...$case->required, ...$case->optional])], 'day_requests' => ['nullable', 'integer', 'min:1', 'max:100000'], 'month_cost' => ['nullable', 'string', 'regex:'.Amount::pattern($tenant->current()->base_currency)],
        ]);
        $categories = array_values(array_unique(Lists::strings($request->array('categories'))));
        if ($on && array_diff($case->required, $categories) !== []) {
            throw ValidationException::withMessages(['categories' => __('ai:errors.required')]);
        }
        $setting = UseCaseSetting::query()->updateOrCreate(['use_case' => $case->key], [
            'enabled' => $on, 'provider_id' => $request->filled('provider_id') ? $request->string('provider_id')->toString() : null, 'categories' => $categories, 'day_requests' => $request->filled('day_requests') ? $request->integer('day_requests') : null, 'month_cost' => self::cents($request, 'month_cost', $tenant),
        ]);
        $audit->record('ai.use_changed', $setting, $setting->only(['use_case', 'enabled', 'provider_id', 'categories', 'day_requests', 'month_cost']), $this->currentUser($request));

        return $this->saved();
    }

    #[ApiOperation(summary: 'Calls to AI models in a month ("month" as YYYY-MM, the running one by default) by use, model and person, those of rules apart (they do not count for the limit of the person), with their cost in the base currency', scope: 'ai:read', permission: 'ai.settings.manage', response: ['currency' => 'string', 'month' => 'string', 'data' => [['use_case' => 'string', 'model' => 'string', 'person' => 'string', 'requests' => 'integer', 'tokens' => 'integer', 'cost_minor' => 'integer', 'rule' => 'boolean']]], tag: 'ai')]
    public function usage(Request $request, TenantContext $tenant): JsonResponse
    {
        $month = self::month($request, $tenant);

        return response()->json(['currency' => $tenant->current()->base_currency, 'month' => $month, 'data' => self::sums($month, $tenant)]);
    }

    /** @return array<string, mixed> */
    private static function provider(Request $request, TenantContext $tenant, ?Provider $old): array
    {
        $request->validate([
            'name' => ['required', 'string', 'max:120'], 'kind' => ['required', Rule::in(Provider::KINDS)], 'model' => ['required', 'string', 'max:120'], 'api_key' => ['nullable', 'string', 'max:500'],
            'url' => ['required', 'string', 'max:500', fn (string $a, mixed $v, \Closure $fail) => is_string($v) && ModelClient::allows($v) ? null : $fail(__('ai:errors.url'))],
            'input_price' => ['nullable', 'string', 'regex:'.Amount::pattern($tenant->current()->base_currency)], 'output_price' => ['nullable', 'string', 'regex:'.Amount::pattern($tenant->current()->base_currency)],
        ]);
        $url = $request->string('url')->toString();
        $key = $request->string('api_key')->toString();
        // A kept key never follows to another server.
        if ($key === '' && $old?->api_key !== null && parse_url($url, PHP_URL_HOST) !== parse_url($old->url, PHP_URL_HOST)) {
            throw ValidationException::withMessages(['api_key' => __('ai:errors.key_again')]);
        }

        return [
            'name' => $request->string('name')->toString(), 'kind' => $request->string('kind')->toString(), 'url' => $url, 'model' => $request->string('model')->toString(),
            'input_price' => self::cents($request, 'input_price', $tenant) ?? 0, 'output_price' => self::cents($request, 'output_price', $tenant) ?? 0,
            ...($key === '' ? [] : ['api_key' => $key, 'key_print' => substr(hash('sha256', $key), 0, 8)]),
        ];
    }

    private static function cents(Request $request, string $field, TenantContext $tenant): ?int
    {
        return $request->filled($field) ? Money::of(str_replace(',', '.', $request->string($field)->toString()), $tenant->current()->base_currency, roundingMode: RoundingMode::HalfUp)->getMinorAmount()->toInt() : null;
    }

    private static function amount(?int $minor, string $currency): string
    {
        return $minor === null ? '' : (string) Money::ofMinor($minor, $currency)->getAmount();
    }

    /** A started minor unit counts in full: a limit is never shown as less used than it is. */
    private static function minor(int $micro): int
    {
        return intdiv($micro + 999_999, 1_000_000);
    }

    private static function month(Request $request, TenantContext $tenant): string
    {
        $month = $request->string('month')->toString();

        return preg_match('/^20\d{2}-(0[1-9]|1[0-2])\z/', $month) === 1 ? $month : now($tenant->current()->timezone)->format('Y-m');
    }

    /** @return Builder<AiRequest> the calls of a month in the time zone of the company */
    private static function within(string $month, TenantContext $tenant): Builder
    {
        $from = CarbonImmutable::parse("{$month}-01", $tenant->current()->timezone);

        return AiRequest::query()->where('created_at', '>=', $from->utc())->where('created_at', '<', $from->addMonth()->utc());
    }

    /** @return list<Sum> */
    private static function sums(string $month, TenantContext $tenant): array
    {
        $names = User::query()->pluck('name', 'id');

        return array_values(self::within($month, $tenant)
            ->selectRaw('use_case, model, user_id, case when rule_id is null then 0 else 1 end as by_rule, count(*) as requests, sum(tokens_in) + sum(tokens_out) as tokens, sum(cost_micro) as cost')
            ->groupBy('use_case', 'model', 'user_id')->groupByRaw('case when rule_id is null then 0 else 1 end')->orderBy('use_case')->orderBy('model')->orderBy('user_id')->orderBy('by_rule')->toBase()->get()
            ->map(fn (\stdClass $r): array => self::sum((array) $r, $names->all()))->all());
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  array<array-key, mixed>  $names
     * @return Sum
     */
    private static function sum(array $row, array $names): array
    {
        $text = fn (string $key): string => is_scalar($row[$key] ?? null) ? (string) $row[$key] : '';
        $name = $names[$text('user_id')] ?? '';

        return ['use_case' => $text('use_case'), 'model' => $text('model'), 'person' => is_string($name) ? $name : '', 'requests' => (int) $text('requests'), 'tokens' => (int) $text('tokens'), 'cost_minor' => self::minor((int) $text('cost')), 'rule' => $text('by_rule') === '1'];
    }

    private function saved(): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('ai:toast.saved')]);

        return to_route('ai.index');
    }
}
