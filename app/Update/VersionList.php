<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use App\Doctor\CheckResults;
use App\Release\ReleaseVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * The versions of the program and the security notices (S-1876), in one file
 * signed with the key of the releases. It is asked for once a day where the
 * operator switched that on, or put into storage/releases by hand; both are
 * read in the same way, and nothing of it counts before the signature fits.
 *
 * @phpstan-type Version array{version: string, day: string, notes: array<string, string>, files: string|null}
 * @phpstan-type Notice array{number: string, severity: string, from: string|null, before: string, fixed_in: string, text: array<string, string>}
 * @phpstan-type Listed array{made_at: string, versions: list<Version>, notices: list<Notice>}
 */
final class VersionList
{
    public const string FILE = 'versions.json';

    /** Set by the page; the scheduler asks within a minute. */
    public const string REQUESTED_KEY = 'update.look.requested';

    /** With a list older than this nothing is said to be well; the maker signs a fresh one at least every week. */
    public const int SILENT_DAYS = 14;

    public const string VERSION = '/\A\d+\.\d+\.\d+(-[0-9A-Za-z.]+)?\z/';

    private const string SWITCH = 'update.look';

    private const string STATE = 'update.list';

    public const int MAX_BYTES = 2_097_152;

    public function __construct(
        private readonly CheckResults $results,
        private readonly Factory $http,
    ) {}

    public static function folder(): string
    {
        return storage_path('releases');
    }

    public function on(): bool
    {
        return ($this->results->get(self::SWITCH)['result']['on'] ?? false) === true;
    }

    public function switch(bool $on): void
    {
        $this->results->put(self::SWITCH, ['on' => $on]);
    }

    /** Whether this installation knows an address to ask; only one that nobody on the way can read or change. */
    public function possible(): bool
    {
        return str_starts_with(config()->string('release.list_url'), 'https://');
    }

    /**
     * Asks for the file and keeps it when it is genuine and not older than
     * the one before. The request is the same from every installation.
     */
    public function fetch(): void
    {
        if (! $this->on() || ! $this->possible()) {
            return;
        }
        $state = $this->state();
        try {
            [$json, $signature] = array_map($this->get(...), [config()->string('release.list_url'), config()->string('release.list_url').'.sig']);
            ['list' => $list, 'problem' => $problem] = $this->check($json, $signature, $state['made_at']);
            if ($list !== null) {
                File::ensureDirectoryExists(self::folder(), 0700);
                File::replace(self::folder().'/'.self::FILE, $json);
                File::replace(self::folder().'/'.self::FILE.'.sig', $signature);
                $state = ['made_at' => $list['made_at']] + $state;
            }
        } catch (Throwable) {
            $problem = 'silent';
        }
        $this->results->put(self::STATE, ['problem' => $problem] + $state);
    }

    /**
     * What stands in the folder now.
     *
     * @return array{list: Listed|null, problem: string|null}
     */
    public function read(): array
    {
        $file = self::folder().'/'.self::FILE;
        if (! is_file($file)) {
            return ['list' => null, 'problem' => null];
        }
        if (filesize($file) > self::MAX_BYTES) {
            return ['list' => null, 'problem' => 'broken'];
        }
        $state = $this->state();
        $read = $this->check((string) file_get_contents($file), (string) @file_get_contents($file.'.sig', length: self::MAX_BYTES), $state['made_at']);
        if ($read['list'] !== null && $read['list']['made_at'] !== $state['made_at']) {
            $this->results->put(self::STATE, ['made_at' => $read['list']['made_at']] + $state);
        }

        return $read;
    }

    /** @return array{made_at: string|null, problem: string|null, told: list<string>} */
    public function state(): array
    {
        $kept = $this->results->get(self::STATE)['result'] ?? [];
        $text = fn (string $key): ?string => is_string($kept[$key] ?? null) ? $kept[$key] : null;

        return [
            'made_at' => $text('made_at'),
            'problem' => $text('problem'),
            'told' => array_values(array_filter(is_array($kept['told'] ?? null) ? $kept['told'] : [], is_string(...))),
        ];
    }

    /** @param list<string> $numbers of notices the administrators have been told of */
    public function told(array $numbers): void
    {
        $this->results->put(self::STATE, ['told' => array_values(array_unique([...$this->state()['told'], ...$numbers]))] + $this->state());
    }

    /**
     * The versions after the one that runs, newest first.
     *
     * @param  Listed  $list
     * @return list<Version>
     */
    public function newer(array $list): array
    {
        $versions = array_values(array_filter($list['versions'], fn (array $v): bool => version_compare($v['version'], config()->string('app.version'), '>')));
        usort($versions, fn (array $a, array $b): int => version_compare($b['version'], $a['version']));

        return $versions;
    }

