<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\SkippedStep;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\SavedViews\SavedView;
use App\SecondLook\SecondLook;
use App\Settings\Settings;
use App\Tenancy\BelongsToTenant;
use App\Tenancy\TenantContext;
use App\Users\Department;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Modules\Absences\Domain\Absences;
use Modules\Absences\Domain\CompanyDay;
use Modules\Absences\Domain\UsualWeek;
use Modules\Ai\Domain\AiRequest;
use Modules\Ai\Domain\Provider;
use Modules\Automation\Domain\Rules;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankMatch;
use Modules\Bank\Domain\BankReceipt;
use Modules\Bank\Domain\BankRule;
use Modules\Bank\Domain\BankSupplierPayout;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\CashBook;
use Modules\Bank\Domain\Statements;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Crm\Domain\Contact;
use Modules\Crm\Domain\ExemptionCertificate;
use Modules\Expenses\Domain\Expense;
use Modules\Expenses\Domain\ExpenseRate;
use Modules\Invoices\Domain\CatalogItem;
use Modules\Invoices\Domain\CustomerLook;
use Modules\Invoices\Domain\DocumentLook;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDelivery;
use Modules\Invoices\Domain\InvoiceDesignVersion;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\RecurringInvoice;
use Modules\Invoices\Domain\SalesTaxRate;
use Modules\Invoices\Domain\Stock;
use Modules\Invoices\Domain\TextBlock;
use Modules\Projects\Domain\Contract;
use Modules\Projects\Domain\Milestone;
use Modules\Projects\Domain\Plan;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectCheck;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\ProjectTemplate;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Quotes\Domain\DeliveryNote;
use Modules\Quotes\Domain\QuoteFiles;
use Modules\Quotes\Domain\Quotes;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\RateRule;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\SurchargeRule;
use Modules\Rates\Domain\UserJobRole;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ReportTemplate;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timers;
use Modules\Timesheets\Domain\Timesheets;
use Modules\Work\Domain\CustomField;
use Modules\Work\Domain\Issue;
use Modules\Work\Domain\IssueCheck;
use Modules\Work\Domain\IssueEvent;
use Modules\Work\Domain\IssueLink;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueTime;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use Modules\Work\Domain\Sprint;
use Modules\Work\Domain\WorkFilter;
use Modules\Workflow\Domain\Definitions;
use Modules\Workflow\Domain\WorkflowDefinition;

/*
 * S-0902, S-0906: every module route over HTTP, from a second tenant with the ids
 * of the first, and from users without the right. Routes are read from the router,
 * so a new one fails here until it is covered.
 */

