<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Domain\Tax\TaxEngine;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ServiceCategories;

/**
 * The service categories of the company (S-1829): the ones that ship until it changes them.
 *
 * @phpstan-type Category array{key: string, name: string|null, names: array<string, string>, hidden: bool, rate_class: string}
 */
final class Categories implements ServiceCategories
{
    public const int MAX = 50;

    /** @var array<string, array<string, Category>> by tenant, for one request */
    private array $read = [];

    public function __construct(private readonly TenantContext $tenant, private readonly Strings $strings, private readonly TenantLanguages $languages, private readonly AuditLog $audit) {}

    /** @return array<string, Category> by key, in the order chosen */
    public function all(): array
    {
        return $this->read[$this->tenant->id()] ??= $this->load();
    }

    public function name(string $key, ?string $locale = null): ?string
    {
        $category = $this->all()[$key] ?? null;
        if ($category === null) {
            return null;
        }
        $locale ??= app()->getLocale();

        return $category['names'][$locale] ?? $category['name'] ?? $this->strings->get("projects:category.{$key}", [], $locale);
    }

    public function rateClass(?string $key): string
    {
        return $this->all()[$key ?? '']['rate_class'] ?? 'standard';
    }

    /** @return list<array{value: string, text: string, hidden: bool}> */
    public function options(): array
    {
        return array_map(fn (array $c): array => ['value' => $c['key'], 'text' => (string) $this->name($c['key']), 'hidden' => $c['hidden']], array_values($this->all()));
    }

    /**
     * The classes a service may have by its category in a country. "exempt" is not among them: it needs its reason (S-1839).
     *
     * @return list<string>
     */
    public static function classes(string $country): array
    {
        return $country === 'BA' ? ['standard'] : array_values(array_diff(TaxEngine::rateClasses($country), ['exempt']));
    }

    /**
     * The whole list in its order. A category that ships or that work packages use stays: it can be hidden.
     *
     * @param  list<array{key: string|null, name: string|null, names: array<string, string>, hidden: bool, rate_class: string}>  $list
     */
    public function save(array $list, User $actor): void
    {
        DB::transaction(function () use ($list, $actor): void {
            // One at a time, also before there is a row to lock.
            DB::table('tenants')->where('id', $this->tenant->id())->lockForUpdate()->value('id');
            $before = $this->load();
            foreach ($list as $i => $row) {
                if ($row['key'] !== null && ! isset($before[$row['key']])) {
                    throw ValidationException::withMessages(["categories.{$i}.key" => __('projects:categories.unknown')]);
                }
                if ($row['name'] === null && ! in_array($row['key'], WorkPackage::CATEGORIES, true)) {
                    throw ValidationException::withMessages(["categories.{$i}.name" => __('projects:categories.name_needed')]);
                }
            }
            $gone = array_values(array_diff(array_column($before, 'key'), array_column($list, 'key')));
            $kept = array_values(array_unique([...array_intersect($gone, WorkPackage::CATEGORIES), ...Lists::strings(WorkPackage::query()->whereIn('service_category', $gone)->distinct()->pluck('service_category'))]));
            if ($kept !== []) {
                throw ValidationException::withMessages(['categories' => __('projects:categories.in_use', ['names' => implode(', ', array_map(fn (string $key): string => (string) $this->name($key), $kept))])]);
            }
            ServiceCategory::query()->whereIn('key', $gone)->delete();
            foreach ($list as $i => $row) {
                ServiceCategory::query()->updateOrCreate(['key' => $row['key'] ?? 'own_'.Str::lower((string) Str::ulid())], [
                    'name' => $row['name'], 'names' => $row['names'] === [] ? null : $row['names'], 'hidden' => $row['hidden'], 'rate_class' => $row['rate_class'], 'sort_order' => $i,
                ]);
            }
            unset($this->read[$this->tenant->id()]);
            $this->distinct();
            $after = $this->all();
            $changed = array_column(array_filter($after, fn (array $c): bool => ($before[$c['key']] ?? null) != $c), 'key');
            if ($gone !== [] || $changed !== [] || array_keys($before) !== array_keys($after)) {
                $this->audit->record('projects.categories.changed', null, ['removed' => $gone, 'changed' => $changed, 'classes_before' => self::reduced($before), 'classes' => self::reduced($after)], $actor);
            }
        });
    }

    /**
     * The categories with a tax class of their own.
     *
     * @param  array<string, Category>  $all
     * @return array<string, string>
     */
    private static function reduced(array $all): array
    {
        return array_filter(array_column($all, 'rate_class', 'key'), fn (string $class): bool => $class !== 'standard');
    }

    /** Sums of a report go by name, so in no language of the company two have the same one. */
    private function distinct(): void
    {
        foreach (array_column($this->languages->options(), 'value') as $locale) {
            $seen = [];
            foreach (array_keys($this->all()) as $key) {
                $name = (string) $this->name($key, $locale);
                if (isset($seen[mb_strtolower($name)])) {
                    unset($this->read[$this->tenant->id()]);
                    throw ValidationException::withMessages(['categories' => __('projects:categories.same_name', ['name' => $name])]);
                }
                $seen[mb_strtolower($name)] = true;
            }
        }
    }

    /** @return array<string, Category> */
    private function load(): array
    {
        $result = [];
        foreach (ServiceCategory::query()->orderBy('sort_order')->orderBy('id')->get() as $row) {
            $result[$row->key] = ['key' => $row->key, 'name' => $row->name, 'names' => $row->names ?? [], 'hidden' => $row->hidden, 'rate_class' => $row->rate_class];
        }
        // What ships is always there, also what a later version adds.
        foreach (WorkPackage::CATEGORIES as $key) {
            $result[$key] ??= ['key' => $key, 'name' => null, 'names' => [], 'hidden' => false, 'rate_class' => 'standard'];
        }

        return $result;
    }
}
