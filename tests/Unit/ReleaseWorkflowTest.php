<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Symfony\Component\Yaml\Yaml;

/*
 * QA-28: the release build of v0.11.0 failed because the image job wrote its
 * SBOM to dist/ on a fresh runner where no dist/ existed. Every job that writes
 * to dist/ creates it first.
 */

it('creates dist/ before any step of a release job writes into it', function (): void {
    $workflow = Yaml::parseFile(dirname(__DIR__, 2).'/.github/workflows/release.yml');

    foreach ($workflow['jobs'] as $name => $job) {
        $created = false;
        foreach ($job['steps'] ?? [] as $step) {
            $run = (string) ($step['run'] ?? '');
            if (str_contains($run, 'mkdir -p dist') || str_contains($run, 'build-zip.sh "$VERSION" dist')
                || ($step['with']['path'] ?? null) === 'dist' && str_contains((string) ($step['uses'] ?? ''), 'download-artifact')) {
                $created = true;
            }
            $output = (string) ($step['with']['output-file'] ?? '');
            if (str_starts_with($output, 'dist/') || preg_match('/>\s*"?dist\//', $run) === 1) {
                expect($created)->toBeTrue("Job {$name} writes to dist/ before creating it.");
            }
        }
    }
});
