<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Symfony\Component\Yaml\Yaml;

/* S-1838: the validator for e-invoices asks for no password, so only the application reaches it. */

it('offers the validator only as the profile einvoice, on the internal network and without a published port', function () {
    $stack = Yaml::parseFile(base_path('deploy/docker/compose.yaml'));
    $validator = $stack['services']['validator'];

    expect($validator['profiles'])->toBe(['einvoice'])
        ->and($validator)->not->toHaveKey('ports')
        ->and($validator['networks'])->toBe(['backend'])->and($stack['networks']['backend']['internal'])->toBeTrue()
        ->and($validator['cap_drop'])->toBe(['ALL'])->and($validator)->not->toHaveKey('cap_add')
        ->and($validator['read_only'])->toBeTrue()->and($validator['user'])->toBe('10001:10001');
    foreach (['app', 'worker'] as $service) {
        expect($stack['services'][$service]['environment']['KOSIT_VALIDATOR_URL'])->toBe('${KOSIT_VALIDATOR_URL:-}')
            ->and($stack['services'][$service]['networks'])->toContain('backend');
    }
});
