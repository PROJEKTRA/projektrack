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
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Projects\Domain\WorkPackage;
use Modules\Rates\Domain\Rates;
use Modules\ServiceReports\Contracts\ReportDocuments;
use Modules\ServiceReports\Domain\PersonalReports;
use Modules\ServiceReports\Domain\ReportBatch;
use Modules\ServiceReports\Domain\ReportFiles;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\ServiceReports\Domain\ServiceReportFile;
use Modules\Timesheets\Domain\TimeEntry;
use Modules\Timesheets\Domain\Timesheets;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * S-1827: one report for a customer or on a person, over several projects.
 */

beforeEach(function () {
    $this->travelTo('2026-06-05 09:00:00');
    $this->tenant->update(['base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['rates', 'service_reports'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->controller = wideUser('controller');
    $this->company = wideCompany('Muster GmbH');
    $this->one = wideProject('P-00001', 'Migration', $this->company);
    $this->two = wideProject('P-00002', 'Support', $this->company);
    $this->emir = wideUser('employee');
    foreach ([$this->one, $this->two] as [$project]) {
        wideJoin($this->emir, $project);
    }
    app(Rates::class)->add('tenant', null, '90.00', 'EUR', '2026-01-01', $this->controller);
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

function wideUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function wideCompany(string $name): Company
{
    return Company::query()->create(['number' => 'C-'.Str::random(5), 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

/** @return array{0: Project, 1: WorkPackage} both projects have a package of the same name */
function wideProject(string $number, string $name, Company $company, string $currency = 'EUR'): array
{
    $project = Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => $currency]);

    return [$project, app(WorkBreakdown::class)->add($project, ['name' => 'Consulting', 'billable' => true], null)];
}

function wideJoin(User $user, Project $project, string $role = 'project_member'): void
{
    ProjectMember::query()->create(['project_id' => $project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', $role)->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($user);
    app()->forgetScopedInstances();
}

function wideBook(User $user, WorkPackage $package, string $date, int $minutes, string $text = 'Work'): TimeEntry
{
    $entry = app(Timesheets::class)->book($user, $package->id, $date, $minutes, $text);
    app(Timesheets::class)->submitWeek($user, $date);
    app(Timesheets::class)->approve(test()->controller, [(string) $entry?->id]);

    return $entry->refresh();
}

/** @param array<string, mixed> $changes */
function widePost(array $changes = [], ?User $as = null): TestResponse
{
    return test()->actingAs($as ?? test()->controller)->post('/service-reports', array_replace(['scope' => 'company', 'scope_id' => test()->company->id, 'period_from' => '2026-05-01', 'period_to' => '2026-05-31', 'with_amounts' => true], $changes));
}

/** @param array<string, mixed> $changes */
function wideReport(array $changes = [], ?User $as = null): ServiceReport
{
    widePost($changes, $as)->assertSessionHasNoErrors()->assertRedirect('/service-reports');

    return ServiceReport::query()->orderByDesc('number')->orderByDesc('version')->firstOrFail();
}

/** The text of a file of the report, without its markup. */
function wideText(ServiceReport $report, string $format): string
{
    $bytes = app(ReportFiles::class)->render($report, $format);
    if ($format === 'csv') {
        return $bytes;
    }
    $path = (string) tempnam(sys_get_temp_dir(), 'wide');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    $zip->open($path);
    $text = $zip->getFromName($format === 'docx' ? 'word/document.xml' : 'xl/sharedStrings.xml');
    $zip->close();
    unlink($path);

    return str_replace("\u{a0}", ' ', strip_tags(str_replace('</w:t>', ' ', (string) $text)));
}

/** @return list<list<mixed>> */
function wideReportSheet(ServiceReport $report): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'wide');
    file_put_contents($path, app(ReportFiles::class)->render($report, 'xlsx'));
    try {
        return (new Xlsx)->load($path)->getActiveSheet()->toArray(null, true, false);
    } finally {
        unlink($path);
    }
}

it('puts the approved time of all projects of a customer into one report, with a sum for each and one for all', function () {
    // 1 minute at 100.00 is 1.67: rounded once for each project, over both it would be 3.33.
    app(Rates::class)->add('tenant', null, '100.00', 'EUR', '2026-05-01', $this->controller);
    wideBook($this->emir, $this->one[1], '2026-05-04', 1, 'Move');
    wideBook($this->emir, $this->two[1], '2026-05-05', 1, 'Help');
    $other = wideProject('P-00009', 'Other', wideCompany('Else GmbH'));
    wideJoin($this->emir, $other[0]);
    wideBook($this->emir, $other[1], '2026-05-06', 60);

    $report = wideReport();
    $content = $report->content();
    expect($report->number)->toBe('SR-2026-0001')->and($report->project_id)->toBeNull()->and($report->projectIds())->toEqualCanonicalizing([$this->one[0]->id, $this->two[0]->id])
        ->and($content['company'])->toBe('Muster GmbH')->and($content['minutes'])->toBe(2)
        ->and($content['totals']['project'])->toEqual(['P-00001 Migration' => 1, 'P-00002 Support' => 1])
        ->and($content['project_amounts'])->toEqual(['P-00001 Migration' => ['EUR' => 167], 'P-00002 Support' => ['EUR' => 167]])
        ->and($content['amounts'])->toEqual(['EUR' => 334])
        // Packages of the same name stay two.
        ->and($content['totals']['package'])->toHaveCount(2)
        ->and(array_column($content['lines'], 'description'))->toBe(['Move', 'Help']);

    // The same amounts in the files.
    expect(wideText($report, 'docx'))->toContain('P-00001 Migration 0:01 EUR 1.67')->toContain('EUR 3.34');
    $sheet = wideReportSheet($report);
    expect(array_filter(array_column($sheet, 6, 0), is_numeric(...)))->toMatchArray(['P-00001 Migration' => 1.67, 'P-00002 Support' => 1.67]);

    // Approval, files, versions as for a project.
    $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors()->assertRedirect();
    expect($report->refresh()->status())->toBe('approved')->and(ServiceReportFile::query()->where('service_report_id', $report->id)->count())->toBe(4);
    $this->post("/service-reports/{$report->id}/versions")->assertSessionHasNoErrors()->assertRedirect();
    $next = ServiceReport::query()->where('version', 2)->sole();
    expect($next->label())->toBe('SR-2026-0001 v2')->and($next->scope)->toBe('company')->and($next->projectIds())->toEqualCanonicalizing($report->projectIds());

    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->component('ServiceReports::Reports', false)->where('reports.0.scope', 'Muster GmbH')->where('reports.0.project', '')->where('reports.0.may_invoice', false)->etc());
});

it('reports the time of a person in all projects and customers, for the inside only', function () {
    $other = wideProject('P-00009', 'Other', wideCompany('Else GmbH'));
    wideJoin($this->emir, $other[0]);
    $lena = wideUser('employee');
    wideJoin($lena, $this->one[0]);
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    wideBook($this->emir, $other[1], '2026-05-05', 30);
    wideBook($lena, $this->one[1], '2026-05-05', 45);

    $report = wideReport(['scope' => 'person', 'scope_id' => $this->emir->id]);
    $content = $report->content();
    expect($content['minutes'])->toBe(90)->and($content['company'])->toBe('')->and($content['totals']['user'])->toEqual([$this->emir->name => 90]);
    $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors()->assertRedirect();

    $shown = null;
    View::composer('service_reports::report', function ($view) use (&$shown): void {
        $shown = $view->getData();
    });
    app(ReportFiles::class)->render($report, 'pdf');
    expect(view('service_reports::report', $shown)->render())->toContain('Samo za internu upotrebu')->not->toContain('class="sign"');
    foreach (['docx', 'xlsx', 'csv'] as $format) {
        expect(wideText($report, $format))->toContain('Samo za internu upotrebu');
    }
    // The ZIP of a period is for the customers.
    expect(array_column(app(ReportBatch::class)->of('2026-05-01', '2026-05-31', $this->controller), 'id'))->toBe([]);
    // Work only an internal report names was reported to no customer; the person finds the report in their own data.
    $records = app(PersonalReports::class);
    expect($records->open($this->emir))->toHaveCount(1)->and($records->export($this->emir)['service_reports'][0])->toMatchArray(['number' => $report->number, 'about' => true]);
});

it('neither invoices nor sends out what is not for one project or not for the customer', function () {
    app(TenantModules::class)->enable('invoices');
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    foreach (['company' => $this->company->id, 'person' => $this->emir->id] as $scope => $id) {
        $report = wideReport(['scope' => $scope, 'scope_id' => $id]);
        $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors()->assertRedirect();
        $this->from('/service-reports')->post('/invoices/from-report', ['report_id' => $report->id, 'group_by' => 'package'])->assertSessionHasErrors(['report_id' => __('service_reports:errors.many_projects')]);
    }

    $documents = app(ReportDocuments::class);
    $person = ServiceReport::query()->where('scope', 'person')->sole();
    expect(array_column($documents->approved($this->controller, 'service_reports.view'), 'id'))->toBe([ServiceReport::query()->where('scope', 'company')->sole()->id])
        ->and($documents->find($person->id))->toBeNull()
        ->and(fn () => $documents->get($person->id, $this->controller, 'service_reports.view'))->toThrow(NotFoundHttpException::class);
});

it('says how many projects are left out without their names, and does not let such a report be approved', function () {
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    wideBook($this->emir, $this->two[1], '2026-05-05', 60);
    $lead = wideUser('employee');
    wideJoin($lead, $this->one[0], 'project_lead');

    $response = widePost(['with_amounts' => false], $lead)->assertSessionHasNoErrors();
    $report = ServiceReport::query()->sole();
    $toast = session('inertia.flash_data')['toast'];
    expect($report->left_out)->toBe(1)->and($report->content()['minutes'])->toBe(60)->and($toast['type'])->toBe('warning')->and($toast['message'])->toContain('1 project')->not->toContain('Support');
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->where('reports.0.left_out', 1)->where('reports.0.may_approve', false)->etc());

    foreach ([$lead, $this->controller] as $user) {
        $this->actingAs($user)->from('/service-reports')->post("/service-reports/{$report->id}/approve")->assertSessionHasErrors('report');
    }
    expect($report->refresh()->approved_at)->toBeNull();

    // Said in the files as well, and by the API.
    foreach (['docx', 'xlsx', 'csv'] as $format) {
        expect(wideText($report, $format))->toContain('1 project with time is missing');
    }
    // On a colleague only that there are others, never how many.
    wideJoin($this->emir, wideProject('P-00004', 'Third', $this->company)[0]);
    wideBook($this->emir, WorkPackage::query()->latest('id')->firstOrFail(), '2026-05-06', 60);
    widePost(['with_amounts' => false, 'scope' => 'person', 'scope_id' => $this->emir->id], $lead)->assertSessionHasNoErrors();
    expect(ServiceReport::query()->where('scope', 'person')->sole()->left_out)->toBe(1)->and(session('inertia.flash_data')['toast']['message'])->toContain('in other projects');

    // Nothing of what the lead may report: as if there were no time at all.
    $april = ['with_amounts' => false, 'period_from' => '2026-04-01', 'period_to' => '2026-04-30'];
    wideBook($this->emir, $this->two[1], '2026-04-07', 60);
    widePost($april, $lead)->assertSessionHasErrors(['period_from' => __('service_reports:errors.empty')]);
    widePost(['scope' => 'person', 'scope_id' => $this->emir->id, ...$april], $lead)->assertSessionHasErrors(['period_from' => __('service_reports:errors.empty')]);
});

it('adds the amounts of each currency by itself, and shows them only with the right in every project', function () {
    $bam = wideProject('P-00003', 'Sarajevo', $this->company, 'BAM');
    wideJoin($this->emir, $bam[0]);
    app(Rates::class)->add('project', $bam[0]->id, '100.00', 'BAM', '2026-01-01', $this->controller);
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    wideBook($this->emir, $bam[1], '2026-05-05', 60);

    $report = wideReport();
    expect($report->content()['amounts'])->toEqual(['EUR' => 9000, 'BAM' => 10000]);

    // A lead of both projects who may see the amounts in one of them only.
    $lead = wideUser('employee');
    $role = ProjectRole::query()->create(['key' => 'with-amounts', 'name' => 'With amounts']);
    foreach (['projects.view', 'service_reports.view', 'service_reports.generate', 'service_reports.view_amounts'] as $right) {
        DB::table('project_role_permissions')->insert(['tenant_id' => $this->tenant->id, 'project_role_id' => $role->id, 'permission_key' => $right]);
    }
    ProjectMember::query()->create(['project_id' => $this->one[0]->id, 'user_id' => $lead->id, 'project_role_id' => $role->id]);
    wideJoin($lead, $bam[0], 'project_lead');
    widePost([], $lead)->assertSessionHasErrors(['with_amounts' => __('service_reports:errors.amounts_somewhere')]);
    $this->get("/service-reports/{$report->id}/figures")->assertNotFound();
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->has('reports', 0)->etc());
    expect(wideReport(['with_amounts' => false], $lead)->content()['amounts'])->toBe([]);
});

it('opens a report only for who may see the reports of every project in it', function () {
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    wideBook($this->emir, $this->two[1], '2026-05-05', 60);
    $report = wideReport(['with_amounts' => false]);
    $lead = wideUser('employee');
    wideJoin($lead, $this->one[0], 'project_lead');

    $this->actingAs($lead)->get("/service-reports/{$report->id}/download/pdf")->assertNotFound();
    $this->post("/service-reports/{$report->id}/approve")->assertNotFound();
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->has('reports', 0)->etc());

    wideJoin($lead, $this->two[0], 'project_lead');
    $this->get("/service-reports/{$report->id}/figures")->assertOk()->assertJsonPath('minutes', 120);
    $this->get('/service-reports')->assertInertia(fn (AssertableInertia $p) => $p->has('reports', 1)->where('reports.0.may_approve', true)->etc());
});

it('marks a report outdated when time of one of its projects changes, also of a project that had none', function () {
    $entry = wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    $company = wideReport();
    $person = wideReport(['scope' => 'person', 'scope_id' => $this->emir->id]);
    $this->post("/service-reports/{$company->id}/approve")->assertSessionHasNoErrors()->assertRedirect();

    // Someone else in another project of the customer: only the report of the customer.
    $lena = wideUser('employee');
    wideJoin($lena, $this->two[0]);
    wideBook($lena, $this->two[1], '2026-05-06', 30);
    expect($company->refresh()->status())->toBe('outdated')->and($person->refresh()->status())->toBe('draft');

    app(Timesheets::class)->correct($this->controller, $entry, 30, 'x');
    expect($person->refresh()->status())->toBe('outdated');

    // A later month is of no matter.
    $next = wideReport();
    wideBook($this->emir, $this->one[1], '2026-06-02', 60);
    expect($next->refresh()->status())->toBe('draft');
});

it('keeps a report of a customer marked when a project went to another customer since', function () {
    $entry = wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    $report = wideReport();
    $this->one[0]->update(['company_id' => wideCompany('Else GmbH')->id]);
    app(Timesheets::class)->correct($this->controller, $entry, 30, 'x');
    expect($report->refresh()->status())->toBe('outdated');
});

it('refuses a customer or person of another tenant, and a project beside it', function () {
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    widePost(['scope_id' => (string) Str::ulid()])->assertSessionHasErrors('scope_id');
    widePost(['scope' => 'person', 'scope_id' => (string) Str::ulid()])->assertSessionHasErrors('scope_id');
    widePost(['scope_id' => null])->assertSessionHasErrors('scope_id');
    widePost(['scope' => 'project', 'scope_id' => null])->assertSessionHasErrors('project_id');
    expect(ServiceReport::query()->count())->toBe(0);
});

it('makes, lists and hands out such reports through the API', function () {
    foreach (['controller', 'employee'] as $role) {
        app(RoleManager::class)->grant(Role::query()->where('key', $role)->firstOrFail(), ['core.api_tokens.manage']);
    }
    app()->forgetScopedInstances();
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    Sanctum::actingAs($this->controller->fresh(), ['service_reports:write', 'service_reports:read']);
    $id = $this->postJson('/api/v1/service-reports', ['scope' => 'company', 'scope_id' => $this->company->id, 'period_from' => '2026-05-01', 'period_to' => '2026-05-31'])->assertCreated()->json('id');

    $this->getJson('/api/v1/service-reports')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.scope', 'company')->assertJsonPath('data.0.scope_id', $this->company->id)->assertJsonPath('data.0.project_ids', [$this->one[0]->id])->assertJsonPath('pages', 1);
    expect($this->get("/api/v1/service-reports/{$id}/download/pdf")->assertOk()->getContent())->toStartWith('%PDF-');
    $this->get("/api/v1/service-reports/{$id}/download/exe")->assertNotFound();

    app()->forgetScopedInstances();
    Sanctum::actingAs($this->emir->fresh(), ['service_reports:read']);
    $this->getJson("/api/v1/service-reports/{$id}/download/pdf")->assertNotFound();
});

it('makes a report over 100 projects and 5,000 entries in time and with few queries', function () {
    $rows = [];
    for ($p = 0; $p < 100; $p++) {
        [$project, $package] = wideProject(sprintf('Q-%05d', $p), "Bulk {$p}", $this->company);
        for ($n = 0; $n < 50; $n++) {
            $rows[] = ['id' => strtolower((string) Str::ulid()), 'tenant_id' => $this->tenant->id, 'user_id' => $this->emir->id, 'project_id' => $project->id, 'work_package_id' => $package->id, 'work_date' => sprintf('2026-05-%02d', $n % 28 + 1), 'duration_minutes' => 30, 'billable_minutes' => 30, 'description' => 'Work on the things of the day', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now()];
        }
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        DB::table('time_entries')->insert($chunk);
    }
    DB::enableQueryLog();
    $start = getrusage()['ru_utime.tv_sec'];
    $report = app(Reports::class)->across('company', $this->company->id, '2026-05-01', '2026-05-31', true, $this->controller);
    expect($report->content()['minutes'])->toBe(150000)->and(count(DB::getQueryLog()))->toBeLessThan(250)->and(getrusage()['ru_utime.tv_sec'] - $start)->toBeLessThan(20);

    // Every file of it: the PDF library refuses a text over a limit, and the sheet took minutes (S-1827).
    foreach (['pdf' => 90, 'docx' => 60, 'xlsx' => 30, 'csv' => 5] as $format => $seconds) {
        $start = getrusage()['ru_utime.tv_sec'];
        expect(strlen(app(ReportFiles::class)->render($report, $format)))->toBeGreaterThan(10_000)
            ->and(getrusage()['ru_utime.tv_sec'] - $start)->toBeLessThan($seconds, $format);
    }
});

it('makes no next version while a project of the customer would be left out of it', function () {
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    $report = wideReport(['with_amounts' => false]);
    $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors()->assertRedirect();
    $lead = wideUser('employee');
    wideJoin($lead, $this->one[0], 'project_lead');
    wideBook($this->emir, $this->two[1], '2026-05-05', 60);

    $this->withSession(['auth.password_confirmed_at' => time()])->actingAs($lead)->from('/service-reports')->post("/service-reports/{$report->id}/versions")->assertSessionHasErrors(['report' => __('service_reports:errors.left_out', ['count' => 1])]);
    expect(ServiceReport::query()->count())->toBe(1);
    $this->actingAs($this->controller)->post("/service-reports/{$report->id}/versions")->assertSessionHasNoErrors()->assertRedirect();
    expect(ServiceReport::query()->where('version', 2)->sole()->left_out)->toBe(0);
});

it('names time without a rate in every file and on the page of a signature', function () {
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    DB::table('rate_rules')->update(['valid_from' => '2026-05-05']);
    app()->forgetScopedInstances();
    wideBook($this->emir, $this->two[1], '2026-05-05', 60);
    $bare = wideProject('P-00005', 'Bare', $this->company, 'BAM');
    wideJoin($this->emir, $bare[0]);
    wideBook($this->emir, $bare[1], '2026-05-04', 60);
    $report = wideReport();
    expect($report->content()['unvalued'])->toBeGreaterThan(0);
    foreach (['docx', 'xlsx', 'csv'] as $format) {
        expect(wideText($report, $format))->toMatch('/no rate and no amount/');
    }
    // The columns of the table name the project of each row.
    $rows = array_map(fn (string $row): array => str_getcsv($row, ';', escape: ''), explode("\r\n", wideText($report, 'csv')));
    expect($rows[0][2])->toBe('Project')->and($rows[0][3])->toBe('Work package')->and(array_column(array_slice($rows, 1, 3), 2))->toContain('P-00005 Bare');
    expect(implode(' ', array_column(app(ReportDocuments::class)->page($report->id)['totals'], 'label')))->toMatch('/no rate and no amount/');
});

it('says that time of the customer waits for approval, also in a project that is not in the report', function () {
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    app(Timesheets::class)->book($this->emir, $this->two[1]->id, '2026-05-05', 60, 'Waits');
    widePost()->assertSessionHasNoErrors()->assertRedirect();
    expect(session('inertia.flash_data')['toast'])->toMatchArray(['type' => 'warning', 'message' => __('service_reports:generated_open', ['number' => 'SR-2026-0001', 'count' => 1])]);
    // On a person: only of the projects in the report.
    app(Timesheets::class)->book($this->emir, $this->one[1]->id, '2026-05-06', 60, 'Waits');
    widePost(['scope' => 'person', 'scope_id' => $this->emir->id])->assertSessionHasNoErrors();
    expect(session('inertia.flash_data')['toast'])->toMatchArray(['type' => 'warning', 'message' => __('service_reports:generated_open', ['number' => 'SR-2026-0002', 'count' => 1])]);
});

it('reads only the reports an approval of time can concern, and never their content', function () {
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    $other = wideProject('P-00009', 'Other', wideCompany('Else GmbH'));
    wideJoin($this->emir, $other[0]);
    wideBook($this->emir, $other[1], '2026-05-05', 60);
    wideReport(['scope' => 'person', 'scope_id' => $this->emir->id]);
    wideReport(['scope_id' => $other[0]->company_id]);
    $mine = wideReport();
    $lena = wideUser('employee');
    wideJoin($lena, $this->one[0]);

    $read = [];
    ServiceReport::retrieved(function (ServiceReport $r) use (&$read): void {
        $read[$r->id] = array_key_exists('snapshot', $r->getAttributes());
    });
    wideBook($lena, $this->one[1], '2026-05-06', 30);
    expect($read)->toBe([$mine->id => false])->and($mine->refresh()->status())->toBe('outdated');
});

it('locks and reads nothing for a lead without a right at the customer', function () {
    wideBook($this->emir, $this->one[1], '2026-05-04', 60);
    $else = wideProject('P-00009', 'Other', wideCompany('Else GmbH'));
    $lead = wideUser('employee');
    wideJoin($lead, $else[0], 'project_lead');
    DB::enableQueryLog();
    widePost(['with_amounts' => false], $lead)->assertSessionHasErrors(['period_from' => __('service_reports:errors.empty')]);
    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql): bool => str_contains(str_replace('`', '"', $sql), 'from "time_entries"')))->toBe([]);
});
