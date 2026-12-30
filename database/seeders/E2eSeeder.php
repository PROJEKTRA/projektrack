<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Database\Seeders;

use App\Auth\TwoFactor\RecoveryCodes;
use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\I18n\TenantLanguages;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\SignUp;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\SharedLinks\SharedLinks;
use App\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Absences\Domain\AbsenceDay;
use Modules\Absences\Domain\AbsenceRequest;
use Modules\Absences\Domain\WorkingTime;
use Modules\Ai\Domain\AiSetting;
use Modules\Ai\Domain\Provider;
use Modules\Ai\Domain\UseCaseSetting;
use Modules\Bank\Domain\Accounts;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Contact;
use Modules\Expenses\Domain\Expense;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkPackage;
use Modules\Quotes\Domain\QuoteLink;
use Modules\Quotes\Domain\Quotes;
use Modules\Rates\Domain\JobRole;
use Modules\Rates\Domain\ProjectJobRole;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Work\Domain\Issues;
use Modules\Work\Domain\IssueType;
use Modules\Work\Domain\IssueTypes;
use RuntimeException;

/**
 * Synthetic data for the browser tests (tests/e2e, S-0920): one tenant at the
 * host of APP_URL, one administrator per test language and an Arabic tenant
 * language standing in for the Arabic language pack. Never run in production.
 *
 *   php artisan migrate:fresh --seeder=E2eSeeder
 */
class E2eSeeder extends Seeder
{
    /** Password of every test user (synthetic, tests/e2e/support.ts). */
    public const string PASSWORD = 'e2e-password-not-secret';

