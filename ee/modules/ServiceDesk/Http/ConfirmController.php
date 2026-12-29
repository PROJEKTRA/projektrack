<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\Visitor;

/** Somebody with an account confirms that they also work for a second customer (S-1893). */
class ConfirmController extends Controller
{
    public function __construct(private readonly Visitor $visitor) {}

    public function show(string $account, CompanyDirectory $companies): Response|RedirectResponse
    {
        $tie = $this->tie($account);
        if ($tie->confirmed_at !== null) {
            return to_route('portal.home');
        }

        return Inertia::render('ServiceDesk::portal/Confirm', ['account' => $tie->id, 'company' => $companies->names([$tie->company_id])[$tie->company_id] ?? '']);
    }

    public function store(string $account, PortalAccounts $accounts): RedirectResponse
    {
        $accounts->confirm($this->tie($account), $this->visitor->user());

        return to_route('portal.home');
    }

    private function tie(string $id): PortalAccount
    {
        $tie = PortalAccount::query()->where('user_id', $this->visitor->user()->id)->whereNull('closed_at')->findOrFail($id);
        abort_if($tie->expired(), 404);

        return $tie;
    }
}
