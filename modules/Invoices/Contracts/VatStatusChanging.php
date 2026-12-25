<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Contracts;

/**
 * The company gets another VAT status from a day on (S-1787). A listener names what was made with the old
 * one although its service lies on or after that day; the person confirms these before anything is saved.
 */
final class VatStatusChanging
{
    /** @var list<string> */
    public array $affected = [];

    public function __construct(public readonly string $from, public readonly string $status) {}
}