    /**
     * Test users by language: e-mail and base32 TOTP secret (synthetic,
     * tests/e2e/support.ts). One secret per user, because a code is accepted
     * only once.
     *
     * The crawl (S-0988) signs in as its own user, in parallel with the others.
     *
     * @var array<string, array{email: string, secret: string, locale: string}>
     */
    public const array USERS = [
        'bs' => ['email' => 'e2e-bs@example.test', 'secret' => 'JBSWY3DPEHPK3PXP', 'locale' => 'bs'],
        'ar' => ['email' => 'e2e-ar@example.test', 'secret' => 'GEZDGNBVGY3TQOJQ', 'locale' => 'ar'],
        // Signs in for the first time: the only user the product tour starts for (tests/e2e/tour.spec.ts).
        'tour' => ['email' => 'e2e-tour@example.test', 'secret' => 'TOURTOURTOURAAAA', 'locale' => 'bs'],
        'crawl' => ['email' => 'e2e-crawl@example.test', 'secret' => 'KRSXG5DDOJQXOZBA', 'locale' => 'bs'],
        'crm' => ['email' => 'e2e-crm@example.test', 'secret' => 'MFRGGZDFMZTWQ2LK', 'locale' => 'bs'],
        'projects' => ['email' => 'e2e-projects@example.test', 'secret' => 'NBSWY3DPEHPK3PXA', 'locale' => 'bs'],
        'time' => ['email' => 'e2e-time@example.test', 'secret' => 'ONSWG4TFOQQHI33M', 'locale' => 'bs'],
        'invoices' => ['email' => 'e2e-invoices@example.test', 'secret' => 'PFXXK4RAONSWG4TF', 'locale' => 'bs'],
        'reports' => ['email' => 'e2e-reports@example.test', 'secret' => 'NVSXE5DFNZ2GK4TT', 'locale' => 'bs'],
        'audit' => ['email' => 'e2e-audit@example.test', 'secret' => 'MFSWS5DJNZTSA5DF', 'locale' => 'bs'],
        'users' => ['email' => 'e2e-users@example.test', 'secret' => 'KVZWK4TTEBUW45TJ', 'locale' => 'bs'],
        'flow' => ['email' => 'e2e-flow@example.test', 'secret' => 'GEZTGNRVGQ2DKOBX', 'locale' => 'bs'],
        'boss' => ['email' => 'e2e-boss@example.test', 'secret' => 'MZXW6YTBOI4DQOJW', 'locale' => 'bs'],
        'phone' => ['email' => 'e2e-phone@example.test', 'secret' => 'OBUG63TFONQW24DM', 'locale' => 'bs'],
        // The phone-width pages (tests/e2e/phone.spec.ts): the only spec that signs in as this user.
        'phone375' => ['email' => 'e2e-phone375@example.test', 'secret' => 'PHONEWIDTHSHEETS', 'locale' => 'bs'],
        'design' => ['email' => 'e2e-design@example.test', 'secret' => 'MRSXG2LHNYQHG4DF', 'locale' => 'bs'],
        'work' => ['email' => 'e2e-work@example.test', 'secret' => 'NF2GK3TFNZUXG5DB', 'locale' => 'bs'],
        'panel' => ['email' => 'e2e-panel@example.test', 'secret' => 'OBQW4ZLMEB2XGZLS', 'locale' => 'bs'],
        // Status reports (BL-060): one administrator, and one who writes and approves them but may not mail them.
        'status' => ['email' => 'e2e-status@example.test', 'secret' => 'ON2HE2LOM5ZXI4TJ', 'locale' => 'bs'],
        'reader' => ['email' => 'e2e-reader@example.test', 'secret' => 'ORSXG5BAON2HE2LO', 'locale' => 'bs'],
        // Pages of release 0.16 (tests/e2e/pages-0-16.spec.ts): an administrator (a) and a viewer without budget rights (v) per page.
        // Release 0.28: a costing read back, time from the search and on tasks, views of lists (tests/e2e/pages-0-28.spec.ts).
        'p28' => ['email' => 'e2e-p28@example.test', 'secret' => 'PAGESOFTIMEMONEY', 'locale' => 'bs'],
        'p28ar' => ['email' => 'e2e-p28ar@example.test', 'secret' => 'PAGESFROMTHERIGH', 'locale' => 'ar'],
        // Pages of release 0.29: leave by the hour, departments, Word templates and looks.
        // Answers requests of customers (tests/e2e/service-desk.spec.ts).
        'desk' => ['email' => 'e2e-desk@example.test', 'secret' => 'REQUESTSOFCLIENT', 'locale' => 'bs'],
        'p29' => ['email' => 'e2e-p29@example.test', 'secret' => 'LEAVEBYTHEHOURAA', 'locale' => 'bs'],
        'p29ar' => ['email' => 'e2e-p29ar@example.test', 'secret' => 'LEAVEFROMTHERIGH', 'locale' => 'ar'],
        // Release 0.30: the assistant, also from right to left.
        'p30' => ['email' => 'e2e-p30@example.test', 'secret' => 'ASSISTANTWORDSAA', 'locale' => 'bs'],
        'p30doc' => ['email' => 'e2e-p30doc@example.test', 'secret' => 'ASSISTANTPAPERAA', 'locale' => 'bs'],
        'p30photo' => ['email' => 'e2e-p30photo@example.test', 'secret' => 'ASSISTANTPHOTOAA', 'locale' => 'bs'],
        'p30ar' => ['email' => 'e2e-p30ar@example.test', 'secret' => 'ASSISTANTRIGHTAA', 'locale' => 'ar'],
        // Rules and service accounts of 0.33 (tests/e2e/rules.spec.ts), each user for one test.
        'p33' => ['email' => 'e2e-p33@example.test', 'secret' => 'RULESWITHOUTAMAN', 'locale' => 'bs'],
        'p33ar' => ['email' => 'e2e-p33ar@example.test', 'secret' => 'RULESFROMTHERIGH', 'locale' => 'ar'],
        // Release 0.34: hours of people on a work package and the capacity by week (tests/e2e/planning.spec.ts).
        'p34' => ['email' => 'e2e-p34@example.test', 'secret' => 'HOURSOFSOMEBODYA', 'locale' => 'bs'],
        'p34ar' => ['email' => 'e2e-p34ar@example.test', 'secret' => 'HOURSFROMTHERIGH', 'locale' => 'ar'],
        // Release 0.35: a product from its goal to a shared roadmap, also from right to left.
        'p35' => ['email' => 'e2e-p35@example.test', 'secret' => 'PRODUCTWITHAGOAL', 'locale' => 'bs'],
        'p35ar' => ['email' => 'e2e-p35ar@example.test', 'secret' => 'PRODUCTFROMRIGHT', 'locale' => 'ar'],
        // The first day of the service desk, and a draft of a reply (tests/e2e/service-start.spec.ts).
        'deskstart' => ['email' => 'e2e-deskstart@example.test', 'secret' => 'FIRSTDAYOFDESKAA', 'locale' => 'bs'],
        // What is what (tests/e2e/what-is-what.spec.ts, S-2116).
        'what' => ['email' => 'e2e-what@example.test', 'secret' => 'WHATISTHISTHINGA', 'locale' => 'bs'],
        'whatar' => ['email' => 'e2e-whatar@example.test', 'secret' => 'WHATFROMTHERIGHT', 'locale' => 'ar'],
        'p16fa' => ['email' => 'e2e-p16fa@example.test', 'secret' => 'PAGEFIELDSADMINA', 'locale' => 'bs'],
        'p16fv' => ['email' => 'e2e-p16fv@example.test', 'secret' => 'PAGEFIELDSVIEWER', 'locale' => 'bs'],
        'p16pa' => ['email' => 'e2e-p16pa@example.test', 'secret' => 'PAGEPORTFOLIOADM', 'locale' => 'bs'],
        'p16pv' => ['email' => 'e2e-p16pv@example.test', 'secret' => 'PAGEPORTFOLIOVWR', 'locale' => 'bs'],
        'p16ha' => ['email' => 'e2e-p16ha@example.test', 'secret' => 'PAGEHISTORYADMIN', 'locale' => 'bs'],
        'p16hv' => ['email' => 'e2e-p16hv@example.test', 'secret' => 'PAGEHISTORYVIEWE', 'locale' => 'bs'],
        'p16ta' => ['email' => 'e2e-p16ta@example.test', 'secret' => 'PAGETASKSADMINAA', 'locale' => 'bs'],
        'p16tv' => ['email' => 'e2e-p16tv@example.test', 'secret' => 'PAGETASKSVIEWERA', 'locale' => 'bs'],
        'p16ca' => ['email' => 'e2e-p16ca@example.test', 'secret' => 'PAGECALENDARADMN', 'locale' => 'bs'],
        'p16cv' => ['email' => 'e2e-p16cv@example.test', 'secret' => 'PAGECALENDARVIEW', 'locale' => 'bs'],
        // A project lead without company-wide rights copies a project and keeps a view (tests/e2e/copy-view.spec.ts).
        'copylead' => ['email' => 'e2e-copylead@example.test', 'secret' => 'COPYPROJECTLEADA', 'locale' => 'bs'],
        // The bank pages (tests/e2e/bank.spec.ts, S-1727): the only spec that signs in as this user.
        'bank' => ['email' => 'e2e-bank@example.test', 'secret' => 'BANKSTATEMENTSAA', 'locale' => 'bs'],
        // The transfer panel of an account (tests/e2e/bank-transfer.spec.ts): a user of its own, a code is accepted once.
        'banktransfer' => ['email' => 'e2e-banktransfer@example.test', 'secret' => 'BANKTRANSFERAAAA', 'locale' => 'bs'],
        // The cash book (tests/e2e/cash-book.spec.ts, S-1733): the only spec that signs in as this user and writes into the book.
        'cash' => ['email' => 'e2e-cash@example.test', 'secret' => 'CASHBOOKENTRIESA', 'locale' => 'bs'],
        // The account for paying back expenses (tests/e2e/expenses-payee.spec.ts): the only spec that signs in as this user.
        'payee' => ['email' => 'e2e-payee@example.test', 'secret' => 'PAYEEACCOUNTSAAA', 'locale' => 'bs'],
        // The preview beside the draft editor and the payment code of the design (tests/e2e/invoice-preview.spec.ts): one user per test.
        'preview' => ['email' => 'e2e-preview@example.test', 'secret' => 'DRAFTPREVIEWAAAA', 'locale' => 'bs'],
        'qr' => ['email' => 'e2e-qr@example.test', 'secret' => 'PAYMENTQRCODEAAA', 'locale' => 'bs'],
        'quotepreview' => ['email' => 'e2e-quotepreview@example.test', 'secret' => 'QUOTEPREVIEWAAAA', 'locale' => 'bs'],
        // The page of the work roles (tests/e2e/work-roles.spec.ts, S-1746): the only spec that signs in as this user.
        'workroles' => ['email' => 'e2e-workroles@example.test', 'secret' => 'WORKROLESPAGEAAA', 'locale' => 'bs'],
        // Release 0.18, one user per test: supplier invoices (tests/e2e/supplier-invoices.spec.ts, S-1748, S-1749, S-1754),
        // the import of clients (tests/e2e/client-import.spec.ts, S-1753) and time on a task in a job role (tests/e2e/task-role.spec.ts, S-1750).
        'supplier' => ['email' => 'e2e-supplier@example.test', 'secret' => 'SUPPLIERBANKPAID', 'locale' => 'bs'],
        'supplierpaid' => ['email' => 'e2e-supplierpaid@example.test', 'secret' => 'SUPPLIERPAIDHAND', 'locale' => 'bs'],
        'clientimport' => ['email' => 'e2e-clientimport@example.test', 'secret' => 'CLIENTIMPORTCSVA', 'locale' => 'bs'],
        'taskrole' => ['email' => 'e2e-taskrole@example.test', 'secret' => 'TASKJOBROLETWOAA', 'locale' => 'bs'],
        // Functions of 0.17, one user per test: the menu (tests/e2e/menu.spec.ts), payments received (tests/e2e/payments-received.spec.ts,
        // S-1728) and what follows an accepted quote (tests/e2e/quote-delivery.spec.ts, S-1720, S-1731, S-1741).
        'menu' => ['email' => 'e2e-menu@example.test', 'secret' => 'MENUSEARCHFIELDA', 'locale' => 'bs'],
        'paymentin' => ['email' => 'e2e-paymentin@example.test', 'secret' => 'PAYMENTSRECEIVED', 'locale' => 'bs'],
        'delivery' => ['email' => 'e2e-delivery@example.test', 'secret' => 'DELIVERYNOTESAAA', 'locale' => 'bs'],
        // Drawing a workflow and bringing back an older version (tests/e2e/workflow.spec.ts, S-1763, S-1764).
        'workflow' => ['email' => 'e2e-workflow@example.test', 'secret' => 'WORKFLOWDRAWINGA', 'locale' => 'bs'],
        // The timeline of tasks with a finger (tests/e2e/work.spec.ts).
        'gantt' => ['email' => 'e2e-gantt@example.test', 'secret' => 'GANTTWITHAFINGER', 'locale' => 'bs'],
        // Every page checked for accessibility (tests/e2e/accessibility.spec.ts, S-1767).
        'access' => ['email' => 'e2e-access@example.test', 'secret' => 'ACCESSIBLEPAGESA', 'locale' => 'bs'],
        'roles' => ['email' => 'e2e-roles@example.test', 'secret' => 'ROLESANDRIGHTSOK', 'locale' => 'bs'],
        // Release 0.25: the setup pages, the first page of an invited person, and a client with its tax case (tests/e2e/setup-people.spec.ts).
        'setup' => ['email' => 'e2e-setup@example.test', 'secret' => 'SETUPBASICSPAGES', 'locale' => 'bs'],
        'newcomer' => ['email' => 'e2e-newcomer@example.test', 'secret' => 'FIRSTPAGEOFSOMEA', 'locale' => 'bs'],
        'dates' => ['email' => 'e2e-dates@example.test', 'secret' => 'DATESOFSOMEBODYX', 'locale' => 'bs'],
        'display' => ['email' => 'e2e-display@example.test', 'secret' => 'DISPLAYOFSOMEONE', 'locale' => 'bs'],
        'passkey' => ['email' => 'e2e-passkey@example.test', 'secret' => 'PASSKEYOFSOMEONE', 'locale' => 'bs'],
        'taxcase' => ['email' => 'e2e-taxcase@example.test', 'secret' => 'TAXCASEOFCLIENTA', 'locale' => 'bs'],
        'people' => ['email' => 'e2e-people@example.test', 'secret' => 'PERSONWHOLEAVESA', 'locale' => 'bs'],
        'guide' => ['email' => 'e2e-guide@example.test', 'secret' => 'GUIDEDTOURSTEPSA', 'locale' => 'bs'],
        // From booked time to a paid invoice, by two people (tests/e2e/time-to-paid.spec.ts).
        'worker' => ['email' => 'e2e-worker@example.test', 'secret' => 'BOOKSTIMEFORMEAA', 'locale' => 'bs'],
        'approver' => ['email' => 'e2e-approver@example.test', 'secret' => 'APPROVESTIMEAAAA', 'locale' => 'bs'],
        // Release 0.27: rounding, history and the files of a quote of one customer (tests/e2e/customer-page.spec.ts).
        'customerpage' => ['email' => 'e2e-customerpage@example.test', 'secret' => 'CUSTOMERPAGEAAAA', 'locale' => 'bs'],
    ];

