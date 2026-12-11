<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Work\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Own fields of the company on its tasks (PRD-TASK-03): which there are, and
 * what stands in them.
 *
 * @phpstan-type Data array{name: string, kind: string, required: bool, active: bool, options: list<array{id: string|null, name: string, active: bool}>, project_ids: list<string>|null, type_ids: list<string>|null}
 * @phpstan-type Shown array{id: string, name: string, kind: string, values: list<string>, text: string}
 */
final class Fields
{
    private const int TEXT = 500;

    /** @var list<CustomField>|null read once per request */
    private ?array $fields = null;

    /** @var array<string, string> names of people by id */
    private array $people = [];

    public function __construct(private readonly Access $access, private readonly AuditLog $audit) {}

    /** @return list<CustomField> in their order, also those no longer asked for */
    public function all(): array
    {
        return $this->fields ??= array_values(CustomField::query()->orderBy('sort_order')->orderBy('id')->get()->all());
    }

    /** @return list<CustomField> fields of a project, and of a type when one is given */
    public function asked(string $projectId, ?string $typeId = null): array
    {
        return array_values(array_filter($this->all(), fn (CustomField $f): bool => $f->asks($projectId, $typeId)));
    }

    public function find(string $id): ?CustomField
    {
        return array_find($this->all(), fn (CustomField $f): bool => $f->id === $id);
    }

    /** @param Data $data */
    public function save(?string $id, array $data, User $actor): CustomField
    {
        $same = array_find($this->all(), fn (CustomField $f): bool => $f->id !== $id && mb_strtolower($f->name) === mb_strtolower($data['name']));
        if ($same !== null) {
            throw ValidationException::withMessages(['name' => __('work:errors.field_name')]);
        }
        $field = DB::transaction(function () use ($id, $data, $actor): CustomField {
            $field = $id === null ? null : CustomField::query()->lockForUpdate()->findOrFail($id);
            // What stands in the tasks keeps its meaning.
            $kind = $field->kind ?? $data['kind'];
            $values = [...$data, 'kind' => $kind, 'options' => in_array($kind, ['select', 'multi_select'], true) ? $this->options($field, $data['options']) : null];
            if ($field === null) {
                $field = CustomField::query()->create([...$values, 'sort_order' => (CustomField::query()->orderByDesc('sort_order')->first()->sort_order ?? 0) + 1]);
            } else {
                $field->update($values);
            }
            $this->audit->record('work.field_saved', $field, ['name' => $data['name'], 'kind' => $kind, 'active' => $data['active'], 'required' => $data['required']], $actor);

            return $field;
        }, 3);
        $this->fields = null;

        return $field;
    }

