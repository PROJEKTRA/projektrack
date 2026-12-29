<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\Domain\Money\Amount;
use App\Models\User;
use App\Support\Lists;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Brick\Money\Money;
use Illuminate\Validation\ValidationException;

/**
 * What a rule can be tried on (S-2015): what happened in the last weeks, as far as the person may see it, or
 * values that are typed in. Nothing is done, sent or asked, and no run is kept.
 *
 * @phpstan-import-type Trigger from AutomationSource
 * @phpstan-import-type Content from Definition
 */
final readonly class Trials
{
    private const int OFFERED = 20;

    /** Events looked at for a list or a count: a page has to answer. */
    private const int LOOKED_AT = 1000;

    private const int MAX_TYPED = 300;

    public function __construct(private Engine $engine, private Definition $definition, private Conditions $conditions, private Automations $automations) {}

    /**
     * The last events a rule of this project could start on. What the person may not see is left out without a word.
     *
     * @return list<array{id: string, at: string, item: string|null, person: string|null, told: list<string>}>
     */
    public function events(string $trigger, ?string $projectId, User $user): array
    {
        $about = $this->definition->trigger($trigger);
        $found = [];
        if ($about === null) {
            return [];
        }
        foreach (Heard::query()->where('trigger', $trigger)->where('occurred_at', '>=', now()->subDays(Heard::KEEP_DAYS))->latest('id')->limit(self::LOOKED_AT)->lazy(100) as $heard) {
            $happened = $this->seen($heard, $about, $projectId, $user);
            if ($happened === null) {
                continue;
            }
            $found[] = [
                'id' => $heard->id, 'at' => $heard->occurred_at->toIso8601String(), 'item' => $this->engine->label($about, $happened, $user),
                'person' => $happened->actorId === null ? null : User::query()->find($happened->actorId)?->name, 'told' => $this->told($about, $happened),
            ];
            if (count($found) === self::OFFERED) {
                break;
            }
        }

        return $found;
    }

    /** One of those, for a trial. Another one looks like one that is gone. */
    public function event(string $id, string $trigger, ?string $projectId, User $user): Happened
    {
        $about = $this->definition->trigger($trigger) ?? abort(404);
        $heard = Heard::query()->where('trigger', $trigger)->find($id);

        return ($heard === null ? null : $this->seen($heard, $about, $projectId, $user)) ?? throw ValidationException::withMessages(['event' => __('automation:errors.event')]);
    }

    /**
     * Something that did not happen, from what a person typed.
     *
     * @param  array<array-key, mixed>  $given
     * @param  Trigger  $trigger
     */
    public function typed(array $given, array $trigger, ?string $itemId, ?string $projectId, User $user): Happened
    {
        $facts = [];
        foreach ($trigger['settings'] as $setting) {
            $value = is_array($given['facts'] ?? null) ? $given['facts'][$setting['key']] ?? '' : '';
            if (is_string($value) && $value !== '') {
                $facts[$setting['key']] = in_array($value, array_column($setting['options'] ?? [], 'value'), true) ? $value : throw ValidationException::withMessages(['given' => __('automation:errors.choice')]);
            }
        }
        $values = [];
        foreach ($trigger['values'] as $word) {
            $value = is_array($given['values'] ?? null) ? $given['values'][$word] ?? '' : '';
            $values[$word] = is_string($value) && $value !== '' ? mb_substr($value, 0, self::MAX_TYPED) : '?';
        }
        $data = [];
        $fields = array_column($this->conditions->own($trigger, $user, $projectId), null, 'key');
        foreach (is_array($given['data'] ?? null) ? $given['data'] : [] as $row) {
            $field = is_array($row) && is_string($row['field'] ?? null) ? $fields[$row['field']] ?? null : null;
            if ($field === null) {
                continue;
            }
            $value = $row['value'] ?? null;
            $options = array_column($field['options'] ?? [], 'value');
            if ($field['kind'] === 'choices') {
                $data[$field['key']] = array_values(array_intersect(Lists::strings(is_array($value) ? $value : []), $options));

                continue;
            }
            $text = is_scalar($value) ? str_replace(',', '.', trim((string) $value)) : '';
            $currency = $field['kind'] === 'money' && is_string($row['currency'] ?? null) && in_array($row['currency'], $options, true) ? $row['currency'] : null;
            if (preg_match(Amount::pattern($currency), $text) !== 1 || ($field['kind'] === 'money' && $currency === null)) {
                throw ValidationException::withMessages(['given' => __('automation:errors.decimal')]);
            }
            $data[$field['key']] = $currency === null ? BigDecimal::of($text)->multipliedBy($field['unit'] ?? 1)->toScale(0, RoundingMode::HalfUp)->toInt() : ['minor' => Money::of($text, $currency)->getMinorAmount()->toInt(), 'currency' => $currency];
        }

        return new Happened($trigger['key'], $itemId, $projectId, $user->id, $facts, $values, $data);
    }

    /**
     * How often the rule would have run in the last weeks, and to whom it would have written.
     *
     * @param  Content  $content  checked
     * @return array{ran: int, mails: int, contacts: int, looked_at: int, since: string|null, too_often: bool}
     */
    public function count(array $content, string $name, ?string $projectId, User $user): array
    {
        $about = $this->definition->trigger($content['trigger']) ?? abort(404);
        [$looked, $since, $at, $mails] = [0, null, [], []];
        foreach (Heard::query()->where('trigger', $about['key'])->where('occurred_at', '>=', now()->subDays(Heard::KEEP_DAYS))->latest('id')->limit(self::LOOKED_AT)->lazy(100) as $heard) {
            $happened = $this->seen($heard, $about, $projectId, $user);
            if ($happened === null) {
                continue;
            }
            $looked++;
            $since = $heard->occurred_at->toIso8601String();
            $trial = $this->engine->trial($content, $name, $projectId, $happened->itemId, $user, $happened);
            if ($trial['holds']) {
                $at[] = $heard->occurred_at->getTimestamp();
                array_push($mails, ...$trial['reached']);
            }
        }

        return ['ran' => count($at), 'mails' => count($mails), 'contacts' => count(array_unique($mails)), 'looked_at' => $looked, 'since' => $since, 'too_often' => self::busiest($at) >= Engine::RULE_PER_HOUR];
    }

    /** @param list<int> $at the newest first */
    private static function busiest(array $at): int
    {
        $most = $from = 0;
        foreach ($at as $i => $time) {
            while ($at[$from] - $time >= 3600) {
                $from++;
            }
            $most = max($most, $i - $from + 1);
        }

        return $most;
    }

    /**
     * What happened as a rule of this project would be told, or null when it is not for this rule or this person.
     *
     * @param  Trigger  $trigger
     */
    private function seen(Heard $heard, array $trigger, ?string $projectId, User $user): ?Happened
    {
        $happened = $heard->event();
        if ($happened === null || ($projectId !== null && ! in_array($projectId, Engine::touched($happened), true))) {
            return null;
        }
        $happened = $happened->in($projectId);
        if (! $this->definition->sees($trigger, $user, $happened->projectId)) {
            return null;
        }
        if ($trigger['items'] !== null && ($happened->itemId === null || $this->automations->source($trigger['items'])?->item($happened->itemId, $user) === null)) {
            return null;
        }

        return $happened;
    }

    /**
     * @param  Trigger  $trigger
     * @return list<string> what was told with it, in words
     */
    private function told(array $trigger, Happened $happened): array
    {
        $told = [];
        foreach ($trigger['settings'] as $setting) {
            $names = array_column($setting['options'] ?? [], 'text', 'value');
            $was = array_filter(array_map(fn (string $v): ?string => $names[$v] ?? null, Lists::strings((array) ($happened->facts[$setting['key']] ?? []))));
            if ($was !== []) {
                $told[] = __($setting['label']).': '.implode(', ', $was);
            }
        }
        foreach ($trigger['values'] as $word) {
            if (($happened->values[$word] ?? '') !== '') {
                $told[] = __("automation:word.{$word}").': '.mb_strimwidth($happened->values[$word], 0, 120, '...');
            }
        }

        return $told;
    }
}
