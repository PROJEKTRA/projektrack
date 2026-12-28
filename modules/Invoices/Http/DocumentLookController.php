<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Invoices\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Invoices\Domain\CustomerLook;
use Modules\Invoices\Domain\DocumentLook;
use Modules\Invoices\Domain\DocumentLooks;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDesign;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Seller;

/** Looks of documents with a name, for customers and drafts (S-1853). */
class DocumentLookController extends Controller
{
    private const array VALUES = [
        'name' => ['type' => 'string', 'maxLength' => DocumentLooks::MAX_NAME],
        'layout' => ['type' => 'string', 'enum' => Seller::LAYOUTS],
        'color' => ['type' => ['string', 'null'], 'description' => 'As #rrggbb; empty is the color of the brand.'],
        'font' => ['type' => ['string', 'null'], 'enum' => [...InvoiceDesign::CHOICES['font'], null]],
        'size' => ['type' => ['string', 'null'], 'enum' => [...InvoiceDesign::CHOICES['size'], null]],
        'logo_position' => ['type' => ['string', 'null'], 'enum' => [...InvoiceDesign::CHOICES['logo_position'], null], 'description' => 'On invoices with the layout "custom" only.'],
        'logo_size' => ['type' => ['string', 'null'], 'enum' => [...InvoiceDesign::CHOICES['logo_size'], null]],
        'header_line' => ['type' => ['string', 'null'], 'maxLength' => InvoiceDesign::MAX_LINE, 'description' => 'Up to four lines; empty takes that of the company.'],
        'footer_line' => ['type' => ['string', 'null'], 'maxLength' => InvoiceDesign::MAX_LINE, 'description' => 'Up to four lines; empty takes that of the company.'],
    ];

    private const array REQUEST = ['type' => 'object', 'required' => ['name', 'layout'], 'properties' => self::VALUES];

