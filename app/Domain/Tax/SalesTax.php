<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Domain\Tax;

/**
 * What the place of a customer means for US sales tax (PRD-US-02). Plain
 * values, no database; who sells looks the place up.
 */
final readonly class SalesTax
{
    /**
     * @param  string  $state  two letters
     * @param  bool  $nexus  the seller has to collect in this state
     * @param  bool  $services  the state taxes services
     * @param  list<array{name: string, level: string, rate_ppm: int}>  $parts  state, county, city and special districts
     * @param  bool  $certificate  a valid exemption certificate of the customer is on file
     */
    public function __construct(
        public string $state,
        public bool $nexus,
        public bool $services,
        public array $parts,
        public bool $certificate,
    ) {}

    public function ratePpm(): int
    {
        return array_sum(array_column($this->parts, 'rate_ppm'));
    }
}
