<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Automation\Domain;

use App\Authorization\Permissions;
use App\Authorization\UserType;
use App\Automation\Automations;
use App\Automation\AutomationSource;
use App\Automation\Happened;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Validation\ValidationException;

/**
 * Checks what a rule says before it is kept: only known triggers and steps,
 * only choices its owner has, only words its texts can fill in.
 *
 * @phpstan-import-type Trigger from AutomationSource
 * @phpstan-import-type Action from AutomationSource
 * @phpstan-import-type Setting from AutomationSource
 * @phpstan-import-type Option from AutomationSource
 * @phpstan-import-type Step from AutomationSource
 * @phpstan-import-type Condition from AutomationSource
 *
 * @phpstan-type Content array{trigger: string, on: array<string, mixed>, query: string, conditions?: list<Condition>, steps: list<Step>}
 */
final class Definition
{
    public const int MAX_STEPS = 20;

    private const int MAX_DEPTH = 3;

    /** Words every text may use: the name of the rule, who set it off, and the day. */
    public const array WORDS = ['rule', 'person', 'today'];

    private const string WORD = '/\{\{\s*([a-z_.]+)\s*\}\}/';

    private int $count = 0;

    /** @var list<string> words that steps before the one checked now have kept */
    private array $kept = [];

    public function __construct(private readonly Automations $automations, private readonly Permissions $permissions, private readonly Conditions $conditions) {}

    /** @return list<Trigger> those the person may use */
    public function triggers(User $user, ?string $projectId): array
    {
        $found = [];
        foreach ($this->automations->sources() as $source) {
            array_push($found, ...array_filter($source->triggers(), fn (array $t): bool => $this->sees($t, $user, $projectId)));
        }

        return array_map(fn (array $t): array => [...$t, 'settings' => array_map(fn (array $s): array => isset($s['options']) ? [...$s, 'options' => self::here($s['options'], $projectId)] : $s, $t['settings'])], $found);
    }

    /**
     * Without what belongs to other projects only.
     *
     * @param  list<Option>  $options
     * @return list<Option>
     */
    private static function here(array $options, ?string $projectId): array
    {
        return array_values(array_map(fn (array $o): array => ['value' => $o['value'], 'text' => $o['text']], array_filter($options, fn (array $o): bool => $projectId === null || ! isset($o['projects']) || in_array($projectId, $o['projects'], true))));
    }

    /**
     * Whether a person may learn what the trigger tells: the right it names and any others it asks as well.
     *
     * @param  Trigger  $trigger
     */
    public function sees(array $trigger, User $user, ?string $projectId): bool
    {
        return array_all([$trigger['permission'], ...($trigger['also'] ?? [])], fn (string $right): bool => ($right === 'automation.manage' && $user->user_type === UserType::Service) || $this->permissions->allows($user, $right, $projectId));
    }

    /**
     * Whether a person may read what a rule wrote about something. A clock or a hook tells nothing of a record; the
     * right it asks for is the one to make rules.
     */
    public function shows(string $trigger, ?string $itemId, User $user, ?string $projectId): bool
    {
        $about = $this->trigger($trigger);
        if ($about === null || ($about['permission'] !== 'automation.manage' && ! $this->sees($about, $user, $projectId))) {
            return false;
        }

        return $about['items'] === null || $itemId === null || $this->automations->source($about['items'])?->item($itemId, $user) !== null;
    }

    /** What happened as a person may know it: without words that tell of what another rule started on, where that is not theirs to see. */
    public function told(Happened $happened, User $user): Happened
    {
        $about = $happened->about;

        return $about === null || $this->shows($about['trigger'], $about['item'], $user, $happened->projectId) ? $happened
            : $happened->saying([...$happened->values, ...array_fill_keys($about['words'], '')]);
    }

    /**
     * Whether a person may know what the conditions of a rule ask: who does not may neither read them nor the
     * runs, because "done" would answer them.
     *
     * @param  Content  $content
     */
    public function knows(array $content, User $user, ?string $projectId): bool
    {
        $asked = array_column($content['conditions'] ?? [], 'field');
        if ($asked === []) {
            return true;
        }
        $trigger = array_find($this->triggers($user, $projectId), fn (array $t): bool => $t['key'] === $content['trigger']);

        return $trigger !== null && array_diff($asked, array_column($this->conditions->fields($trigger, $user, $projectId, $asked), 'key')) === [];
    }

    /** @return Trigger|null */
    public function trigger(string $key): ?array
    {
        return array_find($this->automations->source(explode('.', $key)[0])?->triggers() ?? [], fn (array $t): bool => $t['key'] === $key);
    }

