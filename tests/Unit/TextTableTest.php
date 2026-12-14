<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Support\TextTable;

it('keeps negative amounts as numbers in CSV and still defuses formulas', function () {
    $csv = TextTable::csv(['a', 'b', 'c', 'd'], [['-10000', '-1+2', '=1', "\n=1"]]);

    expect($csv)->toContain('"-10000";"\'-1+2";"\'=1";"\''."\n".'=1"');
});
