<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Symfony\Component\Yaml\Yaml;

/*
 * What can be read off the Docker files without Docker (S-1949): the running stack is tested by tests/docker.
 */

/**
 * The images a file names without their digest, each with file and line. An image of a stage, of this repository or of
 * the registry of a test is none of others.
 *
 * @return list<string>
 */
function dockerLoose(string $name, string $text): array
{
    $loose = [];
    $stages = preg_match_all('/^FROM\s+\S+\s+AS\s+(\S+)/mi', $text, $all) > 0 ? $all[1] : [];
    foreach (explode("\n", $text) as $i => $line) {
        $words = [];
        if (preg_match('/^\s*#/', $line) === 1) {
            continue;
        }
        if (preg_match('/^\s*(?:-\s+)?image:\s*[\'"]?(\S+?)[\'"]?\s*$/', $line, $m) === 1 || preg_match('/^FROM\s+(?:--\S+\s+)*(\S+)/i', $line, $m) === 1 || preg_match('/^COPY\s.*--from=(\S+)/i', $line, $m) === 1) {
            // ${NAME:-image}: the image that is taken when .env names none.
            $words = [preg_replace('/^\$\{\w+:-(.+)\}$/', '$1', $m[1])];
        } elseif (preg_match('/docker (?:run|pull|create)\s|\w*IMAGE=/', $line) === 1) {
            // name:tag, as a word of a command; a right, a user, a folder and an address with a port are none.
            preg_match_all('~(?<=[\s=\'"])[a-z][a-z0-9_./-]*:[a-z0-9][\w.-]*(?:@sha256:[0-9a-f]{64})?(?=[\s\'"]|$)~', $line, $m);
            $words = array_diff($m[0], ['no-new-privileges:true']);
        }
        foreach ($words as $image) {
            if (preg_match('/@sha256:[0-9a-f]{64}$/', (string) $image) !== 1 && ! in_array($image, $stages, true) && preg_match('/^(projektrack:|\$\{PROJEKTRACK_IMAGE)/', (string) $image) !== 1) {
                $loose[] = $name.':'.($i + 1).' '.$image;
            }
        }
    }

    return $loose;
}

/** @return array<string, mixed> the services of a stack */
function dockerServices(string $file): array
{
    $stack = Yaml::parseFile(base_path($file));
    expect($stack)->toBeArray();

    return $stack['services'];
}

it('finds an image that is named by its tag only, and names the line (S-1949)', function () {
    $digest = '@sha256:'.str_repeat('a', 64);
    expect(dockerLoose('x', "services:\n  db:\n    image: \${DB_IMAGE:-mariadb:11.4}\n  a:\n    image: mariadb:11.4{$digest}\n"))->toBe(['x:3 mariadb:11.4'])
        ->and(dockerLoose('x', "FROM php:8.4-fpm-alpine AS base\nFROM base AS build\nCOPY --from=build /a /a\nCOPY --chmod=0755 --from=composer:2 /a /b\nFROM php:8{$digest}\n"))->toBe(['x:1 php:8.4-fpm-alpine', 'x:4 composer:2'])
        ->and(dockerLoose('x', "MAIL_IMAGE=axllent/mailpit:v1\ndocker run --rm --user 0:0 -v \"\$PWD:/data:ro\" -p 127.0.0.1:1:1 --security-opt no-new-privileges:true registry:2 sh\n# docker run a:1\ndocker run projektrack:ci"))->toBe(['x:1 axllent/mailpit:v1', 'x:2 registry:2']);
});

it('names every image with its digest (S-1949)', function () {
    $loose = [];
    foreach ([...glob(base_path('deploy/*/*')) ?: [], ...glob(base_path('tests/{docker,amp,release,dast}/*'), GLOB_BRACE) ?: [], ...glob(base_path('.github/workflows/*')) ?: []] as $path) {
        if (is_file($path)) {
            array_push($loose, ...dockerLoose(str_replace('\\', '/', substr($path, strlen(base_path()) + 1)), (string) file_get_contents($path)));
        }
    }
    expect($loose)->toBe([]);
});

it('gives every part of the stack limits that .env can change, and values without it (S-1949)', function (string $file) {
    foreach (dockerServices($file) as $name => $service) {
        expect($service)->toHaveKeys(['mem_limit', 'cpus', 'pids_limit'], $name)
            ->and($service['mem_limit'])->toMatch('/^\$\{[A-Z]+_MEMORY:-\d+[mg]\}$/', $name)
            ->and($service['cpus'])->toMatch('/^\$\{[A-Z]+_CPUS:-[12]\}$/', $name)
            ->and($service['pids_limit'])->toMatch('/^\$\{[A-Z]+_PIDS:-\d+\}$/', $name)
            ->and($service['security_opt'])->toBe(['no-new-privileges:true'], $name)
            ->and($service['cap_drop'])->toBe(['ALL'], $name);
    }
})->with(['deploy/docker/compose.yaml', 'deploy/edge/compose.yaml']);

it('runs database and cache without a right and with a file system that cannot be written (S-1949)', function () {
    $services = dockerServices('deploy/docker/compose.yaml');
    foreach (['db' => 'mysql', 'redis' => 'valkey'] as $name => $user) {
        expect($services[$name])->not->toHaveKey('cap_add')->and($services[$name]['read_only'])->toBeTrue()->and($services[$name]['user'])->toBe($user);
    }
});