    /**
     * Write values of a task.
     *
     * @param  array<array-key, mixed>  $given  by field; only those that change
     * @param  bool  $new  a new task needs every required one
     * @return array<string, array{0: string|null, 1: string|null}> what changed, by field
     */
    public function put(Issue $issue, array $given, bool $new): array
    {
        $asked = [];
        foreach ($this->asked($issue->project_id, $issue->issue_type_id) as $field) {
            $asked[$field->id] = $field;
        }
        $before = $this->values([$issue->id])[$issue->id] ?? [];
        $errors = $changes = [];
        foreach ($new ? $given + array_fill_keys(array_keys($asked), null) : $given as $id => $value) {
            $field = $asked[$id] ?? throw ValidationException::withMessages(["fields.{$id}" => __('work:errors.field_unknown')]);
            $had = $before[$field->id] ?? [];
            $now = $this->read($field, $value, $had, $issue->project_id);
            if ($now === null || ($now === [] && $field->required)) {
                $errors["fields.{$id}"] = __($now === null ? "work:errors.field_{$field->kind}" : 'work:errors.field_required');

                continue;
            }
            if ($now !== $had) {
                $changes[$field->id] = [$field, $had, $now];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        $result = [];
        foreach ($changes as $id => [$field, $had, $now]) {
            CustomFieldValue::query()->where('issue_id', $issue->id)->where('custom_field_id', $id)->delete();
            foreach ($now as $value) {
                CustomFieldValue::query()->create(['issue_id' => $issue->id, 'custom_field_id' => $id, $field->column() => $value]);
            }
            $result[$id] = [$had === [] ? null : implode(',', $had), $now === [] ? null : implode(',', $now)];
        }

        return $result;
    }

    /**
     * @param  array<array-key, string>  $issueIds
     * @return array<string, array<string, list<string>>> by task and field
     */
    public function values(array $issueIds): array
    {
        $values = [];
        foreach ($this->all() === [] ? [] : CustomFieldValue::query()->whereIn('issue_id', $issueIds)->orderBy('id')->get() as $value) {
            $values[$value->issue_id][$value->custom_field_id][] = $value->raw();
        }

        return $values;
    }

    /** @return list<Shown> what is asked for a task or still stands in it */
    public function shown(Issue $issue): array
    {
        $values = $this->values([$issue->id])[$issue->id] ?? [];

        return array_values(array_map(
            fn (CustomField $f): array => ['id' => $f->id, 'name' => $f->name, 'kind' => $f->kind, 'values' => $values[$f->id] ?? [], 'text' => $this->text($f, implode(',', $values[$f->id] ?? []))],
            array_filter($this->all(), fn (CustomField $f): bool => isset($values[$f->id]) || $f->asks($issue->project_id, $issue->issue_type_id)),
        ));
    }

    /** A value as the history keeps it, in words; dates and numbers stay as they are. */
    public function text(CustomField $field, ?string $raw): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }

        return match ($field->kind) {
            'select', 'multi_select' => implode(', ', array_map(fn (string $id): string => array_find($field->options ?? [], fn (array $o): bool => $o['id'] === $id)['name'] ?? '', explode(',', $raw))),
            'user' => $this->people[$raw] ??= User::query()->find($raw)->name ?? '',
            default => $raw,
        };
    }

    /**
     * A value as it is stored.
     *
     * @param  list<string>  $had  a choice that was taken back later stays where it is
     * @return list<string>|null null when it does not fit the field
     */
    private function read(CustomField $field, mixed $value, array $had, string $projectId): ?array
    {
        if ($field->kind === 'multi_select') {
            $list = array_values(array_unique(Lists::strings(is_array($value) ? array_filter($value, fn (mixed $v): bool => $v !== null && $v !== '') : [])));
            $open = array_column(array_filter($field->options ?? [], fn (array $o): bool => $o['active'] || in_array($o['id'], $had, true)), 'id');

            return (is_array($value) || $value === null) && array_diff($list, $open) === [] ? array_values(array_intersect($open, $list)) : null;
        }
        if ($value !== null && ! is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return [];
        }
        $ok = match ($field->kind) {
            'text' => mb_strlen($text) <= self::TEXT,
            'number' => preg_match('/^-?\d{1,14}(?:[.,]\d{1,4})?\z/', $text) === 1,
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]),
            'select' => array_any($field->options ?? [], fn (array $o): bool => $o['id'] === $text && ($o['active'] || $had === [$text])),
            'user' => $had === [$text] || isset($this->access->people($projectId)[$text]),
            default => false,
        };

        return $ok ? [$field->kind === 'number' ? self::number($text) : $text] : null;
    }

    private static function number(string $text): string
    {
        $text = str_replace(',', '.', $text);

        return (string) preg_replace(['/^(-?)0+(?=\d)/', '/(\.\d*?)0+\z/', '/\.\z/', '/^-0\z/'], ['$1', '$1', '', '0'], $text);
    }

    /**
     * @param  list<array{id: string|null, name: string, active: bool}>  $given
     * @return list<array{id: string, name: string, active: bool}> a choice is never lost, only no longer offered
     */
    private function options(?CustomField $field, array $given): array
    {
        $had = array_column($field->options ?? [], null, 'id');
        $options = $names = [];
        foreach ($given as $o) {
            $id = $o['id'] !== null && isset($had[$o['id']]) ? $o['id'] : strtolower((string) Str::ulid());
            unset($had[$id]);
            $names[] = mb_strtolower($o['name']);
            $options[] = ['id' => $id, 'name' => $o['name'], 'active' => $o['active']];
        }
        if ($options === [] || count($names) !== count(array_unique($names))) {
            throw ValidationException::withMessages(['options' => __('work:errors.field_options')]);
        }

        return [...$options, ...array_map(fn (array $o): array => [...$o, 'active' => false], array_values($had))];
    }
}
