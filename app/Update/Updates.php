<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use App\Doctor\Doctor;
use App\Http\Middleware\SetSecurityHeaders;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * What this installation knows of its last update (S-1878, S-1879): asks for
 * one and for the way back, and deletes what was kept for it. The work itself
 * is done by run.php, which knows only the file with the state.
 */
final class Updates
{
    /** How long the version before can be taken back. */
    public const int HOURS = 24;

    public function __construct(private readonly Place $place, private readonly Snapshot $snapshot, private readonly ReleaseCheck $check, private readonly Doctor $doctor) {}

    /** @return array<string, mixed>|null */
    public static function state(Place $place): ?array
    {
        $state = json_decode((string) @file_get_contents($place->work().'/state.json'), true);

        /** @var array<string, mixed>|null $state */
        return is_array($state) ? $state : null;
    }

    /** An update that waits, runs, goes back or is stuck. */
    public static function active(Place $place): bool
    {
        $state = self::state($place);

        return $state !== null && $state['phase'] !== 'done' && ! ($state['phase'] === 'failed' && ($state['told'] ?? false) === true);
    }

    /** The scheduler takes it up within a minute. */
    public function request(User $by, string $to): void
    {
        if (self::active($this->place)) {
            throw new RuntimeException('running');
        }
        $this->forget();
        $this->write([
            'id' => gmdate('Ymd-His').'-'.bin2hex(random_bytes(3)),
            'from' => config()->string('app.version'),
            'to' => $to,
            'phase' => 'requested',
            'by' => $by->id,
            'requested' => time(),
            // For this update only: with it the update gets through the page for maintenance.
            'code' => bin2hex(random_bytes(32)),
            'url' => $this->doctor->defaultBase(),
        ]);
    }

    /**
     * The update that can still be taken back.
     *
     * @return array{from: string, to: string, since: int}|null
     */
    public function last(): ?array
    {
        $state = self::state($this->place);
        if ($state === null || $state['phase'] !== 'done' || ! is_int($state['opened'] ?? null) || $state['opened'] < now()->subHours(self::HOURS)->getTimestamp()
            || ! is_string($state['id']) || ! is_file($this->snapshot->file($state['id'])) || ! is_string($state['from']) || ! is_string($state['to'])) {
            return null;
        }

        return ['from' => $state['from'], 'to' => $state['to'], 'since' => $state['opened']];
    }

    /** Asks for the way back after people have worked. */
    public function takeBack(): void
    {
        if ($this->last() === null) {
            throw new RuntimeException('There is nothing to go back to.');
        }
        $this->write(['phase' => 'back', 'by_hand' => true, 'attempts' => 0, 'started' => time()] + (self::state($this->place) ?? []));
    }

    /**
     * Step 1: a checked copy, unpacked beside the program, and everything the
     * exchange needs to know. Nothing that runs is changed.
     */
    public function prepare(): void
    {
        $state = self::state($this->place) ?? throw new RuntimeException('No update was asked for.');
        $work = $this->place->work();
        $package = $this->check->take($work);
        if ($package->version !== $state['to']) {
            throw new RuntimeException('Another release lies in the folder than the one that was checked.');
        }
        $package->unpackTo($work.'/new');
        File::deleteDirectory($work.'/work');
        foreach (['artisan', 'public/index.php', 'app/Update/run.php'] as $needed) {
            if (! is_file($work.'/new/'.$needed)) {
                throw new RuntimeException("The release has no {$needed}.");
            }
        }
        foreach ([$this->place->base => $state['from'], $work.'/new' => $state['to']] as $base => $version) {
            File::ensureDirectoryExists($base.'/bootstrap/cache');
            File::put($base.'/bootstrap/cache/update-version.php', '<?php return '.var_export($version, true).";\n");
        }
        $code = is_string($state['code']) ? $state['code'] : '';
        File::replace($work.'/page.json', json_encode(['code' => hash('sha256', $code), ...$this->page()], JSON_THROW_ON_ERROR), 0600);
        File::replace($work.'/entries.json', json_encode($this->entries($work.'/new'), JSON_THROW_ON_ERROR), 0600);
    }

    /** Deletes the version before, the snapshot and its key: there is no way back any more. */
    public function forget(): void
    {
        $state = self::state($this->place);
        if (self::active($this->place) && $state !== null && ! in_array($state['phase'], ['failed', 'committed'], true)) {
            throw new RuntimeException('running');
        }
        if ($state !== null && is_string($state['id'])) {
            $this->snapshot->forget($state['id']);
        }
        $this->snapshot->sweep();
        foreach (['new', 'old', 'work', 'trash'] as $folder) {
            File::deleteDirectory($this->place->work().'/'.$folder);
        }
    }

    /** After 24 hours, also what a stopped one left behind. */
    public function forgetOld(): void
    {
        if (self::active($this->place) || $this->last() !== null) {
            return;
        }
        $this->forget();
        foreach ([...(glob(Snapshot::folder().'/*.ptkbak*') ?: []), ...(glob(Snapshot::folder().'/*.key') ?: [])] as $file) {
            @unlink($file);
        }
    }

    /**
     * The folders and files that change places: everything of the new version
     * and everything that belongs to the one that runs. What lies beside it
     * stays, and in "public" each entry counts for itself.
     *
     * @return list<array{path: string, had: bool}>
     */
    private function entries(string $new): array
    {
        $names = [];
        foreach (['', 'public/'] as $folder) {
            foreach (scandir($new.'/'.$folder) ?: [] as $name) {
                $names[$folder.$name] = true;
            }
        }
        foreach (array_keys(ReleasePackage::hashes($this->place->base)) as $path) {
            $names[implode('/', array_slice(explode('/', $path), 0, str_starts_with($path, 'public/') ? 2 : 1))] = true;
        }
        $entries = [];
        foreach (array_keys($names) as $name) {
            if (! in_array(basename((string) $name), ['.', '..'], true) && ! in_array($name, [...Place::KEPT, 'artisan', 'public'], true)) {
                $entries[] = ['path' => (string) $name, 'had' => file_exists($this->place->base.'/'.$name)];
            }
        }

        return $entries;
    }

    /** @return array{headers: array<string, string>, html: string} the page for maintenance, made while the program still runs */
    private function page(): array
    {
        $request = Request::create($this->doctor->defaultBase().'/login');
        $response = (new SetSecurityHeaders)->handle($request, fn () => response()->view('errors.503', ['exception' => new HttpException(503)], 503));
        $headers = [];
        foreach ($response->headers->all() as $name => $values) {
            if (is_string($name) && ! in_array($name, ['date', 'cache-control', 'set-cookie'], true)) {
                $headers[$name] = implode(', ', array_filter($values, is_string(...)));
            }
        }

        return ['headers' => $headers, 'html' => (string) $response->getContent()];
    }

    /** @param array<string, mixed> $state */
    private function write(array $state): void
    {
        $work = $this->place->work();
        // Copies out of the version that runs: they are there whatever happens to its folders.
        foreach (['run.php', 'maintenance.php'] as $name) {
            File::replace($work.'/'.$name, (string) file_get_contents(__DIR__.'/'.$name), 0600);
        }
        File::replace($work.'/state.json', json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0600);
        // Last: with this file the next run of the scheduler takes it up.
        File::replace($work.'/due', '', 0600);
    }
}
