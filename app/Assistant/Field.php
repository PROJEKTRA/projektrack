<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Assistant;

use JsonSerializable;

/**
 * One field of a proposed form. Its name is the one the action checks, so a
 * refusal finds its field.
 *
 * @phpstan-type Option array{value: string, text: string}
 */
final class Field implements JsonSerializable
{
    /** Where in the document the value is from; null for a typed command (S-1864). */
    public ?string $source = null;

    /** What the person has to know about this one value. */
    public ?string $note = null;

    /**
     * @param  'text'|'long'|'day'|'time'|'amount'|'duration'|'country'|'choice'|'yes'|'lines'  $kind
     * @param  string  $label  id of its string
     * @param  list<Option>  $options
     * @param  string|null  $by  name of the choice its options hang on
     * @param  array<string, list<Option>>  $optionsBy  the options for each value of that choice
     */
    private function __construct(
        public readonly string $name, public readonly string $kind, public readonly string $label, public readonly mixed $value,
        public readonly bool $required, public readonly array $options = [], public readonly ?string $by = null, public readonly array $optionsBy = [],
    ) {}

    /** @param 'text'|'long'|'day'|'time'|'amount'|'duration'|'country' $kind "duration" is in minutes, "country" two letters */
    public static function of(string $name, string $label, ?string $value, bool $required = false, string $kind = 'text'): self
    {
        return new self($name, $kind, $label, $value, $required);
    }

    public static function yes(string $name, string $label, bool $value): self
    {
        return new self($name, 'yes', $label, $value, false);
    }

    /**
     * Several matches are never decided for the person: only a single one is chosen.
     *
     * @param  list<Option>  $options
     */
    public static function choice(string $name, string $label, array $options, bool $required = true, ?string $value = null): self
    {
        return new self($name, 'choice', $label, $value ?? ($required && count($options) === 1 ? $options[0]['value'] : null), $required, $options);
    }

    /**
     * What is stored beside what was said: it stays unless the person takes the other; null when both are the same.
     *
     * @param  bool  $fill  where nothing is stored, what was said is chosen
     */
    public static function change(string $name, string $label, string $said, string $kept, bool $fill = true): ?self
    {
        $plain = fn (string $text): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
        if ($plain($said) === $plain($kept)) {
            return null;
        }

        return self::choice($name, $label, [
            ...($kept === '' ? [] : [['value' => $kept, 'text' => (string) __('core:assistant.keep', ['value' => $kept])]]),
            ['value' => $said, 'text' => (string) __('core:assistant.take', ['value' => $said])],
        ], $kept !== '', $kept !== '' ? $kept : ($fill ? $said : null));
    }

    /** Says where in the document it is from. */
    public function from(Given $given, string $key): self
    {
        $this->source = $given->source($key);
        if ($given->doubt($key) !== null) {
            $this->note ??= (string) __('core:assistant.unsure');
        }

        return $this;
    }

    /** @param array<string, list<Option>> $optionsBy */
    public static function choiceBy(string $name, string $label, string $by, array $optionsBy, bool $required = true): self
    {
        return new self($name, 'choice', $label, null, $required, [], $by, $optionsBy);
    }

    /**
     * @param  list<array<string, string|null>>  $lines  description, quantity, unit, price
     * @param  list<Option>  $units
     */
    public static function lines(string $name, string $label, array $lines, array $units): self
    {
        return new self($name, 'lines', $label, $lines, true, $units);
    }

    /**
     * Options of words the program knows, such as "highest" and "high".
     *
     * @param  list<string>  $keys
     * @return list<Option>
     */
    public static function words(string $prefix, array $keys): array
    {
        return array_map(fn (string $key): array => ['value' => $key, 'text' => (string) __("{$prefix}{$key}")], $keys);
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'name' => $this->name, 'kind' => $this->kind, 'label' => __($this->label), 'value' => $this->value, 'required' => $this->required, 'options' => $this->options,
            'by' => $this->by, 'options_by' => (object) $this->optionsBy, 'source' => $this->source, 'note' => $this->note,
        ];
    }
}