    /** @return list<Action> */
    public function actions(User $user, ?string $projectId): array
    {
        $found = [];
        foreach ($this->automations->sources() as $source) {
            array_push($found, ...$source->actions($user, $projectId));
        }

        return $found;
    }

    /**
     * @param  Trigger  $trigger
     * @return list<string> words a text may use
     */
    public function words(array $trigger): array
    {
        $answers = [];
        foreach ($this->automations->sources() as $source) {
            array_push($answers, ...$source->answers());
        }

        return array_values(array_unique([...self::WORDS, ...$answers, ...$trigger['values'], ...($trigger['items'] === null ? [] : $this->automations->source($trigger['items'])?->words() ?? [])]));
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return Content
     *
     * @throws ValidationException
     */
    public function check(array $given, User $user, ?string $projectId): array
    {
        $this->count = 0;
        $this->kept = [];
        $key = is_string($given['trigger'] ?? null) ? $given['trigger'] : '';
        $trigger = array_find($this->triggers($user, $projectId), fn (array $t): bool => $t['key'] === $key) ?? self::refuse('trigger', 'trigger');
        $query = is_string($given['query'] ?? null) ? trim($given['query']) : '';
        if ($trigger['items'] === null) {
            $query = '';
        } else {
            $this->query($query, $trigger, $user, $projectId, 'query');
        }
        $conditions = $this->conditions->check($given['conditions'] ?? [], $trigger, $user, $projectId);
        $on = $this->settings($trigger['settings'], $given['on'] ?? [], 'on', $trigger, [], $user, $projectId, 1);
        $steps = $this->steps($given['steps'] ?? null, 'steps', $trigger, $this->actions($user, $projectId), $user, $projectId, 1);
        if ($steps === []) {
            self::refuse('steps', 'no_steps');
        }

        return ['trigger' => $key, 'on' => $on, 'query' => $query, 'conditions' => $conditions, 'steps' => $steps];
    }

    /**
     * @param  Trigger  $trigger
     * @param  list<Action>  $actions
     * @return list<Step>
     */
    private function steps(mixed $given, string $path, array $trigger, array $actions, User $user, ?string $projectId, int $depth): array
    {
        if (! is_array($given) || ! array_is_list($given)) {
            return [];
        }
        if ($depth > self::MAX_DEPTH) {
            self::refuse($path, 'deep', ['limit' => self::MAX_DEPTH]);
        }
        $steps = [];
        foreach ($given as $i => $step) {
            if (++$this->count > self::MAX_STEPS) {
                self::refuse('steps', 'many_steps', ['limit' => self::MAX_STEPS]);
            }
            $do = is_array($step) && is_string($step['do'] ?? null) ? $step['do'] : '';
            $action = array_find($actions, fn (array $a): bool => $a['key'] === $do && ($a['items'] === null || $a['items'] === $trigger['items'])) ?? self::refuse("{$path}.{$i}.do", 'action');
            $settings = $this->settings($action['settings'], is_array($step) ? $step['settings'] ?? [] : [], "{$path}.{$i}.settings", $trigger, $actions, $user, $projectId, $depth);
            $wrong = $this->automations->source(explode('.', $do)[0])?->wrong($do, $settings);
            if ($wrong !== null) {
                throw ValidationException::withMessages(["{$path}.{$i}.settings.{$wrong[0]}" => $wrong[1]]);
            }
            $name = $this->automations->source(explode('.', $do)[0])?->keeps($do, $settings);
            if ($name !== null) {
                $this->kept[] = "kept.{$name}";
            }
            $steps[] = ['do' => $do, 'settings' => $settings];
        }

        return $steps;
    }

    /**
     * @param  list<Setting>  $known
     * @param  Trigger  $trigger
     * @param  list<Action>  $actions
     * @return array<string, mixed>
     */
    private function settings(array $known, mixed $given, string $path, array $trigger, array $actions, User $user, ?string $projectId, int $depth): array
    {
        $given = is_array($given) ? $given : [];
        $values = [];
        foreach ($known as $setting) {
            $at = "{$path}.{$setting['key']}";
            $raw = $given[$setting['key']] ?? null;
            if (isset($setting['when']) && ! in_array($values[$setting['when'][0]] ?? '', $setting['when'][1], true)) {
                // Not asked for with what was chosen before it.
                $values[$setting['key']] = in_array($setting['kind'], ['choices', 'steps', 'list'], true) ? [] : '';

                continue;
            }
            if ($setting['kind'] === 'list') {
                $rows = is_array($raw) ? array_values($raw) : [];
                if (count($rows) > ($setting['max'] ?? 1)) {
                    self::refuse($at, 'many_entries', ['limit' => $setting['max'] ?? 1]);
                }
                /** @var list<Setting> $each */
                $each = $setting['each'] ?? [];
                $values[$setting['key']] = array_map(fn (int $i): array => $this->settings($each, $rows[$i], "{$at}.{$i}", $trigger, $actions, $user, $projectId, $depth), array_keys($rows));

                continue;
            }
            if ($setting['kind'] === 'steps') {
                $values[$setting['key']] = $this->steps($raw ?? [], $at, $trigger, $actions, $user, $projectId, $depth + 1);

                continue;
            }
            if ($setting['kind'] === 'choices') {
                $allowed = array_column($setting['options'] ?? [], 'value');
                $value = array_values(array_unique(array_filter(is_array($raw) ? $raw : [], is_string(...))));
                if (array_diff($value, $allowed) !== [] || ($setting['required'] && $value === [])) {
                    self::refuse($at, 'choice');
                }
                $values[$setting['key']] = $value;

                continue;
            }
            $value = is_scalar($raw) ? trim((string) $raw) : '';
            if ($value === '') {
                if ($setting['required']) {
                    self::refuse($at, 'missing');
                }
                $values[$setting['key']] = '';

                continue;
            }
            match ($setting['kind']) {
                'choice' => in_array($value, array_column($setting['options'] ?? [], 'value'), true) ?: self::refuse($at, 'choice'),
                'number' => preg_match('/^-?\d{1,4}\z/', $value) === 1 ?: self::refuse($at, 'number'),
                'decimal' => preg_match('/^-?\d{1,14}([.,]\d{1,4})?\z/', $value) === 1 ?: self::refuse($at, 'decimal'),
                'query' => $this->query($value, $trigger, $user, $projectId, $at),
                'text', 'amount' => $this->text($value, 255, $trigger, $at, $setting['words'] ?? true),
                default => $this->text($value, 5000, $trigger, $at),
            };
            $range = $setting['range'] ?? null;
            if ($range !== null) {
                $number = BigDecimal::of(str_replace(',', '.', $value));
                if ($number->isLessThan($range['min']) || $number->isGreaterThan($range['max']) || $number->strippedOfTrailingZeros()->getScale() > $range['digits']) {
                    throw ValidationException::withMessages([$at => __($range['error'])]);
                }
            }
            $values[$setting['key']] = $setting['kind'] === 'amount' ? str_replace(',', '.', $value) : $value;
        }

        return $values;
    }

    /**
     * What a rule saved earlier says that cannot be taken like this any more, by its place as check() names it (S-1944).
     *
     * @param  array<mixed>  $steps
     * @return array<string, string>
     */
    public function wrong(array $steps, string $path = 'steps'): array
    {
        $found = [];
        foreach ($steps as $i => $step) {
            $do = is_array($step) && is_string($step['do'] ?? null) ? $step['do'] : '';
            /** @var array<string, mixed> $settings */
            $settings = is_array($step) && is_array($step['settings'] ?? null) ? $step['settings'] : [];
            $wrong = $this->automations->source(explode('.', $do)[0])?->wrong($do, $settings);
            if ($wrong !== null) {
                $found["{$path}.{$i}.settings.{$wrong[0]}"] = $wrong[1];
            }
            foreach ($settings as $key => $value) {
                $found += is_array($value) ? $this->wrong($value, "{$path}.{$i}.settings.{$key}") : [];
            }
        }

        return $found;
    }

    /** @param Trigger $trigger */
    private function query(string $query, array $trigger, User $user, ?string $projectId, string $path): void
    {
        if ($query === '' || $trigger['items'] === null) {
            return;
        }
        try {
            $this->automations->source($trigger['items'])?->find($query, $user, $projectId, null, 1);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages([$path => $e->validator->errors()->first()]);
        }
    }

    /** @param Trigger $trigger */
    private function text(string $text, int $limit, array $trigger, string $path, bool $words = true): void
    {
        if (mb_strlen($text) > $limit) {
            self::refuse($path, 'long', ['limit' => $limit]);
        }
        $used = self::used($text);
        if (! $words && $used !== []) {
            self::refuse($path, 'no_words');
        }
        $unknown = array_diff($used, $this->words($trigger), $this->kept);
        if ($unknown !== []) {
            self::refuse($path, 'word', ['word' => (string) reset($unknown)]);
        }
    }

    /** @return list<string> the words a text fills in */
    public static function used(string $text): array
    {
        preg_match_all(self::WORD, $text, $found);

        return $found[1];
    }

    /** @param array<string, string> $values */
    public static function fill(string $text, array $values): string
    {
        return (string) preg_replace_callback(self::WORD, fn (array $m): string => $values[$m[1]] ?? '', $text);
    }

    /** @param array<string, scalar> $args */
    private static function refuse(string $field, string $why, array $args = []): never
    {
        throw ValidationException::withMessages([$field => __("automation:errors.{$why}", $args)]);
    }
}