    public const array LIST = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['id', 'name', 'customers', 'layout'], 'properties' => ['id' => ['type' => 'string'], ...self::VALUES, 'customers' => ['type' => 'integer', 'description' => 'How many customers have it.']]]];

    private const array LOOKS = ['type' => 'object', 'required' => ['looks'], 'properties' => ['looks' => self::LIST]];

    public const array CHOICE = ['type' => 'object', 'required' => ['look'], 'properties' => ['look' => ['type' => ['string', 'null'], 'description' => 'The id of a look; null for none of its own.']]];

    public function __construct(private readonly DocumentLooks $looks) {}

    public function store(Request $request): RedirectResponse
    {
        $this->save($request, null);

        return self::done('invoices:looks.saved');
    }

    public function update(Request $request, string $look): RedirectResponse
    {
        $this->save($request, DocumentLook::query()->findOrFail(strtolower($look)));

        return self::done('invoices:looks.saved');
    }

    public function destroy(Request $request, string $look): RedirectResponse
    {
        $this->looks->remove(DocumentLook::query()->findOrFail(strtolower($look)), $this->currentUser($request));

        return self::done('invoices:looks.removed');
    }

    #[ApiOperation(summary: 'Add a look of documents with a name (S-1853). It changes invoices, quotes, reports and the other documents of the customers that have it, and of drafts it is chosen for.', scope: 'core:admin', permission: 'core.settings.manage', response: self::LOOKS, status: 201, request: self::REQUEST, tag: 'invoices', invalid: true)]
    public function apiStore(Request $request): JsonResponse
    {
        $this->save($request, null);

        return response()->json(['looks' => $this->looks->all()], 201);
    }

    #[ApiOperation(summary: 'Replace a look. Issued invoices, sent quotes and approved reports keep the look they had.', scope: 'core:admin', permission: 'core.settings.manage', response: self::LOOKS, request: self::REQUEST, tag: 'invoices', notFound: true, invalid: true)]
    public function apiUpdate(Request $request, string $look): JsonResponse
    {
        $this->save($request, DocumentLook::query()->findOrFail(strtolower($look)));

        return response()->json(['looks' => $this->looks->all()]);
    }

    #[ApiOperation(summary: 'Delete a look. Its customers ("customers" says how many) take the look of the company.', scope: 'core:admin', permission: 'core.settings.manage', response: self::LOOKS, tag: 'invoices', notFound: true)]
    public function apiDestroy(Request $request, string $look): JsonResponse
    {
        $this->looks->remove(DocumentLook::query()->findOrFail(strtolower($look)), $this->currentUser($request));

        return response()->json(['looks' => $this->looks->all()]);
    }

    public function customer(Request $request, string $company, CompanyDirectory $companies): RedirectResponse
    {
        $company = $this->choose($request, $company, $companies);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:looks.saved')]);

        return to_route('crm.companies.show', $company);
    }

    #[ApiOperation(summary: 'The look the documents of a customer have; null for that of the company.', scope: 'invoices:read', permission: 'invoices.create', response: self::CHOICE, tag: 'invoices', notFound: true)]
    public function apiCustomer(string $company, CompanyDirectory $companies): JsonResponse
    {
        $company = self::known($company, $companies);

        return response()->json(['look' => CustomerLook::query()->where('company_id', $company)->first()?->document_look_id]);
    }

    #[ApiOperation(summary: 'Choose the look of the documents of a customer. The look chosen for a draft comes before it.', scope: 'invoices:write', permission: 'invoices.create', response: self::CHOICE, request: self::CHOICE, tag: 'invoices', notFound: true, invalid: true)]
    public function apiChoose(Request $request, string $company, CompanyDirectory $companies): JsonResponse
    {
        return $this->apiCustomer($this->choose($request, $company, $companies), $companies);
    }

    public function invoice(Request $request, string $invoice, Invoices $invoices): RedirectResponse
    {
        $this->chooseForDraft($request, $invoice, $invoices);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('invoices:looks.saved')]);

        return to_route('invoices.show', $invoice);
    }

    #[ApiOperation(summary: 'Choose the look of a draft; null for that of its customer, else of the company.', scope: 'invoices:write', permission: 'invoices.create', response: self::CHOICE, request: self::CHOICE, tag: 'invoices', notFound: true, invalid: true)]
    public function apiInvoice(Request $request, string $invoice, Invoices $invoices): JsonResponse
    {
        return response()->json(['look' => $this->chooseForDraft($request, $invoice, $invoices)]);
    }

    private function chooseForDraft(Request $request, string $invoice, Invoices $invoices): ?string
    {
        $model = Invoice::query()->findOrFail($invoice);
        $request->validate(['look' => ['present', 'nullable', 'string']]);
        $look = $this->looks->known($request->input('look'));
        $invoices->setLook($model, $look, $this->currentUser($request));

        return $look;
    }

    private function choose(Request $request, string $company, CompanyDirectory $companies): string
    {
        $company = self::known($company, $companies);
        $request->validate(['look' => ['present', 'nullable', 'string']]);
        $this->looks->choose($company, $this->looks->known($request->input('look')), $this->currentUser($request));

        return $company;
    }

    private static function known(string $company, CompanyDirectory $companies): string
    {
        $company = strtolower($company);
        abort_if($companies->names([$company]) === [], 404);

        return $company;
    }

    private function save(Request $request, ?DocumentLook $look): void
    {
        $request->validate([
            'name' => ['required', 'string', 'max:'.DocumentLooks::MAX_NAME],
            'layout' => ['required', Rule::in(Seller::LAYOUTS)],
            ...InvoiceDesignController::ownRules(),
        ]);
        $this->looks->save($look, $request->string('name')->trim()->toString(), $request->only(['layout', ...InvoiceDesign::OWN]), $this->currentUser($request));
    }

    private static function done(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __($message)]);

        return to_route('invoices.design.edit');
    }
}
