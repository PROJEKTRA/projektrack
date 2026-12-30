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
        ->and($services['app']['environment'])->toHaveKey('UPLOAD_CLAMD')
        ->and($services['app']['environment']['UPLOAD_CLAMD'])->toBe('${UPLOAD_CLAMD:-}');
});

it('puts every service that gets UPLOAD_CLAMD on the scan network, the worker and the scheduler too, and publishes nothing of it', function () {
    $services = composeFile()['services'];
    // The migration service only migrates and keeps to the internal network: it scans nothing.
    $reach = array_filter($services, fn (array $s, string $name): bool => array_key_exists('UPLOAD_CLAMD', $s['environment'] ?? []) && $name !== 'migrate', ARRAY_FILTER_USE_BOTH);

    expect(array_keys($reach))->toContain('app', 'worker', 'scheduler');
    foreach ($reach as $name => $service) {
        // The name in the array shows which service is missing.
        expect([$name => in_array('scan', $service['networks'] ?? [], true)])->toBe([$name => true])
            ->and($service)->not->toHaveKey('ports');
    }
    expect($services['migrate']['networks'])->toBe(['backend']);
});

it('keeps the scan database in a volume and the configuration read only', function () {
    $clamav = composeFile()['services']['clamav'];

    expect($clamav['volumes'])->toContain('clamav:/var/lib/clamav')
        ->and($clamav['volumes'])->toContain('./clamd.conf:/etc/clamav/clamd.conf:ro')
        ->and(composeFile()['volumes'])->toHaveKey('clamav');
});

it('drops every capability of the scanner but the few of its start, and takes no new privileges', function () {
    $clamav = composeFile()['services']['clamav'];

    expect($clamav['cap_drop'])->toBe(['ALL'])
        ->and($clamav['cap_add'] ?? [])->each->toBeIn(['CHOWN', 'DAC_OVERRIDE', 'FOWNER', 'SETGID', 'SETUID'])
        ->and($clamav['security_opt'])->toBe(['no-new-privileges:true']);
});

it('configures clamd to answer on 3310 and to call a file over its limits infected, not clean', function () {
    $conf = (string) file_get_contents(base_path('deploy/docker/clamd.conf'));

    expect($conf)->toContain("\nTCPSocket 3310\n")
        ->and($conf)->toContain("\nAlertExceedsMax yes\n")
        ->and($conf)->toContain("\nStreamMaxLength 26M\n");
});
