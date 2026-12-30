<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\ServiceDesk\Domain\DeskOpen;
use Modules\ServiceDesk\Domain\Placing;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\PortalAccounts;
use Modules\ServiceDesk\Domain\RequestType;

/** Accounts of the contacts of a customer (S-1893, S-1971, S-1981), and where its requests go (S-1994). */
class PortalAccessController extends Controller
{
    public function invite(Request $request, string $company, string $contact, PortalAccounts $accounts): RedirectResponse
    {
        self::invited($request, $company, $contact, $accounts, $this->currentUser($request));

        return $this->done('invited');
    }

    public function change(Request $request, string $company, string $account, PortalAccounts $accounts): RedirectResponse
    {
        self::changed($request, $company, $account, $accounts, $this->currentUser($request));

        return $this->done('saved');
    }

    public function close(Request $request, string $company, string $account, PortalAccounts $accounts): RedirectResponse
    {
        self::closed($request, $company, $account, $accounts, $this->currentUser($request));

        return $this->done('closed');
    }

    public function place(Request $request, string $company, Placing $placing): RedirectResponse
    {
        self::put($request, $company, $placing, $this->currentUser($request));

        return $this->done('saved');
    }

    public static function invited(Request $request, string $company, string $contact, PortalAccounts $accounts, User $user): PortalAccount
    {
        abort_unless(array_any($accounts->of($company), fn (array $row): bool => $row['contact_id'] === $contact), 404);
        $request->validate(['sees_all' => ['sometimes', 'boolean']]);

        return $accounts->invite($contact, $request->boolean('sees_all'), $user);
    }

    public static function changed(Request $request, string $company, string $account, PortalAccounts $accounts, User $user): void
    {
        $request->validate(['sees_all' => ['required', 'boolean']]);
        abort_if($request->boolean('sees_all') && ! app(DeskOpen::class)->writes(), 403);
        $accounts->seeAll(self::tie($company, $account), $request->boolean('sees_all'), $user);
    }

    public static function closed(Request $request, string $company, string $account, PortalAccounts $accounts, User $user): void
    {
        $request->validate(['contact_id' => ['nullable', 'string', 'max:26']]);
        // Without a license nobody gets the open requests of the other.
        abort_if($request->filled('contact_id') && ! app(DeskOpen::class)->writes(), 403);
        $accounts->close(self::tie($company, $account), $request->string('contact_id')->toString() ?: null, $user);
    }

    public static function put(Request $request, string $company, Placing $placing, User $user): void
    {
        abort_if(app(CompanyDirectory::class)->names([$company]) === [], 404);
        $request->validate(['request_type_id' => ['nullable', 'string', 'max:26'], 'project_id' => ['nullable', 'string', 'max:26'], 'work_package_id' => ['nullable', 'string', 'max:26']]);
        $type = $request->string('request_type_id')->toString() ?: null;
        $type === null || RequestType::query()->findOrFail($type);
        $placing->remember($company, $type, $request->string('project_id')->toString() ?: null, $request->string('work_package_id')->toString() ?: null, $user);
    }

    private static function tie(string $company, string $account): PortalAccount
    {
        return PortalAccount::query()->where('company_id', $company)->findOrFail($account);
    }

    private function done(string $what): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __("servicedesk:toast.{$what}")]);

        return back();
    }
}
