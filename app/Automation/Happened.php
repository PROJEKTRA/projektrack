<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Automation;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * Something rules can start on. Modules raise it after the change; nobody
 * listens while the automation module is off.
 *
 * @phpstan-type Facts array<string, string|list<string>>
 * @phpstan-type Data array<string, int|list<string>|array{minor: int, currency: string}>
 * @phpstan-type About array{trigger: string, item: string|null, words: list<string>}
 */
final readonly class Happened implements ShouldDispatchAfterCommit
{
    /** When it happened, in UTC: a rule may start later, but asks about this time (S-1888). */
    public string $at;

    /**
     * @param  string  $trigger  key as the source declares it, for example "work.created"
     * @param  Facts  $facts  what the settings of a trigger are compared with
     * @param  array<string, string>  $values  words for the texts of a rule, when there is no item to ask
     * @param  Data  $data  what conditions ask for; never leaves the company, unlike the facts
     * @param  array<string, array{data: Data, values: array<string, string>}>  $parts  for each project it touches, what the rules of that project are told instead
     * @param  About|null  $about  where some of the words tell of what another rule started on: only who may see that is told them
     */
    public function __construct(
        public string $trigger,
        public ?string $itemId = null,
        public ?string $projectId = null,
        public ?string $actorId = null,
        public array $facts = [],
        public array $values = [],
        public array $data = [],
        public array $parts = [],
        ?string $at = null,
        public ?array $about = null,
    ) {
        $this->at = $at ?? now()->utc()->toIso8601String();
    }

    /** The same as the rules of a project are told. */
    public function in(?string $projectId): self
    {
        $part = $projectId === null ? null : $this->parts[$projectId] ?? null;

        return $part === null ? $this : new self($this->trigger, $this->itemId, $projectId, $this->actorId, $this->facts, [...$this->values, ...$part['values']], [...$this->data, ...$part['data']], at: $this->at, about: $this->about);
    }

    /**
     * The same with other words, that tell of nothing else.
     *
     * @param  array<string, string>  $values
     */
    public function saying(array $values): self
    {
        return new self($this->trigger, $this->itemId, $this->projectId, $this->actorId, $this->facts, $values, $this->data, $this->parts, $this->at);
    }

    /**
     * What was queued before an update may lack what came with it.
     *
     * @param  array{trigger: string, itemId: string|null, projectId: string|null, actorId: string|null, facts: Facts, values: array<string, string>, data?: Data, parts?: array<string, array{data: Data, values: array<string, string>}>, at?: string, about?: About|null}  $kept
     */
    public function __unserialize(array $kept): void
    {
        $this->__construct(...$kept);
    }
}
