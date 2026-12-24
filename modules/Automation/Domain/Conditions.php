<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\Models\User;
use App\Support\Lists;
use Brick\Math\BigDecimal;
use Brick\Money\Money;
use Illuminate\Validation\ValidationException;

/**
 * Conditions of rules on things without a query, for example invoices (S-1760, PRD-AUTO-02): a field, a
 * comparison, a value; all must hold. What is not known holds nothing.
 *
 * @phpstan-import-type Field from AutomationSource
 * @phpstan-import-type Condition from AutomationSource
 * @phpstan-import-type Trigger from AutomationSource
 */
final readonly class Conditions
{
    private const int MAX = 10;

    /** Comparisons for a kind of field. */
    private const array OPS = ['money' => ['min', 'below'], 'number' => ['min', 'below'], 'choices' => ['is', 'not']];

    public function __construct(private Automations $automations) {}

    /**
     * @param  Trigger  $trigger
     * @return list<Field> those the person may ask for
     */
    public function fields(array $trigger, User $user, ?string $projectId): array
    {
        return $this->automations->source(explode('.', $trigger['key'])[0])?->fields($trigger['key'], $user, $projectId) ?? [];
    }

    /**
     * @param  Trigger  $trigger
     * @return list<Condition>
     *
     * @throws ValidationException
     */
    public function check(mixed $given, array $trigger, User $user, ?string $projectId): array
    {
        $given = is_array($given) ? array_values($given) : [];
        if (count($given) > self::MAX) {
            self::refuse('conditions', 'many_conditions', ['limit' => self::MAX]);
        }
        $fields = $given === [] ? [] : $this->fields($trigger, $user, $projectId);
        $checked = [];
        foreach ($given as $i => $row) {
            $row = is_array($row) ? $row : [];
            $field = array_find($fields, fn (array $f): bool => $f['key'] === ($row['field'] ?? null)) ?? self::refuse("conditions.{$i}.field", 'choice');
            $op = $row['op'] ?? null;
            if (! is_string($op) || ! in_array($op, self::OPS[$field['kind']], true)) {
                self::refuse("conditions.{$i}.op", 'choice');
            }
            $options = array_column($field['options'] ?? [], 'value');
            if ($field['kind'] === 'choices') {
                $value = array_values(array_unique(Lists::strings(is_array($row['value'] ?? null) ? $row['value'] : [])));
                if ($value === []) {
                    self::refuse("conditions.{$i}.value", 'missing');
                }
                if (array_diff($value, $options) !== []) {
                    self::refuse("conditions.{$i}.value", 'choice');
                }
                $checked[] = ['field' => $field['key'], 'op' => $op, 'value' => $value];

                continue;
            }
            $value = is_scalar($row['value'] ?? null) ? str_replace(',', '.', trim((string) $row['value'])) : '';
            if ($value === '') {
                self::refuse("conditions.{$i}.value", 'missing');
            }
            if (preg_match('/^\d{1,9}(\.\d{1,2})?\z/', $value) !== 1) {
                self::refuse("conditions.{$i}.value", 'decimal');
            }
            if ($field['kind'] === 'number') {
                $checked[] = ['field' => $field['key'], 'op' => $op, 'value' => $value];

                continue;
            }
            $currency = $row['currency'] ?? null;
            if (! is_string($currency) || ! in_array($currency, $options, true)) {
                self::refuse("conditions.{$i}.currency", 'choice');
            }
            $checked[] = ['field' => $field['key'], 'op' => $op, 'value' => (string) Money::of($value, $currency)->getAmount(), 'currency' => $currency];
        }

        return $checked;
    }

    /**
     * @param  list<Condition>  $conditions  as checked when the rule was saved
     * @param  Trigger  $trigger
     */
    public function hold(array $conditions, array $trigger, Happened $happened, User $owner, ?string $projectId): bool
    {
        if ($conditions === []) {
            return true;
        }
        // Asked again: the owner may have lost the right to know a field since.
        $fields = array_column($this->fields($trigger, $owner, $projectId), null, 'key');

        return array_all($conditions, function (array $c) use ($fields, $happened): bool {
            $field = $fields[$c['field']] ?? null;
            $is = $happened->data[$c['field']] ?? null;
            if ($field === null || $is === null) {
                return false;
            }
            if (is_array($c['value'])) {
                return is_array($is) && array_is_list($is) && (array_intersect($c['value'], $is) !== []) === ($c['op'] === 'is');
            }
            if (is_int($is)) {
                $than = BigDecimal::of($is)->compareTo(BigDecimal::of($c['value'])->multipliedBy($field['unit'] ?? 1));
            } elseif (isset($is['minor'], $c['currency']) && $is['currency'] === $c['currency']) {
                // Amounts of two currencies are not compared.
                $than = $is['minor'] <=> Money::of($c['value'], $c['currency'])->getMinorAmount()->toInt();
            } else {
                return false;
            }

            return $c['op'] === 'min' ? $than >= 0 : $than < 0;
        });
    }

    /** @param array<string, scalar> $args */
    private static function refuse(string $field, string $why, array $args = []): never
    {
        throw ValidationException::withMessages([$field => __("automation:errors.{$why}", $args)]);
    }
}
