<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Admin;

use App\Audit\AuditBrowser;
use App\Audit\ChainVerifier;
use App\Authorization\Permissions;
use App\Http\Controllers\Controller;
use App\I18n\Formats;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > Security > Audit (BL-004): the tenant's audit log newest first,
 * filtered, exported (itself audited) and checked on demand. Reading needs
 * core.audit.view, the export core.audit.export (route middleware).
 */
class AuditController extends Controller
{
    public function __construct(
        private readonly AuditBrowser $browser,
        private readonly Formats $formats,
        private readonly TenantContext $tenant,
    ) {}

    public function index(Request $request, Permissions $permissions): Response
    {
        $filters = $this->browser->filters($request);

        return Inertia::render('admin/Audit', [
            'entries' => $this->browser->page($filters, $this->formats->current()->timezone),
            'filters' => $filters,
            ...$this->browser->choices(),
            'integrity' => $this->browser->integrity((string) $this->tenant->id()),
            'canExport' => $permissions->allows($this->currentUser($request), 'core.audit.export'),
        ]);
    }

    public function export(Request $request): HttpResponse
    {
        return $this->browser->download($request, $this->currentUser($request), $this->formats->current()->timezone);
    }

    /** "Check now": the chain of this tenant only; the warning banner follows the result. */
    public function verify(ChainVerifier $verifier): RedirectResponse
    {
        $result = $verifier->verify((string) $this->tenant->id());

        Inertia::flash('toast', $result->intact
            ? ['type' => 'success', 'message' => __('core:audit.page.intact', ['count' => $result->checked])]
            : ['type' => 'error', 'message' => __('core:audit.page.broken', ['seq' => (int) $result->brokenAtSeq])]);

        return back();
    }
}
