<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Authorization\Permissions;
use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\Domain\Money\Amount;
use App\I18n\Formats;
use App\Models\Role;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Timesheets\Contracts\PublicHolidays;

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
    private const array OPS = ['money' => ['min', 'below'], 'number' => ['min', 'below'], 'choices' => ['is', 'not'], 'window' => ['is', 'not']];

    public function __construct(private Automations $automations, private Formats $formats, private TenantContext $tenant, private PublicHolidays $holidays, private ProjectDirectory $projects, private Permissions $permissions) {}

    /**
     * @param  Trigger  $trigger
     * @param  list<string>|null  $asked  only these are needed, so the others need not be looked up
     * @return list<Field> those the person may ask for
     */
    public function fields(array $trigger, User $user, ?string $projectId, ?array $asked = null): array
    {
        return [...$this->own($trigger, $user, $projectId), ...$this->common($user, $projectId, $asked)];
    }

    /**
     * What only this trigger tells.
     *
     * @param  Trigger  $trigger
     * @return list<Field>
     */
    public function own(array $trigger, User $user, ?string $projectId): array
    {
        return $this->automations->source(explode('.', $trigger['key'])[0])?->fields($trigger['key'], $user, $projectId) ?? [];
    }

    /**
     * What can be asked of every trigger (S-1888): when it happened, who did it, and the contracts of its project.
     *
     * @param  list<string>|null  $asked
     * @return list<Field>
     */
    public function common(User $user, ?string $projectId, ?array $asked = null): array
    {
        $contracts = [];
        if ($asked === null || in_array('contract', $asked, true)) {
            $names = array_column($projectId === null ? $this->projects->all() : array_values($this->projects->projects([$projectId])), 'name', 'id');
            foreach ($this->projects->outline(array_values(array_filter(array_keys($names), fn (string $id): bool => $this->permissions->allows($user, 'projects.view', $id)))) as $id => $of) {
                array_push($contracts, ...array_map(fn (array $c): array => ['value' => $c['id'], 'text' => $projectId === null ? "{$c['number']} · {$names[$id]}" : $c['number']], $of['contracts']));
            }
        }

        return [
            ['key' => 'time', 'label' => 'automation:field.time', 'kind' => 'window', 'options' => array_map(fn (int $d): array => ['value' => (string) $d, 'text' => (string) __("automation:weekday.{$d}")], range(1, 7))],
            ['key' => 'role', 'label' => 'automation:field.role', 'kind' => 'choices', 'options' => array_values(Role::query()->orderBy('id')->get()->map(fn (Role $r): array => ['value' => $r->id, 'text' => $r->label()])->sortBy('text')->all())],
            ...($contracts === [] ? [] : [['key' => 'contract', 'label' => 'automation:field.contract', 'kind' => 'choices', 'options' => $contracts]]),
        ];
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
        $fields = $given === [] ? [] : $this->fields($trigger, $user, $projectId, Lists::strings(array_column(array_filter($given, is_array(...)), 'field')));
        $checked = [];
        foreach ($given as $i => $row) {
            $row = is_array($row) ? $row : [];
            $field = array_find($fields, fn (array $f): bool => $f['key'] === ($row['field'] ?? null)) ?? self::refuse("conditions.{$i}.field", 'choice');
            $op = $row['op'] ?? null;
            if (! is_string($op) || ! in_array($op, self::OPS[$field['kind']], true)) {
                self::refuse("conditions.{$i}.op", 'choice');
            }
            $options = array_column($field['options'] ?? [], 'value');
            if (in_array($field['kind'], ['choices', 'window'], true)) {
                $value = array_values(array_unique(Lists::strings(is_array($row['value'] ?? null) ? $row['value'] : [])));
                if ($value === []) {
                    self::refuse("conditions.{$i}.value", 'missing');
                }
                if (array_diff($value, $options) !== []) {
                    self::refuse("conditions.{$i}.value", 'choice');
                }
                $checked[] = ['field' => $field['key'], 'op' => $op, 'value' => $value, ...($field['kind'] === 'window' ? self::hours($row, $i) : [])];

                continue;
            }
            $value = is_scalar($row['value'] ?? null) ? str_replace(',', '.', trim((string) $row['value'])) : '';
            if ($value === '') {
                self::refuse("conditions.{$i}.value", 'missing');
            }
            $currency = $row['currency'] ?? null;
            $known = $field['kind'] !== 'number' && is_string($currency) && in_array($currency, $options, true);
            if (preg_match(Amount::pattern($known ? $currency : null), $value) !== 1) {
                self::refuse("conditions.{$i}.value", 'decimal');
            }
            if ($field['kind'] === 'number') {
                $checked[] = ['field' => $field['key'], 'op' => $op, 'value' => $value];

                continue;
            }
            if (! $known) {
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
        return array_all($this->explain($conditions, $trigger, $happened, $owner, $projectId), fn (array $c): bool => $c['holds']);
    }

    /**
     * Each condition with what it asks for, what there was, and whether it holds: for the log and for a trial. The roles
     * of a colleague are not named: the reader may have no right to see them.
     *
     * @param  list<Condition>  $conditions  as checked when the rule was saved
     * @param  Trigger  $trigger
     * @return list<array{field: string, asked: string, value: string, holds: bool}>
     */
    public function explain(array $conditions, array $trigger, Happened $happened, User $owner, ?string $projectId): array
    {
        // Asked again: the owner may have lost the right to know a field since.
        $fields = $conditions === [] ? [] : array_column($this->fields($trigger, $owner, $projectId, array_column($conditions, 'field')), null, 'key');

        return array_map(function (array $c) use ($fields, $happened): array {
            $field = $fields[$c['field']] ?? null;
            if ($field !== null && $field['kind'] === 'window') {
                return $this->window($c, $field, $happened->at);
            }
            // What the owner may not know is not told either.
            $is = $field === null ? null : match ($c['field']) {
                'role' => $this->rolesOf($happened->actorId),
                'contract' => $this->contractsOf($happened),
                default => $happened->data[$c['field']] ?? null,
            };

            return [
                'field' => $field === null ? (string) __('automation:gone') : (string) __($field['label']),
                'asked' => $field === null ? '' : __("automation:op.{$c['op']}").' '.(is_array($c['value']) ? self::named($c['value'], $field) : $this->said($c['value'], $c['currency'] ?? null)),
                'value' => $field === null || $is === null ? (string) __('automation:unknown') : ($c['field'] === 'role' ? (string) __(self::one([...$c, 'op' => 'is'], $field, $is) ? 'automation:role_has' : 'automation:role_not') : $this->was($is, $field)),
                'holds' => $field !== null && $is !== null && self::one($c, $field, $is),
            ];
        }, $conditions);
    }

    /**
     * @param  Condition  $c
     * @param  Field  $field
     * @param  int|list<string>|array{minor: int, currency: string}  $is
     */
    private static function one(array $c, array $field, int|array $is): bool
    {
        if (is_array($c['value'])) {
            return is_array($is) && array_is_list($is) && (array_intersect($c['value'], $is) !== []) === ($c['op'] === 'is');
        }
        if (is_int($is)) {
            $limit = BigDecimal::of($c['value'])->multipliedBy($field['unit'] ?? 1);
            // Hours in hundredths stand for whole minutes: 7.67 is 7:40.
            $than = BigDecimal::of($is)->compareTo(($field['unit'] ?? 1) === 60 ? $limit->toScale(0, RoundingMode::HalfUp) : $limit);
        } elseif (isset($is['minor'], $c['currency']) && $is['currency'] === $c['currency']) {
            // Amounts of two currencies are not compared.
            $than = $is['minor'] <=> Money::of($c['value'], $c['currency'])->getMinorAmount()->toInt();
        } else {
            return false;
        }

        return $c['op'] === 'min' ? $than >= 0 : $than < 0;
    }

    /** @return list<string>|null roles of who did it; null for what nobody did */
    private function rolesOf(?string $actorId): ?array
    {
        $actor = $actorId === null ? null : User::query()->find($actorId);

        return $actor === null ? null : Lists::strings($actor->roles()->pluck('roles.id'));
    }

    /** @return list<string>|null contracts of the projects it is about; null when it is about none */
    private function contractsOf(Happened $happened): ?array
    {
        $about = $happened->data['project'] ?? [];
        $ids = array_values(array_unique([...($happened->projectId === null ? [] : [$happened->projectId]), ...(is_array($about) && array_is_list($about) ? Lists::strings($about) : [])]));

        return $ids === [] ? null : array_merge(...array_map(fn (array $o): array => array_column($o['contracts'], 'id'), array_values($this->projects->outline($ids))));
    }

    /**
     * By the clock and the public holidays of the company. The end is not part of it.
     *
     * @param  Condition  $c
     * @param  Field  $field
     * @return array{field: string, asked: string, value: string, holds: bool}
     */
    private function window(array $c, array $field, string $at): array
    {
        $local = CarbonImmutable::parse($at)->setTimezone($this->tenant->current()->timezone);
        $free = $this->holidays->isHoliday(null, $local->toDateString());
        $days = is_array($c['value']) ? $c['value'] : [];
        [$from, $to, $clock, $also] = [$c['from'] ?? '00:00', $c['to'] ?? '24:00', $local->format('H:i'), $c['holidays'] ?? false];
        $inside = in_array((string) $local->dayOfWeekIso, $days, true) && $clock >= $from && $clock < $to && ($also || ! $free);

        return [
            'field' => (string) __($field['label']),
            'asked' => (string) __($c['op'] === 'is' ? 'automation:op.inside' : 'automation:op.outside').' '.__($also ? 'automation:window_holidays' : 'automation:window', ['days' => self::named($days, $field), 'from' => $from, 'to' => $to]),
            'value' => self::named([(string) $local->dayOfWeekIso], $field).' '.$this->formats->for(null)->dateTime($local).($free ? ', '.__('automation:holiday') : ''),
            'holds' => $inside === ($c['op'] === 'is'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array{from: string, to: string, holidays: bool}
     */
    private static function hours(array $row, int $i): array
    {
        $time = fn (string $key): string => is_string($row[$key] ?? null) && preg_match('/^(([01]\d|2[0-3]):[0-5]\d|24:00)\z/', $row[$key]) === 1 ? $row[$key] : self::refuse("conditions.{$i}.{$key}", 'time');
        [$from, $to] = [$time('from'), $time('to')];
        // Until midnight.
        $to = $to === '00:00' ? '24:00' : $to;
        if ($from >= $to) {
            self::refuse("conditions.{$i}.to", 'time_order');
        }

        return ['from' => $from, 'to' => $to, 'holidays' => filter_var($row['holidays'] ?? false, FILTER_VALIDATE_BOOLEAN)];
    }

    private function said(string $value, ?string $currency): string
    {
        return $currency === null ? $this->number($value) : $this->formats->for(null)->money(Money::of($value, $currency)->getMinorAmount()->toInt(), $currency);
    }

    /**
     * @param  int|list<string>|array{minor: int, currency: string}  $is
     * @param  Field  $field
     */
    private function was(int|array $is, array $field): string
    {
        if (is_int($is)) {
            return $this->number((string) BigDecimal::of($is)->dividedBy($field['unit'] ?? 1, 2, RoundingMode::HalfUp));
        }

        return isset($is['minor'], $is['currency']) ? $this->formats->for(null)->money((int) $is['minor'], (string) $is['currency']) : self::named(Lists::strings($is), $field);
    }

    private function number(string $value): string
    {
        $number = BigDecimal::of($value)->strippedOfTrailingZeros();

        return $this->formats->for(null)->number($number->toFloat(), max(0, $number->getScale()));
    }

    /**
     * @param  list<string>  $values
     * @param  Field  $field
     */
    private static function named(array $values, array $field): string
    {
        $names = array_column($field['options'] ?? [], 'text', 'value');

        return $values === [] ? (string) __('automation:not_set') : implode(', ', array_map(fn (string $v): string => $names[$v] ?? (string) __('automation:gone'), $values));
    }

    /** @param array<string, scalar> $args */
    private static function refuse(string $field, string $why, array $args = []): never
    {
        throw ValidationException::withMessages([$field => __("automation:errors.{$why}", $args)]);
    }
}
