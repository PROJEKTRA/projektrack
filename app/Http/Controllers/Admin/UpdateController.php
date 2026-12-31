<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Audit\AuditLog;
use App\Backup\BackupKeys;
use App\Doctor\DoctorAccess;
use App\Http\Controllers\Controller;
use App\Models\AuditEntry;
use App\Models\User;
use App\Update\Place;
use App\Update\ReleaseCheck;
use App\Update\ReleasePackage;
use App\Update\Updates;
use App\Update\VersionList;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Admin > Updates: new versions and security notices (S-1876). It concerns
 * the whole installation, so only administrators of the operator see it;
 * anyone else gets the plain 404.
 */
class UpdateController extends Controller
{
    public function __construct(private readonly DoctorAccess $access, private readonly VersionList $versions, private readonly AuditLog $audit, private readonly ReleaseCheck $check, private readonly Updates $updates, private readonly Place $place) {}

    public function index(Request $request): Response
    {
        $this->operatorOnly($request);
        // Also where the scheduler stopped after an update.
        $this->updates->forgetOld();
        ['list' => $list, 'problem' => $problem] = $this->versions->read();
        $on = $this->versions->on();
        $known = $this->versions->knownAt($list);
        $silent = VersionList::silent($known);
        $open = $list === null ? [] : $this->versions->open($list);
        $last = $this->updates->last();

        return Inertia::render('admin/Updates', [
            'version' => config('app.version'),
            'docker' => config('release.stack') === 'docker',
            'look' => [
                'on' => $on,
                'possible' => $this->versions->possible(),
                'problem' => $problem ?? ($on ? $this->versions->state()['problem'] : null),
                'knownAt' => $known?->toIso8601String(),
                'silentSince' => $known !== null && $silent ? $known->toIso8601String() : null,
                'well' => $list !== null && $open === [] && ! $silent,
            ],
            'versions' => array_map(fn (array $v): array => ['version' => $v['version'], 'day' => $v['day'], 'html' => $this->html($this->words($v['notes']))], $list === null ? [] : $this->versions->newer($list)),
            'postgresql' => config('database.connections.'.config()->string('database.default').'.driver') === 'pgsql' ? __('core:updates.problem.postgresql') : null,
            'release' => $this->release(),
            'backupKey' => BackupKeys::set(),
            'run' => $this->run(),
            'last' => $last === null ? null : [...$last, 'command' => 'php artisan projektrack:update:back', 'since' => CarbonImmutable::createFromTimestampUTC($last['since'])->toIso8601String(), 'until' => CarbonImmutable::createFromTimestampUTC($last['since'])->addHours(Updates::HOURS)->toIso8601String()],
            'history' => $this->history(),
            'notices' => array_map(fn (array $n): array => ['number' => $n['number'], 'critical' => VersionList::critical($n), 'fixedIn' => $n['fixed_in'], 'text' => $this->words($n['text'])], $open),
        ]);
    }

    /** Asking outside once a day, off until somebody wants it. */
    public function look(Request $request): RedirectResponse
    {
        $user = $this->operatorOnly($request);
        $on = $request->boolean('on');
        $this->versions->switch($on);
        $this->audit->record('update.look_switched', null, ['on' => $on], $user);
        if ($on) {
            Cache::put(VersionList::REQUESTED_KEY, true, now()->addHour());
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __($on ? 'core:updates.look.switched_on' : 'core:updates.look.switched_off')]);

