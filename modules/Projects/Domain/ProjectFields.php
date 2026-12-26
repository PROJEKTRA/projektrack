<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Projects\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Own fields of the company on its projects (BL-052): which there are, and what
 * stands in them. A restricted field, its name and its values are for those who
 * hold projects.budget.view (on the project, or everywhere for the list and its
 * filter); for everybody else it does not exist. Work packages and contracts have fields of their own by
 * the same rules (S-1811, S-1812): of() gives them, and their restricted ones follow the project they are in.
 *
 * @phpstan-type Data array{id: string|null, name: string, type: string, options: list<string>, required: bool, restricted: bool, in_list: bool}
 * @phpstan-type Meta array{id: string, name: string, type: string, options: list<string>, required: bool, restricted: bool, in_list: bool}
 */
final class ProjectFields
{
    /** What has own fields, and the column of its values. */
    public const array OBJECTS = ['project' => 'project_id', 'work_package' => 'work_package_id', 'contract' => 'contract_id'];

    public const int MAX = 20;

    public const int MAX_OPTIONS = 30;

    private const int TEXT = 255;

    private const string NUMBER = '/^-?\d{1,12}(?:[.,]\d{1,4})?\z/';

    /** "1.000" or "2,500": a thousands separator to the writer, decimals to the machine. Stored values never end in zero, so none of them looks like this. */
    private const string GROUPED = '/^-?[1-9]\d{0,2}[.,]\d{2}0\z/';

    /** @var list<ProjectField>|null read once per request */
    private ?array $fields = null;

    /** @var Collection<int, ProjectField>|null fields of all objects */
    private ?Collection $everyField = null;

    /** @var key-of<self::OBJECTS> */
    private string $object = 'project';

    /** @var array<string, self> */
    private array $others = [];

    public function __construct(private readonly AuditLog $audit) {}

    /** @param  key-of<self::OBJECTS>  $object */
    public function of(string $object): self
    {
        if ($object === $this->object) {
            return $this;
        }
        if (! isset($this->others[$object])) {
            $this->others[$object] = new self($this->audit);
            $this->others[$object]->object = $object;
            $this->others[$object]->fields = $this->stored($object);
        }

        return $this->others[$object];
    }

    /** @return list<ProjectField> in their order */
    public function all(): array
    {
        return $this->fields ??= $this->stored($this->object);
    }

    /** @return list<ProjectField> of one object; those of all are read at once */
    private function stored(string $object): array
    {
        $this->everyField ??= ProjectField::query()->orderBy('sort_order')->orderBy('id')->get();

        return array_values($this->everyField->where('object', $object)->all());
    }

    /**
     * @param  Project|null  $project  null for the list and a new project
     * @return list<ProjectField> those the user may see
     */
    public function visible(User $user, ?Project $project): array
    {
        $all = $this->all();
        if (! array_any($all, fn (ProjectField $f): bool => $f->restricted) || $user->can('projects.budget.view', $project === null ? [] : [$project])) {
            return $all;
        }

        return array_values(array_filter($all, fn (ProjectField $f): bool => ! $f->restricted));
    }

    /**
     * @param  list<ProjectField>  $fields
     * @return list<Meta>
     */
    public static function meta(array $fields): array
    {
        return array_map(fn (ProjectField $f): array => ['id' => $f->id, 'name' => $f->name, 'type' => $f->type, 'options' => $f->options ?? [], 'required' => $f->required, 'restricted' => $f->restricted, 'in_list' => $f->in_list], $fields);
    }

    /**
     * What stands in the given fields of projects, work packages or contracts.
     *
     * @param  list<string>  $ids
     * @param  list<ProjectField>  $fields
     * @return array<string, array<string, string>> by project, work package or contract, and field
     */
    public function values(array $ids, array $fields): array
    {
        $values = [];
        if ($ids === [] || $fields === []) {
            return $values;
        }
        foreach (ProjectFieldValue::query()->whereIn(self::OBJECTS[$this->object], $ids)->whereIn('project_field_id', array_map(fn (ProjectField $f): string => $f->id, $fields))->get() as $value) {
            $values[$value->project_id ?? $value->work_package_id ?? $value->contract_id ?? ''][$value->project_field_id] = $value->value;
        }

        return $values;
    }

