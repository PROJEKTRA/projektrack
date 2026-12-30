<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\ServiceDesk\Domain\CustomerCard;
use Modules\ServiceDesk\Domain\Placing;
use Modules\ServiceDesk\Domain\PortalAccounts;

class PortalAccessApiController extends Controller
{
    private const array TEXT = ['type' => 'string'];

    private const array NONE = ['type' => ['string', 'null']];

    private const array CARD = ['type' => 'object', 'required' => ['contacts', 'places'], 'properties' => [
        'contacts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'contact_id' => self::NONE, 'name' => self::TEXT, 'email' => self::NONE, 'state' => ['type' => 'string', 'enum' => ['none', 'invited', 'active', 'closed']], 'other_address' => ['type' => 'boolean', 'description' => 'The contact has another address now than the account.'], 'open_requests' => ['type' => 'integer'], 'private_requests' => ['type' => 'integer', 'description' => 'Those of the open requests only the requester may see. They are never handed over.'],
            'account' => ['type' => ['object', 'null'], 'properties' => ['id' => self::TEXT, 'email' => self::TEXT, 'sees_all' => ['type' => 'boolean'], 'invited_at' => ['type' => 'string', 'format' => 'date-time'], 'closed_at' => self::NONE]],
        ]]],
        'places' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['request_type_id' => self::NONE, 'project_id' => self::TEXT, 'work_package_id' => self::NONE, 'project' => self::TEXT, 'package' => self::NONE]]],
    ]];

    #[ApiOperation(summary: 'Accounts of the contacts of a customer in the portal, and the projects its requests go to.', scope: 'servicedesk:read', permission: 'crm.view', response: self::CARD, tag: 'servicedesk')]
    public function show(Request $request, string $company, CustomerCard $card, CompanyDirectory $companies): JsonResponse
    {
        abort_if($companies->names([$company]) === [], 404);

        return $this->card($request, $company, $card);
    }

    #[ApiOperation(summary: 'Invite a contact to the portal, send the link again, or open a closed account again.', scope: 'servicedesk:write', permission: 'servicedesk.portal.invite', response: self::CARD, request: ['type' => 'object', 'properties' => ['sees_all' => ['type' => 'boolean', 'description' => 'All requests of the customer, or only the own.']]], tag: 'servicedesk')]
    public function invite(Request $request, string $company, string $contact, PortalAccounts $accounts, CustomerCard $card): JsonResponse
    {
        PortalAccessController::invited($request, $company, $contact, $accounts, $this->currentUser($request));

        return $this->card($request, $company, $card);
    }

    #[ApiOperation(summary: 'Choose whether a contact sees all requests of the customer. Without a license only false is taken.', scope: 'servicedesk:write', permission: 'servicedesk.portal.invite', response: self::CARD, request: ['type' => 'object', 'required' => ['sees_all'], 'properties' => ['sees_all' => ['type' => 'boolean']]], tag: 'servicedesk')]
    public function change(Request $request, string $company, string $account, PortalAccounts $accounts, CustomerCard $card): JsonResponse
    {
        PortalAccessController::changed($request, $company, $account, $accounts, $this->currentUser($request));

        return $this->card($request, $company, $card);
    }

    #[ApiOperation(summary: 'Close the account of a contact for this customer. "contact_id" takes over the open requests, except those only the requester may see. Works without a license, then without "contact_id".', scope: 'servicedesk:write', permission: 'servicedesk.portal.invite', response: self::CARD, request: ['type' => 'object', 'properties' => ['contact_id' => self::NONE]], tag: 'servicedesk')]
    public function close(Request $request, string $company, string $account, PortalAccounts $accounts, CustomerCard $card): JsonResponse
    {
        PortalAccessController::closed($request, $company, $account, $accounts, $this->currentUser($request));

        return $this->card($request, $company, $card);
    }

    #[ApiOperation(summary: 'Set the project and package for the requests of a customer, for all kinds or for one. Without a project they wait for a person.', scope: 'servicedesk:write', permission: 'servicedesk.agent', response: self::CARD, request: ['type' => 'object', 'properties' => ['request_type_id' => self::NONE, 'project_id' => self::NONE, 'work_package_id' => self::NONE]], tag: 'servicedesk')]
    public function place(Request $request, string $company, Placing $placing, CustomerCard $card): JsonResponse
    {
        PortalAccessController::put($request, $company, $placing, $this->currentUser($request));

        return $this->card($request, $company, $card);
    }

    private function card(Request $request, string $company, CustomerCard $card): JsonResponse
    {
        return response()->json(array_intersect_key($card->of($company, $this->currentUser($request)) ?? [], ['contacts' => 1, 'places' => 1]));
    }
}
