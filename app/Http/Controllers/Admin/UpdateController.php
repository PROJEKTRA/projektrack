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
    public function __construct(private readonly DoctorAccess $access, private readonly VersionList $versions, private readonly AuditLog $audit) {}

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
