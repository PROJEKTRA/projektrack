<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Ai;

/**
 * One thing a module asks AI for (ADR-0009). Its name and its instructions
 * are strings, so every company can change them per language.
 *
 * "{module}:ai.{name}" is the label, "{module}:ai.{name}_hint" says what it
 * does and "{module}:ai.{name}_prompt" instructs the model.
 */
final readonly class UseCase
{
    /** Kinds of data an administrator allows one by one. */
    public const array CATEGORIES = ['texts', 'customers', 'hours', 'rules', 'commands', 'documents', 'pictures'];

    public string $module;

    private string $name;

    /**
     * @param  string  $key  "module.name"; kept in the settings of companies, so it never changes
     * @param  'internal'|'customer'|'financial'  $risk  what is not internal always waits for a person
     * @param  list<string>  $required  categories it cannot work without
     * @param  list<string>  $optional  categories it works better with
     * @param  bool  $fields  the answer is a JSON object instead of a text
     * @param  bool  $copies  it copies what stands in the material, in the language of the material
     */
    public function __construct(public string $key, public string $risk, public array $required, public array $optional = [], public bool $fields = false, public bool $copies = false)
    {
        [$this->module, $this->name] = explode('.', $key, 2);
    }

    public function label(): string
    {
        return "{$this->module}:ai.{$this->name}";
    }
}