    /**
     * The values of a form, checked: only what changes, "" or null clears a value.
     * A new project asks every field the user may see; a change only those that are sent.
     *
     * @param  string|null  $part  the work package or contract that is changed; null for a new one, and for projects
     * @return array<string, string|null> by field
     */
    public function read(mixed $given, User $user, ?Project $project, ?string $part = null): array
    {
        $given = $given ?? [];
        if (! is_array($given)) {
            throw ValidationException::withMessages(['fields' => __('projects:errors.field_unknown')]);
        }
        $known = self::byId($this->all());
        $may = self::byId($this->visible($user, $project));
        foreach (array_keys($given) as $id) {
            // A restricted field is not for everybody to set, nor to know of: it answers like an unknown one.
            if (! isset($known[(string) $id], $may[(string) $id])) {
                throw ValidationException::withMessages(['fields' => __('projects:errors.field_unknown')]);
            }
        }
        $changed = $this->object === 'project' ? $project?->id : $part;
        $stored = $changed === null ? [] : ($this->values([$changed], array_values($may))[$changed] ?? []);
        $errors = $changes = [];
        foreach ($changed === null ? $may : array_intersect_key($may, $given) as $field) {
            // What is stored stays, even when the field no longer takes it (a choice that was taken back).
            if (is_string($given[$field->id] ?? null) && trim($given[$field->id]) !== '' && trim($given[$field->id]) === ($stored[$field->id] ?? null)) {
                continue;
            }
            $now = $this->normal($field, $given[$field->id] ?? null);
            if ($now === null || ($now === '' && $field->required)) {
                $errors["fields.{$field->id}"] = $now === null ? __("projects:errors.field_{$field->type}") : __('projects:errors.field_required', ['field' => $field->name]);
            } elseif ($now !== ($stored[$field->id] ?? '')) {
                $changes[$field->id] = $now === '' ? null : $now;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $changes;
    }

    /**
     * The values for a project that starts without the form of a project: from a template or an accepted quote
     * (BL-104). As read() for a new project; and a required field the starter may not see cannot be asked, so
     * the start is refused, without naming the field, and nothing is made.
     *
     * @return array<string, string|null> by field
     */
    public function readForStart(mixed $given, User $actor): array
    {
        $may = self::byId($this->visible($actor, null));
        if (array_any($this->all(), fn (ProjectField $f): bool => $f->required && ! isset($may[$f->id]))) {
            throw ValidationException::withMessages(['fields' => __('projects:errors.field_hidden')]);
        }

        return $this->read($given, $actor, null);
    }

    /**
     * Values from a template that the person may see and that still fit their field; the rest is left out.
     *
     * @return array<string, string> by field
     */
    public function fitting(mixed $given, User $user, ?Project $project): array
    {
        if (! is_array($given)) {
            return [];
        }
        $fit = [];
        foreach ($this->visible($user, $project) as $field) {
            $now = $this->normal($field, $given[$field->id] ?? null);
            if ($now !== null && $now !== '') {
                $fit[$field->id] = $now;
            }
        }

        return $fit;
    }

    /**
     * Write values that read() has checked, and record which fields changed (their names, never the values).
     *
     * @param  array<string, string|null>  $values
     */
    public function put(Project|WorkPackage|Contract $row, array $values, User $actor): void
    {
        [$names, $ids] = $this->write($row, $values);
        if ($ids !== []) {
            $this->audit->record("projects.{$this->object}.fields_changed", $row, ['fields' => $names, 'field_ids' => $ids], $actor);
        }
    }

    /**
     * Write the values only: for what is made as a whole and recorded as one.
     *
     * @param  array<string, string|null>  $values
     * @return array{list<string>, list<string>} names and ids of the fields
     */
    public function write(Project|WorkPackage|Contract $row, array $values): array
    {
        $names = $ids = [];
        foreach ($values as $id => $value) {
            $field = array_find($this->all(), fn (ProjectField $f): bool => $f->id === $id);
            if ($field === null) {
                continue;
            }
            $names[] = $field->name;
            $ids[] = $field->id;
            if ($value === null) {
                ProjectFieldValue::query()->where(self::OBJECTS[$this->object], $row->id)->where('project_field_id', $id)->delete();
            } else {
                ProjectFieldValue::query()->updateOrCreate([self::OBJECTS[$this->object] => $row->id, 'project_field_id' => $id], ['value' => $value]);
            }
        }

        return [$names, $ids];
    }

    /**
     * Keep the projects with these values, an exact match; a field the user may not see is not a filter.
     *
     * @param  Builder<Project>  $query
     * @return array<string, string> the filters that were applied, by field
     */
    public function filter(Builder $query, mixed $given, User $user): array
    {
        $applied = [];
        $may = self::byId($this->visible($user, null));
        foreach (is_array($given) ? $given : [] as $id => $value) {
            $field = $may[(string) $id] ?? null;
            $now = $field === null || ! is_string($value) ? '' : $this->normal($field, $value);
            if ($field === null || $now === '') {
                continue;
            }
            // A value that cannot stand in the field matches nothing.
            $query->whereIn('id', $now === null ? [] : ProjectFieldValue::query()->where('project_field_id', $field->id)->where('value', $now)->select('project_id'));
            $applied[$field->id] = $now ?? trim((string) $value);
        }

        return $applied;
    }

    /**
     * Replace the fields: the order given is the order shown, a field not given is removed with its values.
     * A field keeps its type, as what stands in it keeps its meaning. Fields the person may not see are not
     * theirs to change: they stay with their values and where they stood (S-1797).
     *
     * @param  list<Data>  $data
     */
    public function save(array $data, User $actor): void
    {
        DB::transaction(function () use ($data, $actor): void {
            $had = ProjectField::query()->where('object', $this->object)->lockForUpdate()->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
            $this->fields = array_values($had->all());
            $hidden = array_diff_key(self::byId($this->fields), self::byId($this->visible($actor, null)));
            if (count($data) + count($hidden) > self::MAX) {
                throw ValidationException::withMessages(['fields' => __('projects:errors.fields_max', ['max' => self::MAX - count($hidden)])]);
            }
            // Each hidden one keeps its place; the others go around it.
            $taken = array_map(fn (ProjectField $f): int => $f->sort_order, $hidden);
            $places = array_values(array_diff(range(0, 2 * self::MAX), $taken));
            $had->forget(array_keys($hidden));
            $added = $changed = $unrestricted = [];
            foreach ($data as $position => $d) {
                $field = $d['id'] === null ? new ProjectField : ($had->get($d['id']) ?? throw ValidationException::withMessages(["fields.{$position}.id" => __('projects:errors.field_unknown')]));
                if ($field->exists && $field->type !== $d['type']) {
                    throw ValidationException::withMessages(["fields.{$position}.type" => __('projects:errors.field_type')]);
                }
                $field->fill([
                    'object' => $this->object, 'name' => $d['name'], 'type' => $d['type'], 'options' => $d['type'] === 'select' ? $d['options'] : null,
                    'required' => $d['required'], 'restricted' => $d['restricted'], 'in_list' => $d['in_list'], 'sort_order' => $places[$position],
                ]);
                if (! $field->exists) {
                    $added[] = $d['name'];
                } elseif ($field->isDirty(['name', 'options', 'required', 'restricted', 'in_list'])) {
                    $changed[] = $d['name'];
                    if ($field->isDirty('restricted') && ! $d['restricted']) {
                        $unrestricted[] = $d['name'];
                    }
                }
                $field->save();
                $had->forget($field->id);
            }
            if ($had->isNotEmpty()) {
                ProjectFieldValue::query()->whereIn('project_field_id', $had->keys())->delete();
                ProjectField::query()->whereIn('id', $had->keys())->delete();
            }
            if ($added !== [] || $changed !== [] || $had->isNotEmpty()) {
                $this->audit->record('projects.fields.changed', null, ['object' => $this->object, 'added' => $added, 'changed' => $changed, 'unrestricted' => $unrestricted, 'removed' => $had->pluck('name')->values()->all()], $actor);
            }
        }, 3);
        $this->fields = $this->everyField = null;
    }

    /**
     * @param  list<ProjectField>  $fields
     * @return array<string, ProjectField>
     */
    private static function byId(array $fields): array
    {
        $by = [];
        foreach ($fields as $field) {
            $by[$field->id] = $field;
        }

        return $by;
    }

    /** A value as it is stored: "" for none, null when it does not fit the field. */
    private function normal(ProjectField $field, mixed $value): ?string
    {
        if ($value !== null && ! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }

        return match ($field->type) {
            'number' => preg_match(self::NUMBER, $text) === 1 && preg_match(self::GROUPED, $text) !== 1 ? self::number($text) : null,
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null,
            'select' => in_array($text, $field->options ?? [], true) ? $text : null,
            default => mb_strlen($text) <= self::TEXT ? $text : null,
        };
    }

    /** "3,50" and "03.5" are both "3.5". */
    private static function number(string $text): string
    {
        return (string) preg_replace(['/^(-?)0+(?=\d)/', '/(\.\d*?)0+\z/', '/\.\z/', '/^-0\z/'], ['$1', '$1', '', '0'], str_replace(',', '.', $text));
    }
}