    /**
     * The notices the version that runs is concerned by, the worst first.
     *
     * @param  Listed  $list
     * @return list<Notice>
     */
    public function open(array $list): array
    {
        $mine = config()->string('app.version');
        $notices = array_values(array_filter($list['notices'], fn (array $n): bool => version_compare($mine, $n['before'], '<') && ($n['from'] === null || version_compare($mine, $n['from'], '>='))));
        usort($notices, fn (array $a, array $b): int => [self::critical($b), $a['number']] <=> [self::critical($a), $b['number']]);

        return $notices;
    }

    /** @param Notice $notice */
    public static function critical(array $notice): bool
    {
        return in_array($notice['severity'], ['high', 'critical'], true);
    }

    /**
     * The state of what is known: the day the maker made the list, not the day somebody sent it. Who sends an
     * old one again and again hides nothing with it. Null when nothing was ever known.
     *
     * @param  Listed|null  $list
     */
    public function knownAt(?array $list): ?CarbonImmutable
    {
        return $list === null ? null : CarbonImmutable::parse($list['made_at']);
    }

    public static function silent(?CarbonImmutable $knownAt): bool
    {
        return $knownAt === null || $knownAt->addDays(self::SILENT_DAYS)->isPast();
    }

    /** @return array{list: Listed|null, problem: string|null} */
    private function check(string $json, string $signature, ?string $seen): array
    {
        $keys = config('release.public_keys');
        if (! (new ReleaseVerifier(is_array($keys) ? array_values(array_filter($keys, is_string(...))) : []))->signed($json, $signature)) {
            return ['list' => null, 'problem' => 'unsigned'];
        }
        try {
            $list = $this->parse($json);
        } catch (Throwable) {
            return ['list' => null, 'problem' => 'broken'];
        }

        // An old list would hide a notice that came after it.
        return $seen !== null && $list['made_at'] < $seen ? ['list' => null, 'problem' => 'old'] : ['list' => $list, 'problem' => null];
    }

    /** @return Listed */
    private function parse(string $json): array
    {
        $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        $text = fn (mixed $value, string $pattern): string => is_string($value) && preg_match($pattern, $value) === 1 ? $value : throw new RuntimeException('Not a list of versions.');
        $words = fn (mixed $value): array => array_filter(is_array($value) ? $value : [], fn (mixed $v, int|string $k): bool => is_string($v) && is_string($k), ARRAY_FILTER_USE_BOTH);
        $rows = fn (mixed $value): array => array_values(array_filter(is_array($value) ? $value : throw new RuntimeException('Not a list of versions.'), is_array(...)));
        if (! is_array($data) || ($data['kind'] ?? null) !== 'versions') {
            throw new RuntimeException('Not a list of versions.');
        }
        $versions = [];
        foreach ($rows($data['versions'] ?? null) as $v) {
            /** @var array<string, string> $notes */
            $notes = $words($v['notes'] ?? []);
            $versions[] = [
                'version' => $text($v['version'] ?? null, self::VERSION),
                'day' => $text($v['day'] ?? null, '/\A\d{4}-\d{2}-\d{2}\z/'),
                'notes' => $notes,
                'files' => isset($v['files']) ? $text($v['files'], '#\Ahttps://[^\s?\#]+[^/\s?\#]\z#') : null,
            ];
        }
        $notices = [];
        foreach ($rows($data['notices'] ?? null) as $n) {
            /** @var array<string, string> $said */
            $said = $words($n['text'] ?? []);
            $notices[] = [
                'number' => $text($n['number'] ?? null, '/\A[A-Za-z0-9-]{1,40}\z/'),
                'severity' => $text($n['severity'] ?? null, '/\A(low|medium|high|critical)\z/'),
                'from' => isset($n['from']) ? $text($n['from'], self::VERSION) : null,
                'before' => $text($n['before'] ?? null, self::VERSION),
                'fixed_in' => $text($n['fixed_in'] ?? null, self::VERSION),
                'text' => $said,
            ];
        }

        return ['made_at' => $text($data['made_at'] ?? null, '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/'), 'versions' => $versions, 'notices' => $notices];
    }

    /**
     * Ends a transfer as soon as more is sent than there may be, and unpacks nothing on the way.
     *
     * @return array<string, mixed> options of a request
     */
    public static function atMost(int $bytes): array
    {
        return ['decode_content' => false, 'progress' => function (int|float $size, int|float $sent) use ($bytes): void {
            if (max($size, $sent) > $bytes) {
                throw new RuntimeException('More than there may be.');
            }
        }];
    }

    /** Tells nothing but that somebody asks: no name, number or version of the installation. */
    private function get(string $url): string
    {
        $response = $this->http->withUserAgent('updates')->withoutRedirecting()->connectTimeout(10)->timeout(30)->withOptions(self::atMost(self::MAX_BYTES))->get($url)->throw();
        $body = $response->body();
        if (! $response->ok() || strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException('No answer that can be used.');
        }

        return $body;
    }
}
