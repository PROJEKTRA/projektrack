<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Ai\Gateway;
use App\Dashboard\Dashboard;
use App\Modules\TenantModules;
use App\Samples\Samples;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * S-1713: the first setup, one step at a time, over the same steps as "Getting started". Each step leads
 * to its own page; nothing is kept here besides what the steps already know.
 */
class SetupController extends Controller
{
    /** The order of a first setup; a step not named here comes after. */
    private const array ORDER = [
        'core:dashboard.step.basics', 'invoices:dashboard.seller_step', 'core:dashboard.step.brand', 'invoices:dashboard.numbering_step', 'absences:dashboard.step', 'rates:dashboard.step',
        'core:dashboard.step.team', 'crm:dashboard.step', 'projects:dashboard.step', 'invoices:dashboard.legal_step',
    ];

    public function __invoke(Request $request, Dashboard $dashboard, Samples $samples, TenantModules $modules, Gateway $gateway): Response
    {
        $steps = $dashboard->steps();
        $place = array_flip(self::ORDER);
        usort($steps, fn (array $a, array $b): int => ($place[$a['label']] ?? count($place)) <=> ($place[$b['label']] ?? count($place)));
        $open = array_key_first(array_filter($steps, fn (array $s): bool => ! $s['done'] && ! $s['skipped']));

        return Inertia::render('admin/Setup', ['steps' => $steps, 'current' => $open ?? 0, 'samples' => ['offered' => $samples->offered($this->currentUser($request)), 'names' => $samples->present()],
            // The company data from its papers (S-1865), where the company allows documents; the window opens only with commands.
            'papers' => $modules->isEnabled('invoices') && $gateway->available($this->currentUser($request), 'command_window.document') && $gateway->available($this->currentUser($request), 'command_window.command')]);
    }
}