it('defines the networks and volumes of a running stack as every release before, so nothing makes them anew (S-1950)', function () {
    // Compose keeps a hash of each: one key more, even with the value it has anyway, and an update takes the network away under the running parts.
    $stack = Yaml::parseFile(base_path('deploy/docker/compose.yaml'));
    expect($stack['networks'])->toBe([
        'frontend' => ['ipam' => ['config' => [['subnet' => '${PROJEKTRACK_SUBNET:?PROJEKTRACK_SUBNET is not set}', 'ip_range' => '${PROJEKTRACK_IP_RANGE:?PROJEKTRACK_IP_RANGE is not set}']]]],
        'backend' => ['internal' => true],
        'scan' => null,
    ])->and(array_filter($stack['volumes']))->toBe([])
        ->and(array_diff(['storage', 'snapshot', 'db', 'redis', 'clamav', 'caddy_data', 'caddy_config'], array_keys($stack['volumes'])))->toBe([]);
    $edge = Yaml::parseFile(base_path('deploy/edge/compose.yaml'));
    expect($edge['networks'])->toBe(['edge' => ['name' => 'edge', 'ipam' => ['config' => [['subnet' => '${EDGE_SUBNET:-172.31.250.0/24}', 'ip_range' => '${EDGE_IP_RANGE:-172.31.250.128/25}']]]]])
        ->and($edge['volumes'])->toBe(['data' => null, 'config' => null])
        ->and(Yaml::parseFile(base_path('deploy/docker/compose.edge.yaml'), Yaml::PARSE_CUSTOM_TAGS)['networks'])->toBe(['edge' => ['external' => true]]);
});

it('has IPv6 in a file of its own, which only COMPOSE_FILE brings in (S-1950)', function () {
    expect(Yaml::parseFile(base_path('deploy/docker/compose.ipv6.yaml')))->toBe(['networks' => ['frontend' => ['enable_ipv6' => true]]])
        ->and(Yaml::parseFile(base_path('deploy/edge/compose.ipv6.yaml')))->toBe(['networks' => ['edge' => ['enable_ipv6' => true]]]);
});

it('names every network a gateway can be on to the application and to the scheduler, which makes the system check (S-1950)', function () {
    $stack = dockerServices('deploy/docker/compose.yaml');
    $edge = Yaml::parseFile(base_path('deploy/docker/compose.edge.yaml'), Yaml::PARSE_CUSTOM_TAGS)['services'];
    foreach (['app', 'scheduler'] as $name) {
        // With IPv6 the gateway has an address of fc00::/7 too. Whoever has such visitors names the networks in .env.
        expect($stack[$name]['environment']['PROXY_NETWORKS'])->toBe('${PROXY_NETWORKS:-${PROJEKTRACK_SUBNET},fc00::/7}', $name)
            ->and($edge[$name]['environment']['PROXY_NETWORKS'] ?? null)->toBe('${PROXY_NETWORKS:-${PROJEKTRACK_SUBNET},${EDGE_SUBNET:-172.31.250.0/24},fc00::/7}', $name);
    }
});

it('lets the cache refuse what does not fit before the system ends it, and never drops a lock or a job (S-1949)', function () {
    $redis = dockerServices('deploy/docker/compose.yaml')['redis'];
    $command = implode(' ', $redis['command']);
    expect(preg_match('/--maxmemory \$\{REDIS_MAXMEMORY:-(\d+)mb\} --maxmemory-policy noeviction$/', $command, $most))->toBe(1)
        ->and(preg_match('/:-(\d+)m\}$/', $redis['mem_limit'], $limit))->toBe(1)
        // Writing its file anew can need as much again for a moment.
        ->and((int) $most[1] * 2)->toBeLessThanOrEqual((int) $limit[1]);
});

it('needs nothing new in the .env of an installation from before (S-1949, S-1950)', function () {
    preg_match_all('/\$\{(\w+):\?/', (string) file_get_contents(base_path('deploy/docker/compose.yaml')), $needed);
    expect(array_values(array_unique($needed[1])))->toEqualCanonicalizing(['PROJEKTRACK_IMAGE', 'APP_KEY', 'PROJEKTRACK_DOMAIN', 'DB_PASSWORD', 'DB_MIGRATOR_PASSWORD', 'REDIS_PASSWORD', 'PROXY_IP', 'ACME_EMAIL', 'BACKUP_AGE_RECIPIENT', 'BACKUP_HMAC_KEY', 'PROJEKTRACK_SUBNET', 'PROJEKTRACK_IP_RANGE']);
});

it('tests the database that is shipped, and looks at every image of the stack each week (S-1949)', function () {
    $images = [];
    foreach (['deploy/docker/compose.yaml', 'deploy/edge/compose.yaml'] as $file) {
        foreach (dockerServices($file) as $service) {
            if (preg_match('/^\$\{(\w+)_IMAGE:-(.+)\}$/', $service['image'], $m) === 1) {
                // Both proxies are the same image, so one look is enough.
                expect($images[$m[1]] ?? $m[2])->toBe($m[2]);
                $images[$m[1]] = $m[2];
            }
        }
    }
    $audit = Yaml::parseFile(base_path('.github/workflows/audit.yml'))['jobs']['images']['strategy']['matrix']['name'];
    expect($audit)->toEqualCanonicalizing(array_keys($images));
    preg_match_all('/mariadb:\S+/', (string) file_get_contents(base_path('.github/workflows/ci.yml')), $tested);
    expect(array_values(array_unique($tested[0])))->toBe([$images['MARIADB']]);
})->skip(fn (): bool => ! is_file(base_path('.github/workflows/audit.yml')), 'Needs the checks of the company');
