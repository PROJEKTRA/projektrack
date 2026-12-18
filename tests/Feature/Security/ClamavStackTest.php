<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Symfony\Component\Yaml\Yaml;

/*
 * BL-010: the virus scanner of the Docker stack is optional (profile "scan"), reachable only from the
 * application, and set to refuse what it could not scan to the end.
 */

function composeFile(): array
{
    return Yaml::parseFile(base_path('deploy/docker/compose.yaml'));
}

it('offers ClamAV only as the profile scan, on its own network and without a published port', function () {
    $services = composeFile()['services'];

    expect($services['clamav']['profiles'])->toBe(['scan'])
        ->and($services['clamav'])->not->toHaveKey('ports')
        ->and($services['clamav']['networks'])->toBe(['scan'])
        ->and($services['clamav']['image'])->toContain('clamav/clamav')
        ->and($services['app']['networks'])->toContain('scan')
        ->and($services['worker']['networks'])->not->toContain('scan')
        ->and($services['app']['environment'])->toHaveKey('UPLOAD_CLAMD')
        ->and($services['app']['environment']['UPLOAD_CLAMD'])->toBe('${UPLOAD_CLAMD:-}');
});

it('keeps the scan database in a volume and the configuration read only', function () {
    $clamav = composeFile()['services']['clamav'];

    expect($clamav['volumes'])->toContain('clamav:/var/lib/clamav')
        ->and($clamav['volumes'])->toContain('./clamd.conf:/etc/clamav/clamd.conf:ro')
        ->and(composeFile()['volumes'])->toHaveKey('clamav');
});

it('configures clamd to answer on 3310 and to call a file over its limits infected, not clean', function () {
    $conf = (string) file_get_contents(base_path('deploy/docker/clamd.conf'));

    expect($conf)->toContain("\nTCPSocket 3310\n")
        ->and($conf)->toContain("\nAlertExceedsMax yes\n")
        ->and($conf)->toContain("\nStreamMaxLength 26M\n");
});