    /** The only person of the company small.localhost (tests/e2e/small-company.spec.ts). */
    private const array SMALL = ['email' => 'e2e-small@example.test', 'secret' => 'SMALLCOMPANYAAAA'];

    /** Synthetic contact of the customer: the status report is mailed to this address. */
    public const string CONTACT_EMAIL = 'e2e-contact@customer.example.test';

    /** The configuration of the browser test server, relative to the installation (tests/e2e/serve.ts); ignored by Git. */
    private const string CONFIG_CACHE = 'database/e2e.sqlite.config';

    /** Two links to a quote for the accessibility check (S-1767), the second one with a password. */
    public const array SHARED = ['shl_e2eopen'.'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx', 'shl_e2elock'.'xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx'];

    /** Plain recovery codes (synthetic) of the user whose phone is lost (BL-077) and of the one who confirms twice (S-1712). */
    public const array RECOVERY_CODES = ['e2e-recovery-1', 'e2e-recovery-2', 'e2e-recovery-3'];

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('The browser test seeder must not run in production.');
        }

        $url = config('app.url');
        $host = (is_string($url) ? parse_url($url, PHP_URL_HOST) : null) ?: 'localhost';

        $tenant = Tenant::factory()->withDomain($host)->create([
            'slug' => 'e2e-company',
            'name' => 'E2E Company d.o.o.',
        ]);

        // A request for a workspace whose mail has just arrived (S-1776); tests/e2e/sign-up.spec.ts knows the link.
        SignUp::query()->forceCreate(['id' => '01kdaaaaaaaaaaaaaaaaaaaaaa', 'company' => 'Primjer d.o.o.', 'name' => 'Ana Primjer', 'email' => 'ana@example.test', 'country' => 'BA', 'locale' => 'bs', 'token' => hash('sha256', str_repeat('e2e', 20)), 'accepted' => []]);

        app(TenantContext::class)->run($tenant, function (): void {
            // A second address with a name: devices make no passkey for 127.0.0.1 (S-1802).
            TenantDomain::query()->create(['host' => 'company.localhost', 'verified_at' => now()]);
            $admin = Role::query()->where('key', Role::ADMIN)->firstOrFail();
            /** @var array<string, User> $users every key of self::USERS */
            $users = [];
            app(TenantModules::class)->enable('service_reports');
            app(TenantModules::class)->enable('invoices');
            app(TenantModules::class)->enable('absences');
            app(TenantModules::class)->enable('quotes');
            app(TenantModules::class)->enable('expenses');
            app(TenantModules::class)->enable('work');
            app(TenantModules::class)->enable('bank');
            app(TenantContext::class)->current()->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
            app(Settings::class)->save('invoices', ['legal_name' => 'E2E Company d.o.o.', 'street' => 'Testna 2', 'postal_code' => '72270', 'city' => 'Travnik', 'tax_number' => '4000000000000', 'vat_id' => '123456789012', 'vat_status' => 'registered', 'bank' => null, 'iban' => null, 'bic' => null, 'contact' => null, 'contact_name' => null, 'contact_phone' => null, 'contact_email' => null, 'legal_texts_confirmed' => true], User::factory()->create(['email' => 'e2e-settings@example.test']));
            $customer = app(Companies::class)->create(['company' => ['name' => 'E2E Customer GmbH', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf'], 'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'tax_number' => '4200000000000'], 'address' => ['line1' => 'Testna 1', 'city' => 'Travnik', 'postal_code' => '72270', 'country_code' => 'BA'], 'contacts' => [['first_name' => 'Anna', 'last_name' => 'Contact', 'email' => self::CONTACT_EMAIL, 'invoice_recipient' => false]]], User::factory()->create(['email' => 'e2e-seed@example.test']));

            foreach (self::USERS as $key => $user) {
                $users[$key] = User::factory()->create([
                    'name' => "E2E {$key}",
                    'email' => $user['email'],
                    'password' => self::PASSWORD,
                    'locale' => $user['locale'],
                    'two_factor_secret' => encrypt($user['secret']),
                    'two_factor_recovery_codes' => json_encode(in_array($key, ['phone', 'users', 'qr', 'people', 'roles', 'setup', 'passkey', 'display', 'p29', 'p29ar', 'p33', 'p33ar'], true) ? array_map(RecoveryCodes::hash(...), self::RECOVERY_CODES) : []),
                    'two_factor_confirmed_at' => now(),
                    // The product tour (S-1714) does not start by itself over the pages under test.
                    'tour_seen_at' => $key === 'tour' ? null : now(),
                    'asks_profile' => $key === 'newcomer',
                ]);
                app(RoleManager::class)->assign($users[$key], $admin);
            }

            // Writes and approves status reports, but may not mail them (BL-060): not an administrator.
            $reporter = Role::query()->create(['key' => 'e2e-reporter', 'name_string' => 'E2E reporter', 'is_system' => false, 'is_portal' => false]);
            app(RoleManager::class)->grant($reporter, ['projects.view', 'projects.reports.manage', 'projects.reports.approve']);
            app(RoleManager::class)->assign($users['reader'], $reporter);
            app(RoleManager::class)->revoke($users['reader'], $admin);

            // Pages of release 0.16: a viewer sees projects, tasks and the own absences, but no budget, no own fields marked restricted and no team.
            $viewer = Role::query()->create(['key' => 'e2e-viewer', 'name_string' => 'E2E viewer', 'is_system' => false, 'is_portal' => false]);
            app(RoleManager::class)->grant($viewer, ['projects.view', 'work.view', 'absences.request']);
            foreach (array_filter(array_keys(self::USERS), fn (string $key): bool => str_starts_with($key, 'p16') && str_ends_with($key, 'v')) as $key) {
                app(RoleManager::class)->assign($users[$key], $viewer);
                app(RoleManager::class)->revoke($users[$key], $admin);
            }

            // Approved time of last month for a service report.
            $project = Project::query()->create(['number' => 'E2E-1', 'name' => 'Report project', 'company_id' => $customer->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
            $package = WorkPackage::query()->create(['project_id' => $project->id, 'wbs_code' => '1', 'path' => '0001', 'sort_order' => 1, 'name' => 'Consulting', 'status' => 'open', 'billable' => true]);
            TimeEntry::query()->create(['user_id' => $users['time']->id, 'project_id' => $project->id, 'work_package_id' => $package->id, 'work_date' => now()->startOfMonth()->subDays(10)->toDateString(), 'duration_minutes' => 90, 'billable_minutes' => 90, 'description' => 'Analysis', 'status' => 'approved', 'approved_by' => $users['reports']->id, 'approved_at' => now()]);

            // A project for the status reports: approved time and one entry still open, both last month.
            $status = Project::query()->create(['number' => 'E2E-2', 'name' => 'Status project', 'company_id' => $customer->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
            $statusPackage = WorkPackage::query()->create(['project_id' => $status->id, 'wbs_code' => '1', 'path' => '0001', 'sort_order' => 1, 'name' => 'Delivery', 'status' => 'open', 'billable' => true]);
            TimeEntry::query()->create(['user_id' => $users['status']->id, 'project_id' => $status->id, 'work_package_id' => $statusPackage->id, 'work_date' => now()->startOfMonth()->subDays(10)->toDateString(), 'duration_minutes' => 120, 'billable_minutes' => 120, 'description' => 'Delivery', 'status' => 'approved', 'approved_by' => $users['reports']->id, 'approved_at' => now()]);
            TimeEntry::query()->create(['user_id' => $users['status']->id, 'project_id' => $status->id, 'work_package_id' => $statusPackage->id, 'work_date' => now()->startOfMonth()->subDays(9)->toDateString(), 'duration_minutes' => 45, 'billable_minutes' => 45, 'description' => 'Open entry', 'status' => 'draft']);

            // Somebody who can book on the project enters expenses (S-0999).
            foreach (['flow', 'p30photo', 'p34', 'p34ar'] as $key) {
                ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $users[$key]->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
            }

            // Leads that project and may start others, but has no right over the whole company.
            app(RoleManager::class)->assign($users['copylead'], Role::query()->where('key', 'project_lead')->firstOrFail());
            app(RoleManager::class)->revoke($users['copylead'], $admin);
            ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $users['copylead']->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);

            // The portfolio (BL-053) with one project of each health: 90 of 60 minutes (red), 95 of 100 (amber), 60 of 600 (green).
            foreach ([['E2E-3', 'Portfolio red', 60, 90], ['E2E-4', 'Portfolio amber', 100, 95], ['E2E-5', 'Portfolio green', 600, 60]] as [$number, $name, $budget, $booked]) {
                $portfolio = Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => $customer->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM', 'budget_minutes' => $budget]);
                $portfolioPackage = WorkPackage::query()->create(['project_id' => $portfolio->id, 'wbs_code' => '1', 'path' => '0001', 'sort_order' => 1, 'name' => 'Delivery', 'status' => 'open', 'billable' => true]);
                TimeEntry::query()->create(['user_id' => $users['p16pa']->id, 'project_id' => $portfolio->id, 'work_package_id' => $portfolioPackage->id, 'work_date' => now()->startOfMonth()->subDays(10)->toDateString(), 'duration_minutes' => $booked, 'billable_minutes' => $booked, 'description' => 'Portfolio', 'status' => 'approved', 'approved_by' => $users['reports']->id, 'approved_at' => now()]);
            }

            // The team calendar: a whole vacation day on the first Wednesday of next month, so it shows in the three months and not in the first (the browser tests read this day from the database, seededVacationDay() in tests/e2e/support.ts).
            $wednesday = now()->utc()->addMonthNoOverflow()->firstOfMonth(CarbonInterface::WEDNESDAY)->toDateString();
            $vacation = AbsenceRequest::query()->create(['user_id' => $users['p16ca']->id, 'type' => 'vacation', 'start_date' => $wednesday, 'end_date' => $wednesday, 'half_start' => false, 'half_end' => false, 'halves' => 2, 'status' => 'approved', 'decided_at' => now()]);
            AbsenceDay::query()->create(['request_id' => $vacation->id, 'user_id' => $users['p16ca']->id, 'day' => $wednesday, 'halves' => 2]);

            // Leave by the hour (S-1854) needs a known working time.
            app(Settings::class)->save('absences', ['hourly' => true], $users['p29'], only: true);
            foreach (['p29', 'p29ar'] as $key) {
                WorkingTime::query()->create(['user_id' => $users[$key]->id, 'valid_from' => now()->startOfYear()->toDateString(), 'minutes' => [480, 480, 480, 480, 480, 0, 0]]);
            }

            // One bank account with a public example IBAN for the bank pages.
            app(Accounts::class)->create(['name' => 'E2E account', 'currency' => 'BAM', 'iban' => 'BA39 1290 0794 0102 8494'], $users['bank']);

            // An approved expense in the currency of that account, for the transfer panel (tests/e2e/bank-transfer.spec.ts).
            $approved = new Expense;
            $approved->forceFill(['user_id' => $users['payee']->id, 'project_id' => $project->id, 'type' => 'hotel', 'spent_on' => now()->startOfMonth()->subDays(5)->toDateString(), 'description' => 'Two nights', 'amount_minor' => 12000, 'tax_minor' => 0, 'currency' => 'BAM', 'rebillable' => false, 'status' => 'approved', 'decided_by' => $users['bank']->id, 'decided_at' => now(), 'approved_at' => now()])->save();

            // Somebody with two job roles in one project books on a task (S-1750). The role given first is the usual one.
            $roles = Project::query()->create(['number' => 'E2E-6', 'name' => 'Two roles project', 'company_id' => $customer->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
            WorkPackage::query()->create(['project_id' => $roles->id, 'wbs_code' => '1', 'path' => '0001', 'sort_order' => 1, 'name' => 'Rollout', 'status' => 'open', 'billable' => true]);
            ProjectMember::query()->create(['project_id' => $roles->id, 'user_id' => $users['taskrole']->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
            foreach (['E2E Consultant', 'E2E Trainer'] as $name) {
                ProjectJobRole::query()->create(['project_id' => $roles->id, 'user_id' => $users['taskrole']->id, 'job_role_id' => JobRole::query()->create(['name' => $name])->id]);
            }

            // Somebody who left: their data and their name (S-1765, S-1766).
            User::factory()->create(['name' => 'E2E Leaver', 'email' => 'e2e-leaver@example.test', 'locale' => 'bs', 'deactivated_at' => now()]);

            // A task, so the board, the calendar and the timeline are not empty (S-1767).
            app(Issues::class)->create($project->id, ['title' => 'Seeded task', 'issue_type_id' => array_find(app(IssueTypes::class)->all(), fn (IssueType $t): bool => $t->standard === 'task')->id ?? '', 'start_date' => now()->toDateString(), 'due_date' => now()->toDateString()], [], $users['access']);

            // A quote the customer opens behind a link.
            $quote = app(Quotes::class)->create($customer->id, 'Seeded quote', $users['access']);
            app(Quotes::class)->save($quote, ['title' => 'Seeded quote', 'valid_until' => now()->addDays(30)->toDateString(), 'discount_ppm' => 0, 'intro' => 'Hello', 'closing' => null, 'lines' => [['id' => null, 'kind' => 'item', 'job_role_id' => null, 'description' => 'Consulting', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'unit_cost' => null, 'discount_ppm' => 0, 'rate_class' => 'standard', 'choice' => 'included']]], $users['access'], true);
            $sent = app(Quotes::class)->send($quote, [], $users['access']);
            foreach (self::SHARED as $i => $token) {
                app(SharedLinks::class)->create($users['access'], QuoteLink::TYPE, $sent->id, null, QuoteLink::ACTIONS, password: $i === 0 ? null : self::PASSWORD)['link']->forceFill(['token' => SharedLinks::hash($token)])->save();
            }

            // A customer of its own, so its history and its rounding belong to one test (S-1834, S-1836).
            $rounding = app(Companies::class)->create(['company' => ['name' => 'Rounding customer', 'kind' => 'customer', 'document_locale' => 'bs', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf'], 'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'tax_number' => '4200000000001'], 'address' => ['line1' => 'Testna 5', 'line2' => null, 'city' => 'Travnik', 'postal_code' => '72270', 'region' => null, 'country_code' => 'BA']], $users['customerpage']);
            Project::query()->create(['number' => 'E2E-7', 'name' => 'Rounding project', 'company_id' => $rounding->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM', 'start_date' => now()->startOfMonth()->toDateString()]);

            $this->business($users['desk'], $project);

            app(TenantLanguages::class)->setActive('ar', true, $users['bs']);
        });

        $small = Tenant::factory()->withDomain('small.localhost')->create(['slug' => 'e2e-small', 'name' => 'E2E Small']);
        app(TenantContext::class)->run($small, fn () => $this->small());
    }

    /** A company of one person outside the VAT system, with one draft of last month (S-1822, S-1823, S-1825). */
    private function small(): void
    {
        app()->forgetScopedInstances();
        app(TenantModules::class)->enable('invoices');
        app(TenantContext::class)->current()->update(['country_code' => 'BA', 'base_currency' => 'BAM']);
        $user = User::factory()->create(['name' => 'E2E small', 'email' => self::SMALL['email'], 'password' => self::PASSWORD, 'locale' => 'bs', 'two_factor_secret' => encrypt(self::SMALL['secret']), 'two_factor_recovery_codes' => json_encode(array_map(RecoveryCodes::hash(...), self::RECOVERY_CODES)), 'two_factor_confirmed_at' => now(), 'tour_seen_at' => now()]);
        app(RoleManager::class)->assign($user, Role::query()->where('key', Role::ADMIN)->firstOrFail());
        app(Settings::class)->save('core', ['own_approval' => true], $user, only: true);
        app(Settings::class)->save('invoices', ['legal_name' => 'E2E Small', 'street' => 'Testna 3', 'postal_code' => '72270', 'city' => 'Travnik', 'tax_number' => '4000000000001', 'vat_status' => 'not_registered', 'legal_texts_confirmed' => true], $user, only: true);
        $customer = app(Companies::class)->create(['company' => ['name' => 'Small customer', 'kind' => 'customer', 'document_locale' => 'bs', 'currency' => 'BAM', 'payment_days' => 14, 'einvoice_format' => 'pdf'], 'tax' => ['tax_status' => 'domestic', 'country_code' => 'BA', 'tax_number' => '4200000000002'], 'address' => ['line1' => 'Testna 6', 'line2' => null, 'city' => 'Travnik', 'postal_code' => '72270', 'region' => null, 'country_code' => 'BA']], $user);
        $project = Project::query()->create(['number' => 'S-1', 'name' => 'Small project', 'company_id' => $customer->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM']);
        $package = WorkPackage::query()->create(['project_id' => $project->id, 'wbs_code' => '1', 'path' => '0001', 'sort_order' => 1, 'name' => 'Consulting', 'status' => 'open', 'billable' => true]);
        ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
        // The first Wednesday of last month: a day somebody works on, unless it is a holiday.
        $day = now()->subMonthNoOverflow()->firstOfMonth(CarbonInterface::WEDNESDAY)->toDateString();
        TimeEntry::query()->create(['user_id' => $user->id, 'project_id' => $project->id, 'work_package_id' => $package->id, 'work_date' => $day, 'duration_minutes' => 90, 'billable_minutes' => 90, 'description' => 'Website', 'status' => 'draft']);
    }

    /**
     * A license and the module of supplier invoices for the browser tests that need them, both switched off again:
     * business() in tests/e2e/support.ts switches them on for one test, the other tests see the Community edition.
     *
     * The key pair is made here and its secret part forgotten. Its public part goes only into the configuration that
     * tests/e2e/serve.ts cached for this server, so the keys of the release (config/license-keys.php) stay as they are.
     */
    private function business(User $desk, Project $project): void
    {
        $cache = app()->getCachedConfigPath();
        if ($cache !== base_path(self::CONFIG_CACHE) || ! is_file($cache)) {
            return;
        }

        $pair = sodium_crypto_sign_keypair();
        $key = ['kid' => 'e2e', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => now()->subDay()->toIso8601ZuluString(), 'valid_until' => now()->addYear()->toIso8601ZuluString(), 'status' => 'active'];
        config(['license-keys.keys' => [$key]]);
        /** @var array<string, mixed> $config */
        $config = require $cache;
        file_put_contents($cache, '<?php return '.var_export([...$config, 'license-keys' => ['keys' => [$key]]], true).';'.PHP_EOL);

        app()->forgetScopedInstances();
        app(InstanceLicense::class)->install(LicenseToken::encode([
            'addons' => [], 'features' => [], 'binding' => ['domains' => ['127.0.0.1'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_e2e', 'name' => 'E2E Company d.o.o.'],
            'edition' => 'business', 'plan' => 'e2e', 'issued_at' => now()->toIso8601ZuluString(), 'not_before' => now()->subHour()->toIso8601ZuluString(), 'expires_at' => now()->addMonths(6)->toIso8601ZuluString(),
            'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'e2e', 'license_id' => 'lic_E2E00000000000000000000000', 'seats' => ['full' => 1000, 'light' => 1000], 'serial' => 1, 'status' => 'active', 'v' => 1,
        ], sodium_crypto_sign_secretkey($pair)));
        app()->forgetScopedInstances();

        foreach (['ai', 'einvoice_inbound', 'command_window', 'automation', 'automation_pro', 'product', 'planning', 'signoff', 'dunning'] as $module) {
            app(TenantModules::class)->enable($module);
        }
        // The model of the assistant is a small server inside its test (tests/e2e/assistant.spec.ts).
        AiSetting::query()->create(['enabled' => true, 'redact' => true]);
        $model = Provider::query()->create(['name' => 'E2E model', 'kind' => 'chat', 'url' => 'http://127.0.0.1:8129/v1', 'api_key' => null, 'model' => 'e2e', 'input_price' => 0, 'output_price' => 0]);
        UseCaseSetting::query()->create(['use_case' => 'command_window.command', 'enabled' => true, 'provider_id' => $model->id, 'categories' => ['commands']]);
        UseCaseSetting::query()->create(['use_case' => 'command_window.document', 'enabled' => true, 'provider_id' => $model->id, 'categories' => ['documents', 'commands']]);
        UseCaseSetting::query()->create(['use_case' => 'command_window.picture', 'enabled' => true, 'provider_id' => $model->id, 'categories' => ['pictures']]);
        UseCaseSetting::query()->create(['use_case' => 'servicedesk.reply', 'enabled' => true, 'provider_id' => $model->id, 'categories' => ['texts']]);
        UseCaseSetting::query()->create(['use_case' => 'servicedesk.sort', 'enabled' => true, 'provider_id' => $model->id, 'categories' => ['texts']]);
        // A contact of the customer who has set a password already, and the project for requests (S-1893, S-1994).
        app(TenantModules::class)->enable('servicedesk');
        $contact = Contact::query()->where('email_normalized', self::CONTACT_EMAIL)->sole();
        $anna = User::query()->forceCreate(['name' => 'Anna Contact', 'email' => self::CONTACT_EMAIL, 'password' => self::PASSWORD, 'email_verified_at' => now(), 'user_type' => UserType::Portal, 'locale' => 'en']);
        app(RoleManager::class)->assign($anna, Role::query()->where('key', 'customer')->sole());
        // By table: the source of the Community edition names no class of a commercial module.
        $row = fn (array $values): array => ['id' => (string) Str::ulid(), 'tenant_id' => $desk->tenant_id, 'company_id' => $contact->company_id, 'created_at' => now(), 'updated_at' => now(), ...$values];
        DB::table('portal_accounts')->insert($row(['user_id' => $anna->id, 'contact_id' => $contact->id, 'sees_all' => false, 'invited_by' => $desk->id, 'invited_at' => now(), 'confirmed_at' => now()]));
        DB::table('service_places')->insert($row(['project_id' => $project->id]));
        // A mail nobody knows, which waits for a decision (S-1977).
        DB::table('service_inbound_mails')->insert(array_diff_key($row(['mailbox_id' => (string) Str::ulid(), 'uid' => 1, 'status' => 'waiting', 'reason' => 'unknown', 'email' => 'nina.with.a.rather.long.address@somewhere-else.example.test', 'arrived_at' => now(),
            'sender' => Crypt::encryptString('Nina Nova'), 'subject' => Crypt::encryptString('A question about the scanner'), 'body' => Crypt::encryptString("Hello,\nthe scanner is slow since Monday.\nNina")]), ['company_id' => true]));

        foreach (['dunning', 'signoff', 'planning', 'product', 'automation_pro', 'automation', 'command_window', 'einvoice_inbound', 'ai', 'servicedesk'] as $module) {
            app(TenantModules::class)->disable($module);
        }
        DB::table('instance_licenses')->update(['is_active' => false]);
    }
}