beforeEach(function () {
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    app(TenantModules::class)->enable('absences');
    app(TenantModules::class)->enable('quotes');
    app(TenantModules::class)->enable('expenses');
    foreach (['work', 'automation', 'ai', 'bank'] as $more) {
        app(TenantModules::class)->enable($more);
    }
    $this->home = $this->tenant;
    $this->ids = xtWorld();
    $this->before = xtState();
    $this->other = Tenant::factory()->withDomain('other.test')->create();
    [$this->intruder, $this->foreignProject] = app(TenantContext::class)->run($this->other, function () {
        app(TenantModules::class)->enable('invoices');
        app(TenantModules::class)->enable('absences');
        app(TenantModules::class)->enable('quotes');
        app(TenantModules::class)->enable('expenses');
        foreach (['work', 'automation', 'ai', 'bank'] as $more) {
            app(TenantModules::class)->enable($more);
        }
        app()->forgetScopedInstances();
        $intruder = xtUser('admin');
        $company = Company::query()->create(['number' => 'C-00001', 'name' => 'Intruder customer', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
        $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Intruder project', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);

        return [$intruder, $project];
    });
    app()->forgetScopedInstances();
    $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function xtUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

/** @return array<string, string> route parameter => id of the first tenant */
function xtWorld(): array
{
    $admin = xtUser('admin');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $admin);
    app()->forgetScopedInstances();
    $company = app(Companies::class)->create([
        'company' => ['name' => 'Victim customer', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'zugferd'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE'],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
        'contacts' => [['last_name' => 'Billing', 'email' => 'billing@customer.test', 'invoice_recipient' => true]],
    ], $admin);
    $project = Project::query()->create(['number' => 'P-00001', 'name' => 'Victim project', 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $contract = Contract::query()->create(['project_id' => $project->id, 'number' => 'SOW-1', 'contract_type' => 'time_and_material', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0]);
    $package = app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true, 'contract_id' => $contract->id], null);
    $worker = xtUser('employee');
    $member = ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $worker->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app()->forgetScopedInstances();
    $rule = app(Rates::class)->add('tenant', null, '100', 'EUR', '2026-01-01', $admin);
    $jobRole = JobRole::query()->create(['name' => 'Junior Consultant']);
    $assignment = UserJobRole::query()->create(['user_id' => $worker->id, 'job_role_id' => $jobRole->id, 'valid_from' => '2026-01-01']);
    $approved = app(Timesheets::class)->book($worker, $package->id, '2026-10-05', 60, 'Analysis');
    app(Timesheets::class)->submitWeek($worker, '2026-10-05');
    app(Timesheets::class)->approve($admin, [$approved->id]);
    $submitted = app(Timesheets::class)->book($worker, $package->id, '2026-10-13', 30, 'Waiting');
    app(Timesheets::class)->submitWeek($worker, '2026-10-13');
    // A running timer of the first tenant, which no request of the second may stop.
    app(Timers::class)->start($worker, $package->id);
    $report = app(Reports::class)->generate($project->id, '2026-10-01', '2026-10-31', true, $admin);
    $reportTemplate = ReportTemplate::query()->create(['company_id' => null, 'locale' => null, 'place' => '-:-', 'file_id' => StoredFile::query()->create(['disk' => 'local', 'storage_key' => 'victim.docx', 'original_name' => 'Victim.docx', 'mime_type' => 'application/zip', 'size_bytes' => 1, 'sha256' => str_repeat('0', 64), 'scan_status' => 'clean', 'context' => 'report_templates', 'uploaded_by' => $admin->id])->id, 'created_by' => $admin->id]);
    $line = ['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard'];
    $draft = app(Invoices::class)->draft($company->id, '2026-10-01', '2026-10-31', [$line], $admin);
    $issued = app(Invoices::class)->finalizeUnseen(app(Invoices::class)->draft($company->id, '2026-10-01', '2026-10-31', [$line], $admin), $admin);
    // A mail of that invoice that failed and waits to be sent again.
    $delivery = InvoiceDelivery::query()->create(['invoice_id' => $issued->id, 'recipient' => 'billing@customer.test', 'status' => 'failed', 'sent_by' => $admin->id]);
    // An absence of the first tenant that waits, and a day off of its company.
    $absence = app(Absences::class)->request($worker, ['type' => 'vacation', 'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'half_start' => false, 'half_end' => false, 'note' => 'Victim note', 'deputy_id' => null]);
    $companyDay = CompanyDay::query()->create(['day' => '2026-12-24', 'name' => 'Victim closure']);
    // A quote of the first tenant that waits for its customer.
    $quote = app(Quotes::class)->create($company->id, 'Victim quote', $admin);
    app(Quotes::class)->save($quote, ['title' => 'Victim quote', 'valid_until' => '2026-12-31', 'discount_ppm' => 0, 'intro' => null, 'closing' => null, 'lines' => [['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Victim work', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '100', 'unit_cost' => '60', 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included']]], $admin, true);
    $quoteFile = app(QuoteFiles::class)->add($quote, UploadedFile::fake()->createWithContent('victim-quote.txt', 'Victim drawing'), $admin);
    app(Quotes::class)->send($quote, [], $admin);
    // An expense of the first tenant that waits, and the rate it was counted at.
    $expenseRate = ExpenseRate::query()->create(['type' => 'mileage', 'name' => 'Victim car', 'rate' => '0.30', 'currency' => 'EUR', 'valid_from' => '2026-01-01']);
    $expense = Expense::query()->create(['user_id' => $worker->id, 'project_id' => $project->id, 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Victim trip', 'quantity' => '10', 'rate_id' => $expenseRate->id, 'unit_rate' => '0.30', 'amount_minor' => 300, 'tax_minor' => 0, 'currency' => 'EUR', 'rebillable' => true, 'status' => 'submitted']);
    // Tasks, rules, plans and AI of the first tenant.
    $task = fn (string $title): Issue => app(Issues::class)->create($project->id, ['title' => $title, 'issue_type_id' => array_find(app(IssueTypes::class)->all(), fn (IssueType $t): bool => $t->standard === 'task')->id], [], $admin);
    [$issue, $otherIssue] = [$task('Victim task'), $task('Victim task two')];
    $comment = app(Issues::class)->comment($issue, 'Victim comment', $admin);
    app(Issues::class)->link($issue, 'blocks', $otherIssue, $admin);
    $file = app(Issues::class)->attach($issue, UploadedFile::fake()->createWithContent('victim.txt', 'Victim text'), $admin);
    $time = IssueTime::query()->create(['issue_id' => $issue->id, 'user_id' => $worker->id, 'work_date' => '2026-11-03', 'minutes' => 15, 'note' => 'Victim time', 'time_entry_id' => $approved->id]);
    $sprint = Sprint::query()->create(['project_id' => $project->id, 'name' => 'Victim sprint', 'state' => 'planned']);
    $filter = WorkFilter::query()->create(['owner_id' => $admin->id, 'name' => 'Victim filter', 'query' => 'done = no', 'shared' => true]);
    $field = CustomField::query()->create(['name' => 'Victim field', 'kind' => 'text', 'required' => false, 'active' => true, 'sort_order' => 1]);
    $auto = app(Rules::class)->save(null, 'Victim rule', $project->id, ['trigger' => 'work.created', 'on' => [], 'query' => '', 'steps' => [['do' => 'work.comment', 'settings' => ['text' => 'Victim text']]]], null, $admin);
    $milestone = Milestone::query()->create(['project_id' => $project->id, 'name' => 'Victim milestone', 'due_date' => '2026-12-01', 'status' => 'open', 'billing_relevant' => false]);
    $planLink = app(Plan::class)->link($project, 'package:'.$package->id, 'milestone:'.$milestone->id, 'FS', 0, $admin);
    $template = ProjectTemplate::query()->create(['payload' => ['name' => 'Victim template']]);
    $recurring = RecurringInvoice::query()->create(['company_id' => $company->id, 'title' => 'Victim plan', 'starts_on' => '2027-01-01', 'months' => 1, 'in_advance' => true, 'currency' => 'EUR', 'lines' => [$line], 'periods_done' => 0, 'created_by' => $admin->id]);
    $salesTax = SalesTaxRate::query()->create(['state' => 'TX', 'level' => 'state', 'name' => 'Victim tax', 'rate_ppm' => 62500, 'taxes_services' => false, 'valid_from' => '2026-01-01']);
    $surcharge = SurchargeRule::query()->create(['kind' => 'sunday', 'scope' => 'tenant', 'mode' => 'percent', 'value' => '50', 'valid_from' => '2026-01-01']);
    $certificate = ExemptionCertificate::query()->create(['company_id' => $company->id, 'state' => 'TX', 'number' => 'VICTIM-1', 'reason' => 'resale', 'valid_from' => '2026-01-01']);
    $provider = Provider::query()->create(['name' => 'Victim provider', 'kind' => 'openai', 'url' => 'https://ai.example.test/v1', 'api_key' => 'victim-key', 'model' => 'm', 'input_price' => 0, 'output_price' => 0]);
    $asked = AiRequest::query()->create(['user_id' => $admin->id, 'use_case' => 'timesheets.texts', 'provider' => 'Victim provider', 'model' => 'm', 'categories' => [], 'status' => 'ok', 'input_hash' => str_repeat('0', 64)]);
    app()->forgetScopedInstances();

    $bankAccount = app(Accounts::class)->create(['name' => 'Victim account', 'currency' => 'EUR', 'iban' => 'DE89 3704 0044 0532 0130 00'], $admin);
    app(Statements::class)->import($bankAccount, UploadedFile::fake()->createWithContent('victim.xml', '<?xml version="1.0"?><Document><BkToCstmrStmt><Stmt><Id>V-1</Id><Acct><Id><IBAN>DE89370400440532013000</IBAN></Id><Ccy>EUR</Ccy></Acct><Ntry><Amt Ccy="EUR">1.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><BookgDt><Dt>2026-10-01</Dt></BookgDt></Ntry></Stmt></BkToCstmrStmt></Document>'), $admin);
    $textBlock = TextBlock::query()->create(['kind' => 'closing', 'locale' => 'en', 'name' => 'Victim block', 'body' => 'Victim text', 'created_by' => $admin->id]);
    $catalogItem = CatalogItem::query()->create(['name' => 'Victim item', 'description' => 'Victim line', 'unit' => 'piece', 'unit_price' => '10.00', 'currency' => 'EUR', 'locale' => 'en', 'rate_class' => 'standard', 'created_by' => $admin->id]);
    // S-1741: the item keeps stock and has a movement.
    $catalogItem->forceFill(['stock_kept' => true])->save();
    app(Stock::class)->record($catalogItem->id, 'receipt', 10_000, null, $admin);
    $bankTransaction = BankTransaction::query()->where('account_id', $bankAccount->id)->firstOrFail();
    $bankMatch = BankMatch::query()->create(['transaction_id' => $bankTransaction->id, 'invoice_id' => $issued->id, 'payment_id' => strtolower((string) Str::ulid()), 'amount_minor' => 100, 'rank' => 'manual', 'confirmed_on' => '2026-10-02', 'confirmed_by' => $admin->id]);
    BankSupplierPayout::query()->create(['transaction_id' => $bankTransaction->id, 'invoice_id' => $issued->id, 'payment_id' => strtolower((string) Str::ulid()), 'amount_minor' => 100, 'confirmed_on' => '2026-10-02', 'confirmed_by' => $admin->id]);
    BankRule::query()->create(['iban_hash' => str_repeat('0', 64), 'company_id' => $company->id, 'match_id' => $bankMatch->id, 'created_by' => $admin->id]);

    $cash = app(CashBook::class)->enter(['day' => '2026-10-01', 'amount_minor' => 100, 'description' => 'Victim cash', 'reference' => null], $admin);

    return [
        // Where modules use the same word, "<module>.<parameter>".
        'view' => SavedView::query()->create(['owner_id' => $admin->id, 'list' => 'invoices', 'name' => 'Victim view', 'address' => ['status' => 'open'], 'shared' => true])->id,
        'issue' => $issue->id, 'comment' => $comment->id, 'event' => IssueEvent::query()->create(['issue_id' => $issue->id, 'field' => 'title', 'old_value' => 'Old', 'new_value' => 'New', 'occurred_at' => now()])->id, 'work.link' => IssueLink::query()->sole()->id, 'check' => IssueCheck::query()->create(['issue_id' => $issue->id, 'text' => 'Point', 'done' => false, 'sort_order' => 1])->id, 'file' => $file->id, 'time' => $time->id, 'sprint' => $sprint->id, 'filter' => $filter->id, 'field' => $field->id, 'work.type' => IssueType::query()->orderBy('id')->firstOrFail()->id,
        'automation.rule' => $auto->id, 'workflow' => WorkflowDefinition::query()->orderBy('id')->firstOrFail()->id, 'milestone' => $milestone->id, 'projects.link' => $planLink->id, 'point' => ProjectCheck::query()->create(['project_id' => $project->id, 'text' => 'Victim point', 'sort_order' => 9])->id, 'item' => $package->id, 'template' => $template->id,
        'plan' => $recurring->id, 'rate' => $salesTax->id, 'surcharge' => $surcharge->id, 'certificate' => $certificate->id, 'provider' => $provider->id, 'asked' => $asked->id,
        'company' => $company->id, 'project' => $project->id, 'contract' => $contract->id, 'package' => $package->id, 'member' => $member->id, 'rule' => $rule->id,
        'entry' => $approved->id, 'report' => $report->id, 'service_reports.template' => $reportTemplate->id, 'invoice' => $issued->id, 'delivery' => $delivery->id, 'assignment' => $assignment->id, 'role' => $jobRole->id,
        'absence' => $absence->id, 'person' => $worker->id, 'company_day' => $companyDay->id, 'quote' => $quote->id, 'quotes.file' => $quoteFile->id, 'quotes.note' => DeliveryNote::query()->create(['quote_id' => $quote->id, 'number' => 'DN-2026-9999', 'issued_on' => '2026-11-05', 'snapshot' => '{}', 'content_hash' => hash('sha256', '{}'), 'created_by' => $admin->id])->id, 'expense' => $expense->id, 'expense_rate' => $expenseRate->id,
        'block' => $textBlock->id, 'item' => $catalogItem->id, 'account' => $bankAccount->id, 'statement' => $bankTransaction->statement_id, 'transaction' => $bankTransaction->id, 'match' => $bankMatch->id, 'receipt' => BankReceipt::query()->create(['transaction_id' => $bankTransaction->id, 'file_id' => StoredFile::query()->where('context', '!=', '')->firstOrFail()->id, 'added_by' => $admin->id])->id,
        'cash' => $cash->id, 'week' => UsualWeek::query()->create(['valid_from' => '2026-01-05', 'minutes' => [480, 480, 480, 480, 480, 0, 0], 'created_by' => $admin->id])->id,
        'quotes.look' => SecondLook::query()->create(['record_type' => 'quotes', 'record_id' => $quote->id, 'action' => 'send', 'mark' => str_repeat('0', 64), 'amount_minor' => 100, 'currency' => 'EUR', 'status' => 'open', 'asked_by' => $admin->id])->id,
        'look' => tap(DocumentLook::query()->create(['name' => 'Victim look', 'options' => ['layout' => 'modern']]), fn (DocumentLook $look) => CustomerLook::query()->create(['company_id' => $company->id, 'document_look_id' => $look->id]))->id,
        'invoices.version' => InvoiceDesignVersion::query()->create(['options' => ['layout' => 'modern'], 'created_by' => $admin->id])->id,
        // Not in addresses.
        'draft' => $draft->id, 'submitted' => $submitted->id, 'worker' => $worker->id, 'job_role' => $jobRole->id,
    ];
}

/**
 * The tenant-owned models of the Community modules, read from the folders, so
 * a new model is part of "changes nothing" without being listed here.
 *
 * @return list<class-string<Model>>
 */
function xtModuleModels(): array
{
    $models = [];
    foreach (glob(base_path('modules/*/Domain/*.php')) ?: [] as $file) {
        $class = 'Modules\\'.basename(dirname($file, 2)).'\\Domain\\'.basename($file, '.php');
        if (class_exists($class) && is_subclass_of($class, Model::class) && in_array(BelongsToTenant::class, class_uses_recursive($class), true)) {
            $models[] = $class;
        }
    }

    return $models;
}

/** @return array<string, string> everything of the first tenant, as stored */
function xtState(): array
{
    return app(TenantContext::class)->run(test()->home, function (): array {
        $state = [];
        // Every model of every module (BL-033), and what a second person was asked about (S-1890).
        foreach ([...xtModuleModels(), SecondLook::class] as $model) {
            $state[$model] = $model::query()->orderBy('id')->get()->toJson();
        }

        return $state;
    });
}

/** @return array<string, mixed> input that passes validation, so a refusal is about the right and not about the input */
function xtPayload(string $name): array
{
    $both = fn (string $route, array $input): array => [$route => $input, "api.v1.{$route}" => $input];
    $company = ['name' => 'Taken over', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 1, 'einvoice_format' => 'pdf'];

    return [
        // The same for the web and the API.
        ...$both('ai.decide', ['accepted' => true]),
        'bank.accounts.store' => ['name' => 'Taken over', 'currency' => 'EUR', 'iban' => 'GB82 WEST 1234 5698 7654 32'],
        ...$both('bank.transactions.match', ['invoice_id' => test()->ids['invoice']]),
        ...$both('bank.matches.undo', []),
        ...$both('bank.transactions.ignore', []),
        ...$both('bank.transactions.forget', []),
        ...$both('bank.accounts.match_clear', ['items' => [['transaction_id' => test()->ids['transaction'], 'invoice_id' => test()->ids['invoice'], 'amount_minor' => 1]]]),
        ...$both('bank.transactions.payout', ['expense_ids' => [test()->ids['expense']]]),
        ...$both('bank.transactions.payout_undo', []),
        ...$both('bank.transactions.supplier', ['invoice_id' => test()->ids['invoice']]),
        ...$both('bank.transactions.supplier_undo', []),
        ...$both('bank.cash.correct', ['reason' => 'Taken over']),
        ...$both('bank.receipts.add', ['receipt' => UploadedFile::fake()->image('receipt.png', 10, 10)]),
        ...$both('bank.accounts.import', ['file' => UploadedFile::fake()->createWithContent('statement.xml', '<a/>')]),
        ...$both('automation.update', ['name' => 'Taken over', 'trigger' => 'work.created', 'steps' => [['do' => 'work.comment', 'settings' => ['text' => 'x']]], 'version' => 1]),
        ...$both('automation.switch', ['enabled' => false]),
        ...$both('automation.runs_as', ['runs_as' => null, 'version' => 1]),
        ...$both('automation.start', ['item' => test()->ids['issue']]),
        'projects.templates.start' => $begin = ['name' => 'Taken over', 'company_id' => test()->foreignProject->company_id, 'billing_model' => 'internal', 'currency' => 'EUR', 'start_date' => '2026-12-01'],
        'api.v1.projects.templates.start' => $begin,
        'projects.template' => ['name' => 'Taken over'],
        'api.v1.projects.templates.keep' => ['name' => 'Taken over'],
        ...$both('projects.plan.links.store', ['from' => 'package:'.test()->ids['package'], 'to' => 'milestone:'.test()->ids['milestone'], 'kind' => 'FS']),
        ...$both('projects.plan.milestones.update', ['name' => 'Taken over', 'due_date' => '2026-12-02']),
        ...$both('work.types.update', ['name' => 'Taken over', 'level' => 1, 'workflow_id' => app(TenantContext::class)->run(test()->other, fn (): string => app(Definitions::class)->standard('simple')->id), 'active' => false]),
        ...$both('work.fields.update', ['name' => 'Taken over', 'kind' => 'text', 'required' => false, 'active' => false]),
        ...$both('work.filters.update', ['name' => 'Taken over', 'pql' => 'assignee IS EMPTY', 'shared' => false]),
        ...$both('rates.surcharges.end', ['valid_to' => '2026-12-31']),
        ...$both('invoices.sales_tax.end', ['valid_to' => '2026-12-31']),
        'crm.companies.update' => $company,
        'api.v1.crm.companies.update' => $company,
        'projects.update' => ['name' => 'Taken over', 'company_id' => test()->ids['company'], 'billing_model' => 'internal', 'currency' => 'EUR'],
        'projects.members.store' => ['user_id' => test()->intruder->id, 'project_role_id' => test()->intruder->id],
        'projects.contracts.store' => ['number' => 'X', 'contract_type' => 'retainer', 'status' => 'active', 'rounding_minutes' => 1, 'minimum_minutes' => 0],
        'projects.contracts.update' => ['number' => 'X', 'contract_type' => 'retainer', 'status' => 'closed', 'rounding_minutes' => 60, 'minimum_minutes' => 0],
        'projects.wbs.store' => ['name' => 'X', 'billable' => true],
        'projects.wbs.update' => ['name' => 'X', 'billable' => false],
        ...$both('projects.wbs.move', ['parent_id' => null, 'place' => 0]),
        'api.v1.projects.wbs.people' => ['owner_id' => null, 'assignee_ids' => []],
        'rates.end' => ['valid_to' => '2026-12-31'],
        'api.v1.rates.rules.end' => ['valid_to' => '2026-12-31'],
        'rates.update_job_role' => ['name' => 'Renamed'],
        'api.v1.rates.job_roles.update' => ['name' => 'Renamed'],
        'rates.end_role' => ['valid_to' => '2026-10-31'],
        'api.v1.rates.end_role' => ['valid_to' => '2026-10-31'],
        'rates.entry_rate' => ['rate' => '1', 'currency' => 'EUR', 'reason' => 'A reason that is long enough'],
        'api.v1.rates.entry_rate' => ['rate' => '1', 'currency' => 'EUR', 'reason' => 'A reason that is long enough'],
        'absences.people.update' => ['year' => 2026, 'halves' => 1, 'carried_halves' => 0],
        'api.v1.absences.people.update' => ['year' => 2026, 'halves' => 1, 'carried_halves' => 0],
        ...$both('quotes.looks.decide', ['approved' => true]),
        ...$both('invoices.looks.decide', ['approved' => true]),
        'quotes.deliver' => $delivery = ['quantities' => [1 => '1']],
        'api.v1.quotes.deliver' => $delivery,
        ...$both('invoices.catalog.movements.store', ['kind' => 'receipt', 'quantity' => '1']),
        ...$both('invoices.design.looks.update', ['name' => 'Taken over', 'layout' => 'classic']),
        ...$both('invoices.looks.customer', ['look' => null]),
        ...$both('invoices.looks.invoice', ['look' => null]),
        ...$both('quotes.look', ['look' => null]),
        ...$both('invoices.text_blocks.update', ['name' => 'Taken over', 'body' => 'Taken over']),
        'quotes.delivery_cancel' => $takeBack = ['reason' => 'Taken over'],
        'api.v1.quotes.delivery_cancel' => $takeBack,
        'quotes.update' => $quote = ['title' => 'Taken over', 'valid_until' => '2026-12-31', 'lines' => []],
        'api.v1.quotes.update' => $quote,
        ...$both('quotes.live_preview', ['title' => 'Taken over', 'valid_until' => '2026-12-31', 'lines' => []]),
        'quotes.decide' => $decision = ['decision' => 'accept', 'decided_on' => '2026-11-05'],
        'api.v1.quotes.decide' => $decision,
        'quotes.accept_invoice' => $acceptInvoice = ['decided_on' => '2026-11-05', 'name' => 'Buyer'],
        'api.v1.quotes.accept_invoice' => $acceptInvoice,
        'quotes.project' => $start = ['name' => 'Taken over', 'start_date' => '2026-12-01'],
        'api.v1.quotes.project' => $start,
        'expenses.update' => $trip = ['project_id' => test()->ids['project'], 'type' => 'mileage', 'spent_on' => '2026-11-03', 'description' => 'Taken over', 'quantity' => '1'],
        'api.v1.expenses.update' => $trip,
        'expenses.rates.end' => ['valid_to' => '2026-11-03'],
        'api.v1.expenses.rates.end' => ['valid_to' => '2026-11-03'],
        'invoices.expenses.store' => ['ids' => [test()->ids['expense']]],
        'api.v1.invoices.expenses.store' => ['ids' => [test()->ids['expense']]],
        'timesheets.correct' => ['minutes' => 0, 'reason' => 'x'],
        'api.v1.timesheets.correct' => ['minutes' => 0, 'reason' => 'x'],
        'timesheets.approvals.decide' => ['ids' => [test()->ids['submitted']], 'decision' => 'approve'],
        'service_reports.store' => ['project_id' => test()->ids['project'], 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'],
        ...$both('service_reports.live_preview', ['project_id' => test()->ids['project'], 'period_from' => '2026-10-01', 'period_to' => '2026-10-31']),
        'invoices.update' => ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => []],
        'invoices.live_preview' => ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => []],
        'api.v1.invoices.live_preview' => ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => []],
        'invoices.finalize' => ['seen' => str_repeat('0', 64)],
        'invoices.credit' => ['reason' => 'x', 'lines' => ['1' => '1']],
        'invoices.tax_case' => ['case' => 'DE_DOMESTIC_REDUCED', 'reason' => 'A reason that is long enough'],
        'invoices.pay' => ['amount' => '1', 'paid_on' => '2026-11-05'],
        'invoices.send' => ['recipients' => ['billing@customer.test']],
        'invoices.fiscal' => ['fiscal_reference' => 'FR-TEST-0001'],
        'invoices.draft_fiscal' => ['fiscal_reference' => 'FR-TEST-0001'],
        'api.v1.invoices.update' => ['service_from' => '2026-10-01', 'service_to' => '2026-10-31', 'lines' => []],
        'api.v1.invoices.finalize' => ['seen' => str_repeat('0', 64)],
        'api.v1.invoices.credit' => ['reason' => 'x', 'lines' => ['1' => '1']],
        'api.v1.invoices.tax_case' => ['case' => 'DE_DOMESTIC_REDUCED', 'reason' => 'A reason that is long enough'],
        'api.v1.invoices.pay' => ['amount' => '1', 'paid_on' => '2026-11-05'],
        'api.v1.invoices.currency' => ['currency' => 'BAM'],
        'api.v1.invoices.send' => ['recipients' => ['billing@customer.test']],
        'api.v1.invoices.fiscal' => ['fiscal_reference' => 'FR-TEST-0001'],
    ][$name] ?? [];
}

/**
 * The address of a route on a host; a signed route (S-0954) gets a valid
 * signature for the user, so the checks behind the signature are tested.
 *
 * @param  array<string, string>|null  $signed  route parameters of a signed route
 */
function xtUrl(string $root, string $name, string $path, ?array $signed): string
{
    if ($signed === null) {
        return "{$root}/{$path}";
    }
    URL::forceRootUrl($root);
    try {
        return URL::temporarySignedRoute($name, now()->addMinutes(5), [...$signed, 'for' => auth()->id()]);
    } finally {
        URL::forceRootUrl(null);
    }
}

/** @return list<array{0: string, 1: string, 2: string, 3: array<string, string>|null}> name, method, path of every module route, parameters of a signed one */
function xtRoutes(bool $api, bool $withIdsOnly): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RouteDefinition $route */
        $module = collect($route->gatherMiddleware())->first(fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'module:'));
        // Modules under ee/ need a license and are not in every installation: their own tests cover them.
        $licensed = $module !== null && ! is_dir(base_path('modules/'.str_replace('_', '', ucwords(substr($module, 7), '_'))));
        if ($module === null || $licensed || str_starts_with($route->uri(), 'api/') !== $api || ($withIdsOnly && $route->parameterNames() === [])) {
            continue;
        }
        $key = substr($module, 7);
        $path = $route->uri();
        $parameters = [];
        foreach ($route->parameterNames() as $parameter) {
            // No ids: the file format of a report download, what a plan entry is, what AI is used for, the number of a version of a workflow, a language nobody has.
            $value = ['format' => 'pdf', 'service_reports.locale' => 'zz', 'projects.type' => 'package', 'use' => 'timesheets.texts', 'workflow.version' => '1'][in_array($parameter, ['type', 'version', 'locale'], true) ? "{$key}.{$parameter}" : $parameter] ?? test()->ids["{$key}.{$parameter}"] ?? null;
            if ($value === null) {
                expect(test()->ids)->toHaveKey($parameter);
                $value = test()->ids[$parameter];
            }
            $path = str_replace('{'.$parameter.'}', $value, $path);
            $parameters[$parameter] = $value;
        }
        $routes[] = [(string) $route->getName(), array_values(array_diff($route->methods(), ['HEAD']))[0], $path, in_array('signed', $route->gatherMiddleware(), true) ? $parameters : null];
    }
    expect($routes)->not->toBe([]);

    return $routes;
}

it('compares every model of every module', function () {
    expect(xtModuleModels())->toContain(Company::class, Invoice::class, ServiceReport::class, TimeEntry::class, RateRule::class, ProjectMember::class)
        ->and(count(xtModuleModels()))->toBeGreaterThanOrEqual(26)
        ->and(array_keys($this->before))->toHaveCount(count(xtModuleModels()) + 1);
});

it('answers every web address with an id of another tenant as missing and changes nothing', function () {
    $this->actingAs($this->intruder);
    // The same user works in the own tenant: the refusals below are about the ids.
    $this->get('http://other.test/invoices')->assertOk();
    $this->get("http://other.test/projects/{$this->foreignProject->id}")->assertOk();

    $wrong = [];
    foreach (xtRoutes(false, true) as [$name, $method, $path, $signed]) {
        foreach ($name !== '' && str_starts_with($name, 'invoices.') ? [$path, str_replace($this->ids['invoice'], $this->ids['draft'], $path)] : [$path] as $address) {
            $status = $this->call($method, xtUrl('http://other.test', $name, $address, $signed), xtPayload($name))->getStatusCode();
            if ($status !== 404) {
                $wrong[] = "{$method} {$name}: {$status}";
            }
        }
    }

    expect($wrong)->toBe([])->and(xtState())->toBe($this->before);
});

it('answers every API address with an id of another tenant as missing and changes nothing', function () {
    $secret = app(TenantContext::class)->run($this->other, fn (): string => app(ApiTokens::class)->create($this->intruder, 't', ['crm:read', 'crm:write', 'projects:read', 'projects:write', 'timesheets:read', 'timesheets:write', 'timesheets:approve', 'service_reports:read', 'service_reports:write', 'invoices:read', 'invoices:write', 'invoices:issue', 'rates:write', 'absences:read', 'absences:write', 'rates:read', 'quotes:read', 'quotes:write', 'expenses:read', 'expenses:write', 'work:read', 'work:write', 'workflow:read', 'workflow:write', 'automation:read', 'automation:write', 'ai:read', 'ai:write', 'bank:read', 'bank:write', 'core:admin'], 30)['secret']);
    // More addresses than requests a minute.
    RateLimiter::for('api', fn (): Limit => Limit::none());
    RateLimiter::for('api-ip', fn (): Limit => Limit::none());
    $this->withToken($secret)->getJson('http://other.test/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->foreignProject->id);
    $this->getJson('http://other.test/api/v1/crm/companies')->assertOk()->assertJsonCount(1, 'data');

    $wrong = [];
    foreach (xtRoutes(true, true) as [$name, $method, $path]) {
        $status = $this->json($method, "http://other.test/{$path}", xtPayload($name))->getStatusCode();
        if ($status !== 404) {
            $wrong[] = "{$method} {$name}: {$status}";
        }
    }
    expect($wrong)->toBe([]);
    $this->postJson('http://other.test/api/v1/invoices/from-report', ['report_id' => $this->ids['report']])->assertNotFound();
    $this->postJson('http://other.test/api/v1/service-reports/draft-preview', ['project_id' => $this->ids['project'], 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'])->assertNotFound();
    $this->putJson('http://other.test/api/v1/timesheets/entries', ['work_package_id' => $this->ids['package'], 'date' => '2026-11-03', 'minutes' => 60])->assertUnprocessable();
    $this->getJson('http://other.test/api/v1/timesheets/entries?from=2026-10-01&to=2026-10-31')->assertOk()->assertJsonCount(0, 'data');
    // The intruder has no timer; the running timer of the first tenant stays.
    $this->postJson('http://other.test/api/v1/timesheets/timer/stop', ['ended_at' => '2026-11-05T09:00'])->assertOk()->assertExactJson(['minutes' => 0]);
    expect(xtState())->toBe($this->before);
});

it('never accepts the token of one tenant at another', function () {
    $secret = app(TenantContext::class)->run($this->other, fn (): string => app(ApiTokens::class)->create($this->intruder, 't', ['projects:read'], 30)['secret']);

    $this->withToken($secret)->getJson('http://localhost/api/v1/projects')->assertUnauthorized();
});

it('refuses ids of another tenant inside the input', function () {
    $this->actingAs($this->intruder);
    $at = fn (string $path): string => "http://other.test/{$path}";
    $project = "projects/{$this->foreignProject->id}";
    $ids = $this->ids;
    $period = ['project_id' => $ids['project'], 'period_from' => '2026-10-01', 'period_to' => '2026-10-31'];
    $memberRole = app(TenantContext::class)->run($this->other, fn (): string => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id);

    $this->post($at('projects'), ['name' => 'x', 'company_id' => $ids['company'], 'billing_model' => 'internal', 'currency' => 'EUR'])->assertSessionHasErrors('company_id');
    $this->post($at("{$project}/members"), ['user_id' => $ids['worker'], 'project_role_id' => $memberRole])->assertNotFound();
    $this->post($at("{$project}/work-packages"), ['name' => 'x', 'billable' => true, 'parent_id' => $ids['package']])->assertNotFound();
    $this->post($at("{$project}/work-packages"), ['name' => 'x', 'billable' => true, 'contract_id' => $ids['contract']])->assertSessionHasErrors('contract_id');
    $this->put($at("{$project}/contracts/{$ids['contract']}"), xtPayload('projects.contracts.update'))->assertNotFound();
    // S-0942: a person of the first tenant is never owner or assignee in the second.
    $own = app(TenantContext::class)->run($this->other, fn (): string => app(WorkBreakdown::class)->add($this->foreignProject, ['name' => 'Own', 'billable' => true], null)->id);
    $this->put($at("{$project}/work-packages/{$own}"), ['name' => 'Own', 'billable' => true, 'owner_id' => $ids['worker']])->assertSessionHasErrors('owner_id');
    $this->put($at("{$project}/work-packages/{$own}"), ['name' => 'Own', 'billable' => true, 'assignee_ids' => [$ids['worker']]])->assertSessionHasErrors('assignee_ids');
    $this->delete($at("{$project}/members/{$ids['member']}"))->assertNotFound();
    $this->putJson($at('timesheets/cells'), ['work_package_id' => $ids['package'], 'date' => '2026-11-03', 'minutes' => 60])->assertUnprocessable()->assertJsonValidationErrors('work_package_id');
    $this->putJson($at('timesheets/cells'), ['work_package_id' => $ids['package'], 'date' => '2026-10-13', 'minutes' => 0]);
    $this->putJson($at('timesheets/cells'), ['work_package_id' => $own, 'date' => '2026-11-03', 'minutes' => 60, 'issue_id' => $ids['issue']])->assertNotFound();
    $this->post($at('timesheets/timer'), ['work_package_id' => $ids['package']])->assertSessionHasErrors('work_package_id');
    $this->post($at('timesheets/approvals'), ['ids' => [$ids['submitted']], 'decision' => 'approve'])->assertSessionHasNoErrors();
    $this->post($at('timesheets/approvals'), ['ids' => [$ids['submitted']], 'decision' => 'reject', 'reason' => 'x'])->assertSessionHasNoErrors();
    $this->post($at('absences/approvals'), ['ids' => [$ids['absence']], 'decision' => 'approve'])->assertSessionHasNoErrors();
    $this->post($at('absences'), ['type' => 'vacation', 'start_date' => '2026-12-01', 'end_date' => '2026-12-02', 'deputy_id' => $ids['worker']])->assertSessionHasErrors('deputy_id');
    $this->post($at('expenses/approvals'), ['ids' => [$ids['expense']], 'decision' => 'approve'])->assertSessionHasNoErrors();
    $this->post($at('expenses'), ['project_id' => $ids['project'], 'type' => 'hotel', 'spent_on' => '2026-11-03', 'description' => 'X', 'amount' => '1'])->assertSessionHasErrors('project_id');
    $this->post($at('quotes'), ['company_id' => $ids['company'], 'title' => 'X'])->assertNotFound();
    // S-1739: a quote of the own tenant never takes a catalogue item of another one.
    $ownQuote = app(TenantContext::class)->run($this->other, fn (): string => app(Quotes::class)->create(Company::query()->firstOrFail()->id, 'Own', $this->intruder)->id);
    app()->forgetScopedInstances();
    $this->put($at("quotes/{$ownQuote}"), ['title' => 'Own', 'valid_until' => '2026-12-31', 'lines' => [['kind' => 'fixed', 'catalog_item_id' => $ids['item'], 'description' => 'X', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '1', 'rate_class' => 'standard', 'choice' => 'included']]])->assertSessionHasErrors('lines.0.catalog_item_id');
    // An imported file names no tenant: what it adds is the own one's.
    $this->post($at('invoices/catalog/import'), ['file' => UploadedFile::fake()->createWithContent('c.csv', "name;description;unit;unit_price;currency;locale;rate_class\nVictim item;Mine;piece;1;EUR;en;standard\n")])->assertSessionHasNoErrors();
    // S-1753: nor does an imported client meet one of another tenant: it is new here.
    $clients = fn (): UploadedFile => UploadedFile::fake()->createWithContent('c.csv', "name;line1;city\nVictim customer;Street 1;Town\n");
    $this->post($at('crm/companies/import'), ['file' => $clients(), 'preview' => '1'])->assertSessionHasNoErrors();
    expect(session('inertia.flash_data')['companyImport'])->toMatchArray(['new' => 1, 'double' => 0, 'failed' => 0]);
    $this->post($at('crm/companies/import'), ['file' => $clients()])->assertSessionHasNoErrors();
    expect(app(TenantContext::class)->run($this->other, fn (): int => Company::query()->where('name', 'Victim customer')->count()))->toBe(1);
    foreach (['project' => 'project', 'company' => 'company', 'user' => 'worker', 'job_role' => 'job_role'] as $scope => $key) {
        $this->post($at('rates'), ['scope' => $scope, 'scope_id' => $ids[$key], 'rate' => '1', 'currency' => 'EUR', 'valid_from' => '2026-01-01'])->assertSessionHasErrors('scope_id');
    }
    $this->post($at('rates/job-roles/assign'), ['user_id' => $ids['worker'], 'job_role_id' => $ids['job_role'], 'valid_from' => '2026-01-01'])->assertNotFound();
    $this->post($at('rates/margin/value'), ['from' => '2026-10-01', 'to' => '2026-10-31'])->assertSessionHasNoErrors();
    $this->post($at('service-reports'), $period)->assertNotFound();
    $this->post($at('service-reports/draft-preview'), $period)->assertNotFound();
    // S-1837: a report of another tenant is not there, and its client has no contacts here.
    $ownClient = app(TenantContext::class)->run($this->other, function (): string {
        $id = Company::query()->firstOrFail()->id;
        Contact::query()->create(['company_id' => $id, 'first_name' => 'X', 'last_name' => 'Y', 'email' => 'own@other.test', 'email_normalized' => 'own@other.test']);

        return $id;
    });
    $this->post($at('service-reports/send'), ['mails' => [['company_id' => $ownClient, 'recipients' => ['own@other.test'], 'report_ids' => [$ids['report']]]]])->assertNotFound();
    $this->post($at('service-reports/send'), ['mails' => [['company_id' => $ids['company'], 'recipients' => ['own@other.test'], 'report_ids' => [$ids['report']]]]])->assertSessionHasErrors('mails');
    $this->post($at('invoices'), ['company_id' => $ids['company'], 'service_from' => '2026-10-01', 'service_to' => '2026-10-31'])->assertNotFound();
    $this->post($at('invoices/from-time'), $period)->assertNotFound();
    $this->post($at('invoices/from-report'), ['report_id' => $ids['report']])->assertNotFound();
    $this->put($at("admin/users/{$ids['worker']}"), ['roles' => []])->assertNotFound();
    // A department of the other company, and its people (S-1855).
    $department = app(TenantContext::class)->run(test()->home, fn (): string => Department::query()->create(['name' => 'Victim department'])->id);
    $this->put($at("admin/departments/{$department}"), ['name' => 'Taken over', 'people' => []])->assertNotFound();
    $this->delete($at("admin/departments/{$department}"))->assertNotFound();
    $this->post($at('admin/departments'), ['name' => 'Own', 'people' => [$ids['worker']]])->assertSessionHasErrors('people');
    foreach (['absences/team', 'absences/working-time'] as $page) {
        // As one that is gone: the own people without a department, and nothing of the other company.
        $shown = $this->get($at("{$page}?department_id={$department}"))->assertOk();
        expect($shown->inertiaProps('department'))->toBeNull()->and($shown->getContent())->not->toContain('Victim department')->not->toContain($ids['worker']);
    }

    expect(xtState())->toBe($this->before);
    app(TenantContext::class)->run($this->other, function () {
        expect(Invoice::query()->count())->toBe(0)->and(ServiceReport::query()->count())->toBe(0)->and(RateRule::query()->count())->toBe(0)->and(TimeEntry::query()->count())->toBe(0)->and(ProjectMember::query()->count())->toBe(0);
    });
});

it('knows no department and no person of another tenant, over the API and as lead or as who was in it before (retest of 0.29, S6)', function () {
    $ids = $this->ids;
    $victim = app(TenantContext::class)->run($this->home, fn (): string => Department::query()->create(['name' => 'Victim department'])->id);
    $own = app(TenantContext::class)->run($this->other, fn (): string => Department::query()->create(['name' => 'Own department'])->id);
    $this->actingAs($this->intruder);
    $at = fn (string $path): string => "http://other.test/{$path}";
    $this->put($at("admin/departments/{$own}"), ['name' => 'Own department', 'lead_id' => $ids['worker'], 'people' => []])->assertSessionHasErrors('lead_id');
    // Who is said to have been in it and is not, is not taken out of anything.
    $this->put($at("admin/departments/{$own}"), ['name' => 'Own department', 'people' => [], 'people_before' => [$ids['worker']]])->assertSessionHasNoErrors();
    $this->put($at("admin/departments/{$own}"), ['name' => 'Own department', 'people' => [$ids['worker']], 'people_before' => [$ids['worker']]])->assertSessionHasErrors('people');

    $secret = app(TenantContext::class)->run($this->other, fn (): string => app(ApiTokens::class)->create($this->intruder, 't', ['core:people'], 30)['secret']);
    auth()->logout();
    app('auth')->forgetGuards();
    $this->withToken($secret)->getJson($at('api/v1/departments'))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own);
    $this->putJson($at("api/v1/departments/{$victim}"), ['name' => 'Taken over', 'people' => []])->assertNotFound();
    $this->deleteJson($at("api/v1/departments/{$victim}"))->assertNotFound();
    $this->putJson($at("api/v1/departments/{$own}"), ['name' => 'Own department', 'lead_id' => $ids['worker'], 'people' => []])->assertUnprocessable()->assertJsonValidationErrors('lead_id');
    $this->putJson($at("api/v1/departments/{$own}"), ['name' => 'Own department', 'people' => [], 'people_before' => [$ids['worker']]])->assertOk()->assertJsonPath('people', []);
    $this->postJson($at('api/v1/departments'), ['name' => 'New', 'people' => [$ids['worker']], 'people_before' => [$ids['worker']]])->assertUnprocessable()->assertJsonValidationErrors('people');

    expect(xtState())->toBe($this->before);
    app(TenantContext::class)->run($this->home, function () use ($ids, $victim) {
        expect(Department::query()->sole()->only(['id', 'name', 'lead_id']))->toBe(['id' => $victim, 'name' => 'Victim department', 'lead_id' => null])
            ->and(User::query()->findOrFail($ids['worker'])->department_id)->toBeNull();
    });
    app(TenantContext::class)->run($this->other, fn () => expect(Department::query()->sole()->lead_id)->toBeNull());
});

// S-0936: a skipped step of "Getting started" belongs to the tenant that skipped it.
it('keeps a skipped step in the tenant that skipped it', function () {
    $this->actingAs($this->intruder)->post('http://other.test/dashboard/steps/skip', ['step' => 'crm:dashboard.step'])->assertRedirect();
    $this->postJson('http://other.test/dashboard/steps/undo', ['step' => 'crm:dashboard.step']);
    $this->post('http://other.test/dashboard/steps/skip', ['step' => 'projects:dashboard.step'])->assertRedirect();

    expect(app(TenantContext::class)->run($this->home, fn (): int => SkippedStep::query()->count()))->toBe(0)
        ->and(app(TenantContext::class)->run($this->other, fn (): array => SkippedStep::query()->pluck('step')->all()))->toBe(['projects:dashboard.step']);
});

it('lists nothing of another tenant', function (string $path) {
    // Read from the response, not from built assets.
    $this->withoutVite();
    $page = (string) $this->actingAs($this->intruder)->get("http://other.test/{$path}")->assertOk()->getContent();

    foreach ($this->ids as $key => $id) {
        expect(str_contains($page, $id))->toBeFalse("{$path} shows {$key}");
    }
    expect($page)->not->toContain('Victim');
})->with(['crm/companies', 'projects', 'projects/portfolio', 'timesheets?date=2026-10-05', 'timesheets/day?date=2026-10-13', 'timesheets/approvals', 'timesheets/periods?month=2026-10', 'rates', 'rates/job-roles', 'rates/margin?from=2026-10-01&to=2026-10-31', 'service-reports', 'invoices', 'invoices?show=open', 'invoices/catalog', 'invoices/catalog/export', 'admin/users', 'dashboard', 'absences?year=2026', 'absences/team?month=2026-12', 'absences/approvals', 'absences/manage?year=2026', 'quotes', 'expenses?month=2026-11', 'expenses/approvals?month=2026-11', 'expenses/rates']);

it('refuses every module route a role does not hold and changes nothing', function (?string $role, array $allowed) {
    $user = $role === null ? User::factory()->withTwoFactor()->create(['locale' => 'en']) : xtUser($role);
    app()->forgetScopedInstances();
    $this->actingAs($user);

    $wrong = [];
    foreach (xtRoutes(false, false) as [$name, $method, $path, $signed]) {
        if (in_array($name, $allowed, true)) {
            continue;
        }
        $status = $this->call($method, xtUrl('http://localhost', $name, $path, $signed), xtPayload($name))->getStatusCode();
        // Hidden reports, tasks, rules and questions to AI look like missing ones.
        $hidden = match (explode('.', $name)[0]) {
            'service_reports' => str_contains($path, $this->ids['report']),
            'work' => ! in_array($name, ['work.types.update', 'work.fields.update', 'work.filters.update', 'work.filters.destroy', 'work.filters.tile'], true) && preg_match('/[0-9a-z]{26}/', $path) === 1,
            'automation' => $name !== 'automation.update' && str_contains($path, $this->ids['automation.rule']),
            'ai' => $name === 'ai.decide',
            // The certificate has no file, the customer no logo.
            'crm' => in_array($name, ['crm.companies.certificates.file', 'crm.companies.logo.show'], true) && $role === 'project_lead',
            default => false,
        };
        if ($status !== ($hidden ? 404 : 403)) {
            $wrong[] = "{$method} {$name}: {$status}";
        }
    }

    expect($wrong)->toBe([])->and(xtState())->toBe($this->before);
})->with([
    'no role' => [null, ['expenses.receipt', 'projects.index', 'projects.portfolio']],
    // An absence one may not decide on is answered as missing.
    'employee' => ['employee', ['expenses.payee.show', 'expenses.payee.save', 'expenses.payee.forget', 'absences.working_time.index', 'expenses.index', 'expenses.store', 'expenses.submit', 'expenses.update', 'expenses.destroy', 'absences.cancel', 'absences.end_deputy', 'absences.index', 'absences.store', 'absences.team', 'expenses.receipt', 'projects.index', 'projects.portfolio', 'timesheets.index', 'timesheets.calendar', 'timesheets.utilization', 'timesheets.utilization.teams', 'timesheets.privacy', 'timesheets.offline.page', 'timesheets.offline.worker', 'timesheets.offline.manifest', 'timesheets.offline.store', 'timesheets.day', 'timesheets.book', 'timesheets.tasks', 'timesheets.timer.start', 'timesheets.timer.stop', 'timesheets.timer.discard', 'timesheets.submit', 'timesheets.improve', 'timesheets.recurring.index', 'timesheets.recurring.store', 'timesheets.recurring.answer', 'timesheets.recurring.destroy']],
    'external' => ['external', ['expenses.payee.show', 'expenses.payee.save', 'expenses.payee.forget', 'expenses.index', 'expenses.store', 'expenses.submit', 'expenses.update', 'expenses.destroy', 'expenses.receipt', 'projects.index', 'projects.portfolio', 'timesheets.index', 'timesheets.calendar', 'timesheets.utilization', 'timesheets.utilization.teams', 'timesheets.privacy', 'timesheets.offline.page', 'timesheets.offline.worker', 'timesheets.offline.manifest', 'timesheets.offline.store', 'timesheets.day', 'timesheets.book', 'timesheets.tasks', 'timesheets.timer.start', 'timesheets.timer.stop', 'timesheets.timer.discard', 'timesheets.submit', 'timesheets.improve', 'timesheets.recurring.index', 'timesheets.recurring.store', 'timesheets.recurring.answer', 'timesheets.recurring.destroy']],
    'project lead of no project' => ['project_lead', ['expenses.payee.show', 'expenses.payee.save', 'expenses.payee.forget', 'absences.working_time.index', 'expenses.index', 'expenses.store', 'expenses.submit', 'expenses.update', 'expenses.destroy', 'absences.cancel', 'absences.end_deputy', 'crm.companies.history', 'quotes.attachments.store', 'quotes.attachments.order', 'quotes.attachments.show', 'quotes.attachments.destroy', 'quotes.index', 'quotes.store', 'quotes.show', 'quotes.update', 'quotes.look', 'quotes.live_preview', 'quotes.discard', 'quotes.pdf', 'quotes.confirm', 'quotes.deliver', 'quotes.delivery_pdf', 'quotes.delivery_cancel', 'quotes.confirmation_pdf', 'quotes.docx', 'quotes.send', 'quotes.link', 'quotes.decide', 'quotes.project', 'quotes.duplicate', 'quotes.export', 'quotes.invoice', 'absences.index', 'absences.store', 'absences.team', 'expenses.receipt', 'projects.index', 'projects.portfolio', 'projects.store', 'crm.companies.index', 'crm.companies.show', 'timesheets.index', 'timesheets.calendar', 'timesheets.utilization', 'timesheets.utilization.teams', 'timesheets.privacy', 'timesheets.offline.page', 'timesheets.offline.worker', 'timesheets.offline.manifest', 'timesheets.offline.store', 'timesheets.day', 'timesheets.book', 'timesheets.tasks', 'timesheets.timer.start', 'timesheets.timer.stop', 'timesheets.timer.discard', 'timesheets.submit', 'timesheets.improve', 'timesheets.recurring.index', 'timesheets.recurring.store', 'timesheets.recurring.answer', 'timesheets.recurring.destroy', 'workflow.index', 'workflow.show', 'projects.templates.index', 'projects.templates.import', 'projects.templates.export', 'projects.templates.start', 'projects.templates.destroy', 'quotes.links.end', 'quotes.looks.ask']],
]);
