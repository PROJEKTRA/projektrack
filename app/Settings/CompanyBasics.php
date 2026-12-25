<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Settings;

use App\Audit\AuditLog;
use App\Domain\Money\Currencies;
use App\I18n\Countries;
use App\Models\Setting;
use App\Models\User;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The first questions about a company, answered on one page (S-1787): country, currency, language and
 * time zone, and the settings a module asks for there. Country and currency stay as they are once a
 * module says that something was built on them.
 */
final class CompanyBasics
{
    /** Kept when somebody has saved the page once: the step of the setup is done. */
    private const string CHECKED = 'core.basics_checked';

    private const array COLUMNS = ['country' => 'country_code', 'currency' => 'base_currency'];

    private const array CORE = ['default_locale', 'timezone'];

    /** @var array{country: list<Closure(): bool>, currency: list<Closure(): bool>} */
    private array $locks = ['country' => [], 'currency' => []];

    /** @var list<array{component: string, name: string, note: (Closure(): ?string)|null}> */
    private array $asked = [];

    /**
     * @param  'country'|'currency'  $field
     * @param  Closure(): bool  $used  whether something was built on it
     */
    public function lock(string $field, Closure $used): void
    {
        $this->locks[$field][] = $used;
    }

    /**
     * A setting of a module that belongs to the first questions. With $note it counts from a day, sent as
     * "<name>_from"; the note says since when the present answer counts.
     *
     * @param  (Closure(): ?string)|null  $note
     */
    public function ask(string $component, string $name, ?Closure $note = null): void
    {
        $this->asked[] = ['component' => $component, 'name' => $name, 'note' => $note];
    }

    /** @return array<string, ?string> the questions that count from a day, with their note */
    public function dated(): array
    {
        return array_map(fn (Closure $note): ?string => $note(), array_filter(array_column($this->asked, 'note', 'name')));
    }

    /** @return list<SettingDefinition> of the modules that are switched on */
    public function questions(): array
    {
        $definitions = $this->settings()->definitions();

        return array_values(array_filter(array_map(
            fn (array $q): ?SettingDefinition => array_values(array_filter($definitions[$q['component']] ?? [], fn (SettingDefinition $d): bool => $d->name === $q['name']))[0] ?? null,
            $this->asked,
        )));
    }

    /** @return array<string, mixed> by the name of the field */
    public function values(): array
    {
        $tenant = app(TenantContext::class)->current();

        return ['country' => $tenant->country_code, 'currency' => $tenant->base_currency, 'default_locale' => $tenant->default_locale, 'timezone' => $tenant->timezone,
            ...array_map(fn (SettingDefinition $d): mixed => $this->settings()->get($d->key()), array_column($this->questions(), null, 'name'))];
    }

    /**
     * Why country or currency can no longer be changed, null while they can.
     *
     * @return array{country: ?string, currency: ?string}
     */
    public function locked(): array
    {
        return ['country' => $this->reason('country'), 'currency' => $this->reason('currency')];
    }

    /** Saved once, or the company already works with amounts. */
    public function checked(): bool
    {
        return Setting::query()->where('scope_type', 'tenant')->where('scope_id', '')->where('key', self::CHECKED)->exists() || $this->reason('currency') !== null;
    }

    /**
     * Change some of the answers or all of them; what is left out stays.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function change(array $input, User $actor): void
    {
        $context = app(TenantContext::class);

        DB::transaction(function () use ($context, $input, $actor): void {
            // One change at a time.
            $tenant = $context->current()->newQuery()->lockForUpdate()->findOrFail($context->id());
            $valid = Validator::make($input, [
                'country' => ['sometimes', 'required', 'string', Rule::in([...Countries::CODES, $tenant->country_code])],
                'currency' => ['sometimes', 'required', 'string', Rule::in(Currencies::allowed($tenant->base_currency))],
            ])->validate();

            $changes = [];
            foreach (self::COLUMNS as $field => $column) {
                $before = $tenant->getAttribute($column);
                if (! isset($valid[$field]) || $valid[$field] === $before) {
                    continue;
                }
                $reason = $this->reason($field);
                if ($reason !== null) {
                    throw ValidationException::withMessages([$field => $reason]);
                }
                $changes[$field] = ['from' => $before, 'to' => $valid[$field]];
            }
            if (isset($changes['country']) && is_string($valid['country'])) {
                event(new CountryChanging($valid['country'], $input, $actor));
            }
            if ($changes !== []) {
                $context->current()->forceFill(array_combine(array_map(fn (string $field): string => self::COLUMNS[$field], array_keys($changes)), array_column($changes, 'to')))->save();
                app(AuditLog::class)->record('settings.changed', null, ['component' => 'core', 'keys' => array_keys($changes), 'changes' => $changes], $actor);
            }

            $this->settings()->save('core', array_intersect_key($input, array_flip(self::CORE)), $actor, only: true);
            foreach ($this->questions() as $question) {
                // A year ahead at most: a slip in the year would keep the old answer for good.
                $dated = Validator::make($input, ["{$question->name}_from" => ['nullable', 'string', 'date_format:Y-m-d', 'before_or_equal:'.now($tenant->timezone)->addYear()->toDateString()], "{$question->name}_confirmed" => ['sometimes', 'boolean']])->validate();
                $from = $dated["{$question->name}_from"] ?? null;
                $this->settings()->save($question->component, array_intersect_key($input, [$question->name => true]), $actor, only: true, from: is_string($from) ? $from : null, confirmed: (bool) ($dated["{$question->name}_confirmed"] ?? false));
            }
            Setting::query()->firstOrCreate(['scope_type' => 'tenant', 'scope_id' => '', 'key' => self::CHECKED], ['value' => true, 'lock_version' => 1, 'updated_by' => $actor->id]);
        });
    }

    /** @param  'country'|'currency'  $field */
    private function reason(string $field): ?string
    {
        foreach ($this->locks[$field] as $lock) {
            if ($lock()) {
                return (string) __("core:basics.{$field}_fixed");
            }
        }

        return null;
    }

    /** Lives for one request only, this one as long as the program. */
    private function settings(): Settings
    {
        return app(Settings::class);
    }
}
