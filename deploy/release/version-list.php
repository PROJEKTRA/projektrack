<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

/*
 * Makes the list of versions and security notices (S-1876) from
 * versions-source.json and the release notes; version-list.sh signs it.
 *
 *   php version-list.php <source> <folder with the release notes> <target>
 */
[, $source, $notes, $target] = $argv + [null, '', '', ''];
$stop = function (string $why): never {
    fwrite(STDERR, "version-list: {$why}\n");
    exit(1);
};
$data = is_file($source) ? json_decode((string) file_get_contents($source), true) : null;
if (! is_array($data) || ! is_array($data['versions'] ?? null) || ! is_array($data['notices'] ?? [])) {
    $stop('the source is not readable.');
}
$is = fn (mixed $value, string $pattern): bool => is_string($value) && preg_match($pattern, $value) === 1;
$version = '/\A\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?\z/';

$versions = [];
foreach ($data['versions'] as $v) {
    if (! $is($v['version'] ?? null, $version) || ! $is($v['day'] ?? null, '/\A\d{4}-\d{2}-\d{2}\z/') || (isset($v['files']) && ! $is($v['files'], '#\Ahttps://[^\s?\#]+[^/\s?\#]\z#'))) {
        $stop('a version needs "version" (1.2.3) and "day" (2027-01-31), and "files" is an https address without a slash at the end: '.json_encode($v));
    }
    $texts = [];
    foreach (glob($notes.'/'.implode('.', array_slice(explode('.', $v['version']), 0, 2)).'/*.md') ?: [] as $file) {
        $texts[basename($file, '.md')] = (string) file_get_contents($file);
    }
    if (! isset($texts['en'])) {
        $stop("no release notes in English for {$v['version']}.");
    }
    $versions[] = ['version' => $v['version'], 'day' => $v['day'], 'notes' => $texts] + (isset($v['files']) ? ['files' => $v['files']] : []);
}

$notices = [];
foreach ($data['notices'] ?? [] as $n) {
    if (! $is($n['number'] ?? null, '/\A[A-Za-z0-9-]{1,40}\z/') || ! $is($n['severity'] ?? null, '/\A(low|medium|high|critical)\z/')
        || ! $is($n['before'] ?? null, $version) || ! $is($n['fixed_in'] ?? null, $version) || (isset($n['from']) && ! $is($n['from'], $version)) || ! $is($n['text']['en'] ?? null, '/\S/')) {
        $stop('a notice needs "number", "severity" (low, medium, high, critical), "before", "fixed_in" and "text" with "en": '.json_encode($n));
    }
    $notices[] = array_intersect_key($n, array_flip(['number', 'severity', 'from', 'before', 'fixed_in', 'text']));
}

$json = json_encode(['kind' => 'versions', 'made_at' => gmdate('Y-m-d\TH:i:s\Z'), 'versions' => $versions, 'notices' => $notices], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if (file_put_contents($target, $json) !== strlen($json)) {
    $stop('the list cannot be written.');
}
