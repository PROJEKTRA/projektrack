<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Samples;

use App\Audit\AuditLog;
use App\DataReset\DataAreas;
use App\I18n\TenantLanguages;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sample data for an empty company, and its removal without a trace of what the company entered itself
 * (S-1798). Nothing goes while a record of the company hangs on a sample: that is read from the foreign
 * keys of every table of the company, so a new module is covered without a word of its own.
 */
final class Samples
{
    /** Columns that name a record of another module without a foreign key. */
    private const array LOOSE = ['company_id' => 'companies', 'project_id' => 'projects', 'issue_id' => 'issues', 'work_package_id' => 'work_packages', 'request_type_id' => 'request_types'];

    /** The samples of an empty company; a module names its own by its key. */
    private const string COMPANY = 'company';

    /** Tables that may point to a sample and keep nothing of the company: they stay or go by their own rules. */
    private const array PASSED = ['notifications'];

    /** @param iterable<SampleSource> $sources */
    public function __construct(
        #[Tag(SampleSource::TAG)] private readonly iterable $sources,
        private readonly TenantContext $tenant,
        private readonly TenantModules $modules,
        private readonly TenantLanguages $languages,
        private readonly DataAreas $areas,
        private readonly AuditLog $audit,
    ) {}

    /** Whether samples may be made: only while there is no client and no project, whoever made it. */
    public function offered(User $actor): bool
    {
        $sources = $this->sources();

        return $sources !== [] && array_all($sources, fn (SampleSource $s): bool => $actor->can($s->right())) && ! array_any($sources, fn (SampleSource $s): bool => array_any($s->tables(), fn (string $t): bool => DB::table($t)->where('tenant_id', $this->tenant->id())->exists()));
    }

    /** @return list<string> the names of the clients and projects that are samples, as they are now */
    public function present(): array
    {
        $ids = $this->ids();
        $names = [];
        foreach ($this->sources() as $source) {
            if (in_array($source->tables()[0], ['companies', 'projects'], true)) {
                $names[] = array_values(array_intersect_key($source->names($ids), array_flip($ids[$source->tables()[0]] ?? [])));
            }
        }

        return array_merge(...$names);
    }

    public function make(User $actor): void
    {
        DB::transaction(function () use ($actor): void {
            $this->lock();
            if (! $this->offered($actor)) {
                throw ValidationException::withMessages(['samples' => __('core:samples.not_empty')]);
            }
            $ids = [];
            foreach ($this->sources() as $source) {
                foreach ($source->make($ids, $actor, $this->languages->official()) as $table => $records) {
                    $ids[$table] = array_map(strval(...), array_keys($records));
                    $this->keep($table, $records);
                }
            }
            $this->audit->record('samples.made', null, ['counts' => array_map(count(...), $ids)], $actor);
        }, 3);
    }

    /** @throws SamplesInUse */
    public function remove(User $actor): void
    {
        DB::transaction(function () use ($actor): void {
            $this->lock();
            $ids = $this->ids();
            if ($ids === []) {
                return;
            }
            // Nobody adds a comment or hours to them between the look and the removal.
            foreach ($ids as $table => $samples) {
                DB::table($table)->where('tenant_id', $this->tenant->id())->whereIn('id', $samples)->orderBy('id')->lockForUpdate()->pluck('id');
            }
            $renamed = $this->renamed($ids);
            $areas = $this->hanging($ids);
            if ($renamed !== [] || $areas !== []) {
                throw new SamplesInUse($renamed, $areas);
            }
            foreach (array_reverse($this->sources()) as $source) {
                $source->remove($ids, $actor);
            }
            DB::table('notifications')->where('tenant_id', $this->tenant->id())->whereIn('subject_id', array_merge(...array_values($ids)))->delete();
            $this->forget();
            $this->audit->record('samples.removed', null, ['counts' => array_map(count(...), $ids)], $actor);
        }, 3);
    }

    /** The mark every client and project of the samples has in its name. */
    public static function mark(string $name, string $locale): string
    {
        return __('core:samples.mark', ['name' => $name], $locale);
    }

    /**
     * Without the samples: they are no step of the company itself.
     *
     * @template TModel of Model
     *
     * @param  EloquentBuilder<TModel>  $query
     * @return EloquentBuilder<TModel>
     */
    public static function without(EloquentBuilder $query): EloquentBuilder
    {
        $table = $query->getModel()->getTable();

        return $query->whereNotIn("{$table}.id", DB::table('sample_records')->where('tenant_id', app(TenantContext::class)->id())->where('kind', $table)->select('record_id'));
    }

    /**
     * Writes down which records are samples.
     *
     * @param  array<string, string|null>  $records  by id, with a name where another one makes it the company's own
     */
    public function keep(string $table, array $records, string $set = self::COMPANY): void
    {
        DB::table('sample_records')->insert(array_map(fn (int|string $id): array => [
            'id' => strtolower((string) Str::ulid()), 'tenant_id' => $this->tenant->id(), 'sample_set' => $set, 'kind' => $table, 'record_id' => (string) $id, 'name' => $records[$id], 'created_at' => now(),
        ], array_keys($records)));
    }

