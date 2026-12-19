<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Symfony\Component\Yaml\Yaml;

/*
 * BL-023, security baseline 9: the workflows are checked on every run. Actions
 * are pinned to a full commit SHA, a workflow sets its permissions itself, and
 * no run script has a value of the event pasted into it (template injection):
 * such a value goes through `env:`.
 */

/** @return array<string, array<string, mixed>> */
function workflows(): array
{
    $files = glob(dirname(__DIR__, 2).'/.github/workflows/*.yml') ?: [];
    expect($files)->not->toBeEmpty();

    return array_combine(array_map('basename', $files), array_map(fn (string $f): array => Yaml::parseFile($f), $files));
}

it('pins every action to a full commit SHA', function (): void {
    foreach (workflows() as $file => $workflow) {
        foreach ($workflow['jobs'] as $name => $job) {
            $uses = array_filter(array_merge([(string) ($job['uses'] ?? '')], array_map(fn (array $s): string => (string) ($s['uses'] ?? ''), $job['steps'] ?? [])));
            foreach ($uses as $action) {
                if (str_starts_with($action, './') || str_starts_with($action, 'docker://')) {
                    continue;
                }
                expect($action)->toMatch('/@[0-9a-f]{40}$/', "{$file}, job {$name}: {$action} is not pinned to a commit.");
            }
        }
    }
});

it('sets the permissions of every workflow itself', function (): void {
    foreach (workflows() as $file => $workflow) {
        expect(array_key_exists('permissions', $workflow))->toBeTrue("{$file} has no top level permissions.");
    }
});

it('pastes no value of the event, the inputs, other steps or jobs into a run script', function (): void {
    foreach (workflows() as $file => $workflow) {
        foreach ($workflow['jobs'] as $name => $job) {
            foreach ($job['steps'] ?? [] as $step) {
                expect((string) ($step['run'] ?? ''))->not->toMatch('/\$\{\{\s*(github\.(?!token\b|sha\b|run_id\b|repository\b|workspace\b|event_name\b)|steps\.|needs\.|inputs\.|vars\.)/', "{$file}, job {$name}: a run script holds a value of the event; use env.");
            }
        }
    }
});

it('audits the dependencies of main every week, as nothing else runs on a push to main (BL-120)', function (): void {
    $audit = workflows()['audit.yml'];
    $on = $audit['on'] ?? $audit[true] ?? [];
    $script = implode("\n", array_map(fn (array $s): string => (string) ($s['run'] ?? ''), $audit['jobs']['audit']['steps']));

    expect($on)->toHaveKey('schedule')
        ->and($script)->toContain('composer audit')->toContain('npm audit');
});