        return back();
    }

    /** The scheduler checks: the update runs with its PHP, its rights and without its time limit. */
    public function check(Request $request): RedirectResponse
    {
        $this->operatorOnly($request);
        Cache::put(ReleaseCheck::REQUESTED_KEY, ['php' => PHP_VERSION, 'user' => ReleaseCheck::user()], now()->addHour());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:updates.release.requested')]);

        return back();
    }

    /** The scheduler starts it within a minute, with everything checked once more. */
    public function start(Request $request): RedirectResponse
    {
        $user = $this->operatorOnly($request);
        $last = $this->check->last();
        // Exactly the release that was checked, and only while all is well.
        if (config('release.stack') === 'docker' || $last === null || $last['problems'] !== [] || $request->string('to')->value() !== $last['to']) {
            return $this->refused('core:updates.run.not_checked');
        }
        try {
            $this->updates->request($user, $last['to']);
        } catch (RuntimeException) {
            return $this->refused('core:updates.problem.running');
        }
        $this->audit->record('update.started', null, ['from' => $last['from'], 'to' => $last['to']], $user);

        return back();
    }

    /** Nobody has begun with it yet, or never will: a scheduler that does not run. */
    public function withdraw(Request $request): RedirectResponse
    {
        $user = $this->operatorOnly($request);
        try {
            $update = $this->updates->withdraw();
        } catch (RuntimeException) {
            return $this->refused('core:updates.problem.running');
        }
        $this->audit->record('update.withdrawn', null, $update, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:updates.run.withdrawn')]);

        return back();
    }

    /** How far it is, asked by the page while the program can answer. */
    public function progress(Request $request): JsonResponse
    {
        $this->operatorOnly($request);

        return response()->json(['run' => $this->run()]);
    }

    /** No way back any more: the snapshot with everything of all companies is deleted. */
    public function confirm(Request $request): RedirectResponse
    {
        $user = $this->operatorOnly($request);
        $last = $this->updates->last();
        if ($last !== null) {
            try {
                $this->updates->forget();
            } catch (RuntimeException) {
                return $this->refused('core:updates.problem.running');
            }
            $this->audit->record('update.confirmed', null, ['from' => $last['from'], 'to' => $last['to']], $user);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:updates.run.confirmed')]);

        return back();
    }

    /** The secret key is given once and kept nowhere. */
    public function key(Request $request, BackupKeys $keys): RedirectResponse
    {
        $user = $this->operatorOnly($request);
        try {
            $made = $keys->make();
        } catch (RuntimeException) {
            return $this->refused('core:updates.key.failed');
        }
        $this->audit->record('backup.key_created', null, [], $user);
        // The last check said that the key is missing.
        Cache::put(ReleaseCheck::REQUESTED_KEY, ['php' => PHP_VERSION, 'user' => ReleaseCheck::user()], now()->addHour());
        Inertia::flash('backupKey', $made);

        return back();
    }

    private function refused(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'warning', 'message' => __($message)]);

        return back();
    }

    /** @return array{phase: string, step: string|null, from: string, to: string}|null an update that waits, runs or goes back */
    private function run(): ?array
    {
        $state = Updates::state($this->place);
        if ($state === null || ! Updates::active($this->place)) {
            return null;
        }
        $text = fn (string $key): string => is_string($state[$key] ?? null) ? $state[$key] : '';

        return ['phase' => $text('phase'), 'step' => $text('step') ?: null, 'from' => $text('from'), 'to' => $text('to')];
    }

    /** @return list<array<string, mixed>> */
    private function history(): array
    {
        $entries = AuditEntry::query()->whereIn('action', ['update.finished', 'update.failed', 'update.taken_back'])->orderByDesc('seq')->limit(20)->get();
        $names = User::query()->whereIn('id', $entries->pluck('actor_id')->filter())->pluck('name', 'id');

        return array_values($entries->map(function (AuditEntry $entry) use ($names): array {
            $data = $entry->contextData();
            $minutes = fn (string $key): int => is_int($data[$key] ?? null) ? (int) ceil($data[$key] / 60) : 0;

            return [
                'at' => CarbonImmutable::parse($entry->occurred_at, 'UTC')->toIso8601String(),
                'result' => substr($entry->action, 7),
                'from' => $data['from'] ?? '',
                'to' => $data['to'] ?? '',
                'step' => $data['step'] ?? null,
                'who' => $names[$entry->actor_id ?? ''] ?? (($data['by'] ?? null) === 'console' ? __('core:updates.history.console') : null),
                'minutes' => $minutes('seconds'),
                'closed' => $minutes('closed_seconds'),
            ];
        })->all());
    }

    /** @return array<string, mixed> */
    private function release(): array
    {
        $package = ReleasePackage::newest(VersionList::folder());
        $waiting = Cache::has(ReleaseCheck::REQUESTED_KEY) || Cache::has(ReleaseCheck::RUNNING_KEY);
        $last = $waiting ? null : $this->check->last();

        return [
            'found' => $package === null ? null : basename($package->zip),
            'waiting' => $waiting,
            'check' => $last === null ? null : [
                ...array_diff_key($last, ['stamp' => true, 'zip' => true, 'notes' => true]),
                'ok' => $last['problems'] === [],
                'problems' => array_map(fn (array $p): array => ['key' => $p['key'], 'text' => __('core:updates.problem.'.$p['key'], $p['args'])], $last['problems']),
                'html' => $this->html($this->words($last['notes'] ?? [])),
            ],
        ];
    }

    private function operatorOnly(Request $request): User
    {
        $user = $this->currentUser($request);
        abort_unless($this->access->allows($user), 404);

        return $user;
    }

    /** @param array<string, string> $texts by language */
    private function words(array $texts): string
    {
        return $texts[app()->getLocale()] ?? $texts['en'] ?? '';
    }

    /** Text of another version, rendered like the notes under About: raw HTML escaped, unsafe links dropped. */
    private function html(string $markdown): string
    {
        return Str::markdown($markdown, ['html_input' => 'escape', 'allow_unsafe_links' => false]);
    }
}