    /** What is left of these belongs to the company from now on. */
    public function forget(string $set = self::COMPANY): void
    {
        DB::table('sample_records')->where('tenant_id', $this->tenant->id())->where('sample_set', $set)->delete();
    }

    /** @return array<string, string|null> the names these samples were given, by id */
    public function given(string $table, string $set): array
    {
        /** @var array<string, string|null> */
        return DB::table('sample_records')->where('tenant_id', $this->tenant->id())->where('sample_set', $set)->where('kind', $table)->orderBy('id')->pluck('name', 'record_id')->all();
    }

    /**
     * Whether a record of the company hangs on one of these.
     *
     * @param  array<string, list<string>>  $ids  by table
     */
    public function used(array $ids): bool
    {
        return $this->hanging($ids) !== [];
    }

    /**
     * @param  list<string>  $ids
     * @return list<string> those that are samples
     */
    public static function among(string $table, array $ids): array
    {
        return Lists::strings(DB::table('sample_records')->where('tenant_id', app(TenantContext::class)->id())->where('kind', $table)->whereIn('record_id', $ids)->pluck('record_id'));
    }

    /** One company at a time, as for the numbers of clients and projects. */
    public function lock(): void
    {
        Tenant::query()->whereKey($this->tenant->id())->lockForUpdate()->first();
    }

    /** @return list<SampleSource> of the modules that are on; those that have records are asked in any case */
    private function sources(): array
    {
        $sources = [];
        foreach ($this->sources as $source) {
            if ($this->modules->isEnabled($source->module()) || DB::table('sample_records')->where('tenant_id', $this->tenant->id())->where('sample_set', self::COMPANY)->whereIn('kind', $source->tables())->exists()) {
                $sources[] = $source;
            }
        }
        usort($sources, fn (SampleSource $a, SampleSource $b): int => $a->place() <=> $b->place());

        return $sources;
    }

    /** @return array<string, list<string>> by table */
    private function ids(): array
    {
        $ids = [];
        foreach (DB::table('sample_records')->where('tenant_id', $this->tenant->id())->where('sample_set', self::COMPANY)->orderBy('id')->get(['kind', 'record_id']) as $row) {
            /** @var object{kind: string, record_id: string} $row */
            $ids[$row->kind][] = $row->record_id;
        }

        return $ids;
    }

    /**
     * @param  array<string, list<string>>  $ids
     * @return list<string>
     */
    private function renamed(array $ids): array
    {
        $given = DB::table('sample_records')->where('tenant_id', $this->tenant->id())->whereNotNull('name')->pluck('name', 'record_id');
        $renamed = [];
        foreach ($this->sources() as $source) {
            foreach ($source->names($ids) as $id => $name) {
                if ($given->has($id) && $given->get($id) !== $name) {
                    $renamed[] = $name;
                }
            }
        }

        return $renamed;
    }

    /**
     * How many records of the company hang on the samples, by area.
     *
     * @param  array<string, list<string>>  $ids
     * @return array<string, int>
     */
    private function hanging(array $ids): array
    {
        $own = self::PASSED;
        foreach ($this->sources() as $source) {
            $own = [...$own, ...$source->parts()];
        }
        $counts = [];
        foreach ($this->areas->all() as $area) {
            foreach (array_diff($area['tables'], $own) as $table) {
                $columns = $this->pointing($table, $ids);
                if ($columns === []) {
                    continue;
                }
                $query = DB::table($table)->where('tenant_id', $this->tenant->id())->where(function (Builder $q) use ($columns): void {
                    foreach ($columns as $column => $named) {
                        $q->orWhereIn($column, $named);
                    }
                });
                if (isset($ids[$table])) {
                    // What is in the bin of a sample goes with it.
                    $query->whereNotIn('id', $ids[$table])->when(Schema::hasColumn($table, 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'));
                }
                $counts[$area['key']] = ($counts[$area['key']] ?? 0) + $query->count();
            }
        }

        return array_filter($counts);
    }

    /**
     * @param  array<string, list<string>>  $ids
     * @return array<string, list<string>> columns of the table that can name a sample, with the ids to look for
     */
    private function pointing(string $table, array $ids): array
    {
        $columns = [];
        foreach (Schema::getForeignKeys($table) as $key) {
            foreach (array_diff($key['columns'], ['tenant_id']) as $column) {
                if (isset($ids[$key['foreign_table']])) {
                    $columns[$column] = $ids[$key['foreign_table']];
                }
            }
        }
        foreach (Schema::getColumnListing($table) as $column) {
            $loose = self::LOOSE[$column] ?? null;
            if ($loose !== null && isset($ids[$loose])) {
                $columns[$column] ??= $ids[$loose];
            } elseif (in_array($column, ['target_id', 'scope_id'], true)) {
                $columns[$column] ??= array_merge(...array_values($ids));
            }
        }

        return $columns;
    }
}
