<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Audit\AuditLog;
use App\Doctor\DoctorAccess;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Update\ReleaseCheck;
use App\Update\ReleasePackage;
use App\Update\VersionList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Updates: new versions and security notices (S-1876). It concerns
 * the whole installation, so only administrators of the operator see it;
 * anyone else gets the plain 404.
 */
class UpdateController extends Controller
{
    public function __construct(private readonly DoctorAccess $access, private readonly VersionList $versions, private readonly AuditLog $audit, private readonly ReleaseCheck $check) {}

    public function index(Request $request): Response
    {
        $this->operatorOnly($request);
        ['list' => $list, 'problem' => $problem] = $this->versions->read();
        $on = $this->versions->on();
        $known = $this->versions->knownAt($list);
        $silent = VersionList::silent($known);
        $open = $list === null ? [] : $this->versions->open($list);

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
        Cache::put(ReleaseCheck::REQUESTED_KEY, PHP_VERSION, now()->addHour());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:updates.release.requested')]);

        return back();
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
                ...array_diff_key($last, ['stamp' => true, 'zip' => true, 'news' => true]),
                'ok' => $last['problems'] === [],
                'problems' => array_map(fn (array $p): array => ['key' => $p['key'], 'text' => __('core:updates.problem.'.$p['key'], $p['args'])], $last['problems']),
                'html' => $this->html($this->words($last['news'])),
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
