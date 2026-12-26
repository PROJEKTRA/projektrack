<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\InvoicePayment;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteVersion;
use Modules\ServiceReports\Domain\ServiceReport;

/* S-1834: everything that happened with a client in one list. */
beforeEach(function () {
    $this->travelTo('2026-12-20 09:00:00');
    $this->tenant->update(['country_code' => 'BA', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo']);
    foreach (['crm', 'projects', 'timesheets', 'rates', 'service_reports', 'invoices', 'quotes'] as $module) {
        app(TenantModules::class)->enable($module);
        app()->forgetScopedInstances();
    }
    $this->admin = hiUser('admin');
    $this->company = hiCompany('Muster GmbH');
});

function hiUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function hiCompany(string $name): Company
{
    return Company::query()->create(['number' => 'C-'.Str::random(5), 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

/** @param array<string, mixed> $more */
function hiProject(Company $company, array $more = []): Project
{
    return Project::query()->create(['number' => 'P-'.random_int(10_000, 99_999), 'name' => 'Portal', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM', ...$more]);
}

/** @param array<string, mixed> $more */
function hiInvoice(Company $company, string $number, string $day, array $more = []): Invoice
{
    return Invoice::query()->create(['kind' => 'invoice', 'status' => 'finalized', 'number' => $number, 'company_id' => $company->id, 'service_from' => $day, 'service_to' => $day, 'issue_date' => $day, 'due_date' => $day, 'currency' => 'BAM', 'locale' => 'en', 'net_minor' => 10_000, 'tax_minor' => 0, 'gross_minor' => 10_000, 'finalized_at' => "{$day} 10:00:00", ...$more]);
}

/** @param array<string, mixed> $more */
function hiReport(?Project $project, string $number, array $more = []): ServiceReport
{
    return ServiceReport::query()->create(['number' => $number, 'version' => 1, 'project_id' => $project?->id, 'period_from' => '2026-11-01', 'period_to' => '2026-11-30', 'locale' => 'en', 'with_amounts' => false, 'snapshot' => '{}', 'content_hash' => str_repeat('a', 64), 'created_by' => test()->admin->id, 'approved_at' => '2026-12-03 09:00:00', 'approved_by' => test()->admin->id, ...$more]);
}

/** @return array{data: list<array<string, mixed>>, page: int, pages: int, kinds: list<string>, years: list<string>} */
function hiPage(User $user, string $query = '', ?Company $company = null): array
{
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();

    return test()->actingAs($user->fresh())->get('/crm/companies/'.($company ?? test()->company)->id."/history{$query}")->assertOk()->inertiaProps('history');
}

/**
 * @param  array{data: list<array<string, mixed>>, ...}  $page
 * @return list<string>
 */
function hiTexts(array $page): array
{
    return array_map(fn (array $e): string => $e['day'].' '.Str::after($e['text'], ':client_event.').' '.($e['args']['number'] ?? ''), $page['data']);
}

it('puts what happened in all modules in one list, the newest first, with links', function () {
    $project = hiProject($this->company, ['number' => 'P-00001', 'start_date' => '2026-10-01']);
    $quote = Quote::query()->create(['number' => 'Q-1', 'title' => 'Offer', 'company_id' => $this->company->id, 'currency' => 'BAM', 'created_by' => $this->admin->id]);
    // Late in the evening by the clock of the server is the next day here.
    QuoteVersion::query()->create(['quote_id' => $quote->id, 'version' => 1, 'status' => 'accepted', 'valid_until' => '2026-10-30', 'net_minor' => 5_000, 'sent_at' => '2026-09-14 23:30:00', 'sent_by' => $this->admin->id, 'decided_on' => '2026-09-20']);
    QuoteVersion::query()->create(['quote_id' => $quote->id, 'version' => 2, 'status' => 'draft', 'valid_until' => '2026-10-30', 'net_minor' => 5_000]);
    hiReport($project, 'SR-1');
    $invoice = hiInvoice($this->company, 'INV-1', '2026-12-04');
    hiInvoice($this->company, 'INV-DRAFT', '2026-12-04', ['status' => 'draft', 'number' => null]);
    hiInvoice($this->company, 'ST-1', '2026-12-18', ['kind' => 'cancellation', 'cancels_id' => $invoice->id, 'gross_minor' => -10_000]);
    InvoicePayment::query()->create(['invoice_id' => $invoice->id, 'paid_on' => '2026-12-10', 'amount_minor' => 4_000, 'recorded_by' => $this->admin->id]);
    foreach ([['to', 'sent'], ['cc', 'sent'], ['to', 'failed']] as [$kind, $status]) {
        InvoiceDelivery::query()->create(['invoice_id' => $invoice->id, 'recipient' => 'a@example.test', 'kind' => $kind, 'status' => $status, 'sent_by' => $this->admin->id]);
    }
    InvoiceDelivery::query()->create(['invoice_id' => $invoice->id, 'recipient' => '', 'kind' => 'paper', 'status' => 'delivered', 'delivered_on' => '2026-12-05', 'sent_by' => $this->admin->id]);
    $other = hiCompany('Somebody Else');
    hiInvoice($other, 'INV-OTHER', '2026-12-05');
    hiProject($other);

    $page = hiPage($this->admin);
    expect(hiTexts($page))->toBe([
        '2026-12-20 sent INV-1', '2026-12-18 cancellation ST-1', '2026-12-10 paid INV-1', '2026-12-05 handed_over INV-1', '2026-12-04 invoice INV-1', '2026-12-03 approved SR-1',
        '2026-10-01 started P-00001', '2026-09-20 accepted Q-1', '2026-09-15 sent Q-1',
    ])
        ->and($page['kinds'])->toBe(['invoices', 'projects', 'quotes', 'service_reports'])->and($page['years'])->toBe(['2026'])
        ->and($page['data'][2])->toMatchArray(['href' => "/invoices/{$invoice->id}", 'file' => false, 'amount_minor' => 4_000, 'currency' => 'BAM'])
        ->and($page['data'][5]['file'])->toBeTrue()->and($page['data'][5]['href'])->toContain('/service-reports/')->and($page['data'][7]['href'])->toBe("/quotes/{$quote->id}");
    foreach ($page['data'] as $event) {
        expect(__($event['text'], $event['args']))->not->toContain($event['text'])->not->toContain('{');
    }
});

it('shows a project as closed from the day it was closed until it is open again', function () {
    $project = hiProject($this->company, ['number' => 'P-00001', 'start_date' => '2027-01-10']);
    // It starts next year.
    expect(hiTexts(hiPage($this->admin)))->toBe([]);
    $project->update(['start_date' => '2026-11-01', 'end_date' => '2027-03-31', 'status' => 'closed']);
    expect(hiTexts(hiPage($this->admin)))->toBe(['2026-12-20 closed P-00001', '2026-11-01 started P-00001']);
    // The day stays when something else is changed later.
    $this->travel(3)->days();
    $this->flushSession();
    $project->refresh()->update(['name' => 'Portal 2']);
    expect(hiTexts(hiPage($this->admin))[0])->toBe('2026-12-20 closed P-00001');
    $project->update(['status' => 'active']);
    expect(hiTexts(hiPage($this->admin)))->toBe(['2026-11-01 started P-00001'])->and($project->refresh()->closed_at)->toBeNull();
    // Closed before the day was kept.
    DB::table('projects')->where('id', $project->id)->update(['status' => 'closed', 'closed_at' => null, 'end_date' => '2026-11-30']);
    expect(hiTexts(hiPage($this->admin))[0])->toBe('2026-11-30 closed P-00001');
});

it('leaves out what a person may not see, and does not say that something is missing', function () {
    $mine = hiProject($this->company, ['number' => 'P-00001', 'start_date' => '2026-10-01']);
    $theirs = hiProject($this->company, ['number' => 'P-00002', 'start_date' => '2026-10-02']);
    hiReport($mine, 'SR-1');
    hiReport($theirs, 'SR-2');
    hiReport($mine, 'SR-3', ['with_amounts' => true]);
    hiReport(null, 'SR-4', ['scope' => 'company', 'scope_id' => $this->company->id, 'project_ids' => [$mine->id, $theirs->id]]);
    hiReport(null, 'SR-5', ['scope' => 'person', 'scope_id' => $this->admin->id, 'project_ids' => [$mine->id]]);
    hiInvoice($this->company, 'INV-1', '2026-12-04');
    expect(hiTexts(hiPage($this->admin, '?kind=service_reports')))->toHaveCount(4);

    $role = Role::query()->create(['key' => 'caller', 'name' => 'Caller', 'user_type' => 'full'])->refresh();
    app(RoleManager::class)->grant($role, ['crm.view'], null);
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, $role);
    expect(hiPage($user))->toMatchArray(['data' => [], 'kinds' => [], 'years' => [], 'pages' => 1]);

    $lead = ProjectRole::query()->where('key', 'project_lead')->firstOrFail();
    ProjectMember::query()->create(['project_id' => $mine->id, 'user_id' => $user->id, 'project_role_id' => $lead->id]);
    $page = hiPage($user);
    expect(array_values(array_unique(array_column($page['data'], 'kind'))))->toBe(['service_reports', 'projects'])
        ->and(json_encode($page))->toContain('SR-1')->toContain('P-00001')->not->toContain('P-00002')->not->toContain('SR-2')->not->toContain('SR-4')->not->toContain('SR-5')->not->toContain('INV-1')->not->toContain('invoices');

    $this->actingAs(User::factory()->create())->get("/crm/companies/{$this->company->id}/history")->assertForbidden();
});

it('filters by kind and year, and an old address still opens', function () {
    hiProject($this->company, ['number' => 'P-00001', 'start_date' => '2025-10-01']);
    hiInvoice($this->company, 'INV-1', '2025-12-04');
    hiInvoice($this->company, 'INV-2', '2026-01-04');
    expect(hiTexts(hiPage($this->admin, '?kind=invoices&year=2025')))->toBe(['2025-12-04 invoice INV-1'])
        ->and(hiPage($this->admin, '?kind=invoices&year=2025')['years'])->toBe(['2026', '2025'])
        // The chosen year stays in the list also when this kind has nothing in it.
        ->and(hiPage($this->admin, '?kind=projects&year=2026')['years'])->toBe(['2026', '2025'])
        ->and(hiTexts(hiPage($this->admin, '?year=2025')))->toBe(['2025-12-04 invoice INV-1', '2025-10-01 started P-00001'])
        ->and(hiPage($this->admin, '?kind=nothing')['data'])->toBe([])
        ->and(hiPage($this->admin, '?year=no&page=99')['data'])->toHaveCount(3)
        ->and(hiPage($this->admin, '?kind[]=x&year[]=y&page=-1')['data'])->toHaveCount(3);
});

it('calls money given back a refund and a down payment by its name', function () {
    $invoice = hiInvoice($this->company, 'INV-1', '2026-12-04', ['advance' => true]);
    InvoicePayment::query()->create(['invoice_id' => $invoice->id, 'paid_on' => '2026-12-10', 'amount_minor' => 4_000, 'recorded_by' => $this->admin->id]);
    InvoicePayment::query()->create(['invoice_id' => $invoice->id, 'paid_on' => '2026-12-11', 'amount_minor' => -4_000, 'recorded_by' => $this->admin->id]);
    $page = hiPage($this->admin);
    expect(hiTexts($page))->toBe(['2026-12-11 refunded INV-1', '2026-12-10 paid INV-1', '2026-12-04 down_payment INV-1'])
        ->and(__($page['data'][0]['text'], $page['data'][0]['args']))->toContain('INV-1')->not->toContain('client_event');
});

it('leaves out a module that is off', function () {
    hiInvoice($this->company, 'INV-1', '2026-12-04');
    hiProject($this->company, ['number' => 'P-00001', 'start_date' => '2026-10-01']);
    app(TenantModules::class)->disable('quotes');
    app()->forgetScopedInstances();
    app(TenantModules::class)->disable('invoices');
    expect(hiTexts(hiPage($this->admin)))->toBe(['2026-10-01 started P-00001']);
});

it('shows 50 of 5,000 at once without a query for each', function () {
    $row = hiInvoice($this->company, 'INV-0', '2026-01-01')->getAttributes();
    foreach (array_chunk(range(1, 5_000), 100) as $chunk) {
        DB::table('invoices')->insert(array_map(fn (int $n): array => [...$row, 'id' => (string) Str::ulid(), 'number' => "INV-{$n}", 'issue_date' => sprintf('%d-%02d-10', 2020 + $n % 7, 1 + $n % 12)], $chunk));
    }
    hiPage($this->admin);
    DB::enableQueryLog();
    $page = hiPage($this->admin, '?page=101');
    expect($page['page'])->toBe(101)->and($page['pages'])->toBe(101)->and($page['data'])->toHaveCount(1)
        ->and(count(DB::getQueryLog()))->toBeLessThan(60)
        ->and(hiPage($this->admin)['data'])->toHaveCount(50);
});

it('gives the list over the API, only for the modules the token reads', function () {
    hiInvoice($this->company, 'INV-1', '2026-12-04');
    hiProject($this->company, ['number' => 'P-00001', 'start_date' => '2026-10-01']);
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage'], null);
    app()->forgetScopedInstances();
    $url = "/api/v1/crm/companies/{$this->company->id}/history";
    Sanctum::actingAs($this->admin->fresh(), ['crm:read']);
    $this->getJson($url)->assertOk()->assertJsonPath('data', [])->assertJsonPath('kinds', []);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->admin->fresh(), ['crm:read', 'invoices:read']);
    $this->getJson($url)->assertOk()->assertJsonPath('kinds', ['invoices'])->assertJsonPath('data.0.args.number', 'INV-1')->assertJsonPath('data.0.text', 'invoices:client_event.invoice');
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->admin->fresh(), ['invoices:read']);
    $this->getJson($url)->assertForbidden();
});
