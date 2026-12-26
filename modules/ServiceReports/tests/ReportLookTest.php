<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Authorization\Permissions;
use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\User;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\Rates;
use Modules\Rates\Domain\Surcharges;
use Modules\ServiceReports\Contracts\ApprovedReports;
use Modules\ServiceReports\Domain\ApprovedDocuments;
use Modules\ServiceReports\Domain\ReportBatch;
use Modules\ServiceReports\Domain\ReportFiles;
use Modules\ServiceReports\Domain\Reports;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\Timesheets\Domain\Timesheets;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/*
 * S-1840: what a report shows, how it is grouped and ordered, and in which language.
 */

beforeEach(function () {
    $this->travelTo('2026-06-05 09:00:00');
    $this->tenant->update(['base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['rates', 'service_reports'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->controller = lookUser('controller', 'Lena Lead');
    $this->company = lookCompany('Muster GmbH');
    $this->project = Project::query()->create(['number' => 'P-00001', 'name' => 'Migration', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->alpha = app(WorkBreakdown::class)->add($this->project, ['name' => 'Alpha', 'billable' => true], null);
    $this->beta = app(WorkBreakdown::class)->add($this->project, ['name' => 'Beta', 'billable' => true], null);
    [$this->emir, $this->zora] = [lookUser('employee', 'Emir Worker'), lookUser('employee', 'Zora Worker')];
    foreach ([$this->emir, $this->zora] as $user) {
        ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $user->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    }
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($this->emir);
    app(RoleManager::class)->refreshUserType($this->zora);
    app()->forgetScopedInstances();
    app(Rates::class)->add('tenant', null, '91.00', 'EUR', '2026-01-01', $this->controller);
    // 20 minutes for 91.00 are 30.333…: added up by row the amount would be another one than by package.
    foreach ([[$this->emir, $this->beta, '2026-05-04', 20], [$this->zora, $this->alpha, '2026-05-05', 20], [$this->emir, $this->alpha, '2026-05-06', 20], [$this->zora, $this->beta, '2026-05-07', 20], [$this->emir, $this->beta, '2026-05-08', 40]] as $i => [$user, $package, $date, $minutes]) {
        $entry = app(Timesheets::class)->book($user, $package->id, $date, $minutes, 'Task '.($i + 1));
        app(Timesheets::class)->submitBetween($user, $date, $date);
        app(Timesheets::class)->approve($this->controller, [(string) $entry?->id]);
    }
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

function lookUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function lookCompany(string $name): Company
{
    return Company::query()->create(['number' => 'C-'.Str::random(5), 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

/** @param array<string, mixed> $changes */
function lookPost(array $changes = [], string $to = ''): TestResponse
{
    return test()->actingAs(test()->controller)->post("/service-reports{$to}", array_replace(['project_id' => test()->project->id, 'period_from' => '2026-05-01', 'period_to' => '2026-05-31', 'with_amounts' => true], $changes));
}

/**
 * @param  array<string, mixed>|null  $look
 * @param  array<string, mixed>  $changes
 */
function lookReport(?array $look, array $changes = []): ServiceReport
{
    lookPost([...($look === null ? [] : ['look' => $look]), ...$changes])->assertSessionHasNoErrors()->assertRedirect('/service-reports');

    return ServiceReport::query()->orderByDesc('number')->orderByDesc('version')->firstOrFail();
}

function lookHtml(ServiceReport $report): string
{
    $html = '';
    View::composer('service_reports::report', function ($view) use (&$html): void {
        $html = $html === '' ? 'busy' : $html;
        if ($html === 'busy') {
            $html = (string) preg_replace('/\s+/', ' ', strip_tags(str_replace(['</td>', '</th>'], '|', View::file($view->getPath(), $view->getData())->render())));
        }
    });
    app(ReportFiles::class)->render($report, 'pdf');

    return $html;
}

function lookWord(ServiceReport $report): string
{
    $file = (string) tempnam(sys_get_temp_dir(), 'look');
    file_put_contents($file, app(ReportFiles::class)->render($report, 'docx'));
    $zip = new ZipArchive;
    $zip->open($file);
    $text = strip_tags(str_replace('</w:tc>', '|', (string) $zip->getFromName('word/document.xml')));
    $zip->close();
    unlink($file);

    return $text;
}

function lookSheet(ServiceReport $report): Worksheet
{
    $file = (string) tempnam(sys_get_temp_dir(), 'look');
    file_put_contents($file, app(ReportFiles::class)->render($report, 'xlsx'));
    $sheet = (new Xlsx)->load($file)->getActiveSheet();
    unlink($file);

    return $sheet;
}

/** @return list<list<string>> */
function lookCsv(ServiceReport $report): array
{
    return array_map(fn (string $line): array => array_map(strval(...), str_getcsv($line, ';', '"', '')), array_values(array_filter(explode("\r\n", substr(app(ReportFiles::class)->render($report, 'csv'), 3)))));
}

/** @return list<string> the tasks in the order in which they stand in a text */
function lookOrder(string $text): array
{
    preg_match_all('/Task \d/', $text, $found);

    return $found[0];
}

it('groups by package, orders by date and leaves out the person in all four files', function () {
    $report = lookReport(['columns' => ['package'], 'group' => 'package', 'order' => 'date']);
    $tasks = ['Task 2', 'Task 3', 'Task 1', 'Task 4', 'Task 5'];
    [$html, $word, $sheet, $csv] = [lookHtml($report), lookWord($report), lookSheet($report), lookCsv($report)];

    expect(lookOrder($html))->toBe($tasks)->and(lookOrder($word))->toBe($tasks)
        ->and(array_column(array_slice($csv, 1), 3))->toBe($tasks)
        ->and($csv[0])->toBe(['Date', 'Work package', 'Minutes', 'Description', 'Rate', 'Currency', 'Amount']);
    // Each group has its name and its hours at its head.
    expect($html)->toMatch('/1 Alpha\s*\|\s*0:40\s*\|/')->toMatch('/2 Beta\s*\|\s*1:20\s*\|/');
    expect($word)->toContain('1 Alpha|0:40|')->toContain('2 Beta|1:20|');
    expect($sheet->getCell('A2')->getValue())->toBe('1 Alpha')->and(array_map(fn (int $r): mixed => $sheet->getCell("C{$r}")->getValue(), [3, 4, 6, 7, 8]))->toBe($tasks);

    // No name anywhere, also not behind the files.
    $all = $html.$word.json_encode($sheet->toArray()).json_encode($csv).$report->snapshot.json_encode($report->figures());
    expect($all)->not->toContain('Emir')->not->toContain('Zora')->and($report->figures()['people'])->toBe([]);
    $this->actingAs($this->controller)->get("/service-reports/{$report->id}/figures")->assertOk()->assertJsonPath('people', [])->assertJsonPath('minutes', 120);
});

it('has the same sums with every choice, to the minute and to the cent', function (array $look) {
    [$plain, $chosen] = [lookReport(null)->content(), lookReport($look)];
    $content = $chosen->content();
    expect($content['minutes'])->toBe($plain['minutes'])->and($content['amounts'])->toEqual($plain['amounts'])->and($content['totals']['package'])->toEqual($plain['totals']['package']);

    // The spreadsheet calculates the same with formulas.
    $sheet = lookSheet($chosen);
    $total = collect(range(1, 40))->first(fn (int $r): bool => $sheet->getCell("A{$r}")->getValue() === 'Total');
    $columns = array_flip(array_filter($sheet->rangeToArray('A1:J1')[0], is_string(...)));
    [$hours, $amount, $text] = array_map(fn (string $c): string => chr(65 + $columns[$c]), ['Hours', 'Amount', 'Description']);
    expect($sheet->getCell("{$hours}{$total}")->getValue())->toStartWith('=')
        ->and((int) round($sheet->getCell("{$hours}{$total}")->getCalculatedValue() * 1440))->toBe(120)
        ->and((int) round($sheet->getCell("{$amount}{$total}")->getCalculatedValue() * 100))->toBe($plain['amounts']['EUR']);
    foreach (range(2, $total - 1) as $r) {
        // The head of a group has no text, and its hours are a formula.
        expect($sheet->getCell("{$hours}{$r}")->getValue())->toStartWith($sheet->getCell("{$text}{$r}")->getValue() === null ? '=SUBTOTAL(' : '=');
    }
})->with([
    'by package' => [['columns' => ['package'], 'group' => 'package']],
    'by person' => [['columns' => ['user', 'package'], 'group' => 'user', 'order' => 'date_desc']],
    'by role' => [['columns' => ['role', 'category'], 'group' => 'role']],
    'by category' => [['columns' => [], 'group' => 'category']],
    'newest first' => [['order' => 'date_desc']],
]);

it('has the same sums with several rates, a surcharge and a correction, in all four files and in every group', function (array $look) {
    app(Rates::class)->add('work_package', $this->alpha->id, '133.33', 'EUR', '2026-05-09', $this->controller);
    app(Surcharges::class)->add(['kind' => 'weekend', 'scope' => 'tenant', 'scope_id' => null, 'mode' => 'percent', 'value' => '50', 'currency' => null, 'valid_from' => '2026-05-09'], $this->controller);
    app()->forgetScopedInstances();
    // A Saturday, a Monday, and an entry that was wrong.
    foreach ([[$this->emir, $this->alpha, '2026-05-09', 20], [$this->zora, $this->alpha, '2026-05-11', 50], [$this->zora, $this->beta, '2026-05-12', 20]] as $i => [$user, $package, $date, $minutes]) {
        $entry = app(Timesheets::class)->book($user, $package->id, $date, $minutes, 'Task '.($i + 6));
        app(Timesheets::class)->submitBetween($user, $date, $date);
        app(Timesheets::class)->approve($this->controller, [(string) $entry?->id]);
    }
    app(Timesheets::class)->correct($this->controller, $entry->refresh(), 35, 'forgot a quarter');

    [$plain, $report] = [lookReport(null)->content(), lookReport($look)];
    $content = $report->content();
    expect($plain['minutes'])->toBe(225)->and($content['minutes'])->toBe(225)->and($content['amounts'])->toEqual($plain['amounts']);
    $says = number_format($plain['amounts']['EUR'] / 100, 2);
    expect(lookHtml($report))->toContain($says)->toContain('3:45')->and(html_entity_decode(lookWord($report)))->toContain($says)->toContain('3:45');
    $csv = lookCsv($report);
    $minutes = array_search('Minutes', $csv[0], true);
    expect(array_sum(array_map(fn (array $row): int => (int) $row[$minutes], array_slice($csv, 1))))->toBe(225);

    $sheet = lookSheet($report);
    $total = collect(range(1, 60))->first(fn (int $r): bool => $sheet->getCell("A{$r}")->getValue() === 'Total');
    $columns = array_flip(array_filter($sheet->rangeToArray('A1:J1')[0], is_string(...)));
    [$hours, $amount, $text] = array_map(fn (string $c): string => chr(65 + $columns[$c]), ['Hours', 'Amount', 'Description']);
    $worth = fn (int $r): int => (int) round((float) $sheet->getCell("{$hours}{$r}")->getCalculatedValue() * 1440);
    expect($worth($total))->toBe(225)->and((int) round((float) $sheet->getCell("{$amount}{$total}")->getCalculatedValue() * 100))->toBe($plain['amounts']['EUR']);
    // Each head of a group is worth the rows below it.
    $groups = [];
    foreach (range(2, $total - 1) as $r) {
        if ($sheet->getCell("{$text}{$r}")->getValue() === null) {
            $groups[] = ['says' => $worth($r), 'rows' => 0];
        } elseif ($groups !== []) {
            $groups[count($groups) - 1]['rows'] += $worth($r);
        }
    }
    expect(array_column($groups, 'says'))->toBe(array_column($groups, 'rows'))->and(count($groups))->toBe(($look['group'] ?? null) === null ? 0 : 2);
})->with([
    'by package' => [['columns' => ['user', 'package'], 'group' => 'package']],
    'by person' => [['columns' => ['user', 'package'], 'group' => 'user', 'order' => 'date_desc']],
    'newest first' => [['order' => 'date_desc']],
]);

it('shows date, hours and text always, and the package as long as there are amounts', function () {
    $bare = lookReport(['columns' => []], ['with_amounts' => false]);
    expect(lookCsv($bare)[0])->toBe(['Date', 'Minutes', 'Description'])
        ->and(lookHtml($bare))->toContain('Date|Description|Hours|')->not->toContain('Alpha')
        ->and(lookWord($bare))->not->toContain('Alpha')
        ->and(json_encode(lookSheet($bare)->toArray()))->not->toContain('Alpha');
    // The amount is rounded once per package and rate: nobody could follow it without the package.
    expect(lookCsv(lookReport(['columns' => []]))[0])->toContain('Work package');
    // The page on which a customer approves has the same columns.
    expect(array_column(app(ApprovedDocuments::class)->page($bare->id)['columns'], 'label'))->toBe(['Date', 'Description', 'Hours'])
        ->and(app(ApprovedDocuments::class)->page($bare->id)['rows'][0])->toHaveCount(3);
});

it('orders the newest first and shows role and category as columns', function () {
    $report = lookReport(['columns' => ['user', 'role', 'category'], 'order' => 'date_desc'], ['with_amounts' => false]);
    expect(lookOrder(lookHtml($report)))->toBe(['Task 5', 'Task 4', 'Task 3', 'Task 2', 'Task 1'])
        ->and(lookCsv($report)[0])->toBe(['Date', 'Person', 'Job role', 'Service category', 'Minutes', 'Description'])
        ->and(lookHtml($report))->toContain('Date|Person|Job role|Service category|Description|Hours|');
});

it('refuses a choice that would show what is left out, or that does not exist', function (array $look, string $field) {
    lookPost(['look' => $look])->assertSessionHasErrors($field);
    expect(ServiceReport::query()->count())->toBe(0);
})->with([
    'group by a person left out' => [['columns' => ['package'], 'group' => 'user'], 'look.group'],
    'unknown column' => [['columns' => ['email']], 'look.columns.0'],
    'unknown group' => [['group' => 'description'], 'look.group'],
    'unknown order' => [['order' => 'rate'], 'look.order'],
    'unknown language' => [['locale' => 'tlh'], 'look.locale'],
]);

it('names nobody in the head of a report on one person either', function () {
    $report = lookReport(['columns' => ['package']], ['scope' => 'user', 'scope_id' => $this->emir->id]);
    expect(lookHtml($report).lookWord($report).$report->snapshot)->not->toContain('Emir');
    // A report on a person, for the inside, is about nobody without the name.
    $inside = lookReport(['columns' => ['package']], ['project_id' => null, 'scope' => 'person', 'scope_id' => $this->emir->id]);
    expect($inside->content()['lines'][0])->toHaveKey('user');
});

it('writes this report in another language', function () {
    $report = lookReport(['locale' => 'bs']);
    expect($report->locale)->toBe('bs')->and(lookCsv($report)[0][0])->toBe('Datum')->and(lookReport(null)->locale)->toBe('en');
});

it('keeps the look for the customer, starts the next report with it and uses it for all of a period', function () {
    $look = ['columns' => ['package'], 'group' => 'package', 'order' => 'date', 'locale' => null];
    lookReport($look, ['keep_look' => true]);
    expect(AuditEntry::query()->where('action', 'service_reports.look_kept')->firstOrFail()->contextData())->toEqual(['company' => $this->company->id, 'look' => $look]);
    $this->actingAs($this->controller)->get('/service-reports')->assertInertia(fn (AssertableInertia $page) => $page->component('ServiceReports::Reports', false)
        ->where("looks.{$this->company->id}", $look)->where('projects.0.company_id', $this->company->id)->has('languages'));

    // Without a word about the look it is the one of the customer, here and where all reports of a period are made.
    expect(lookReport(null)->content()['look'])->toEqual($look);
    $made = app(ReportBatch::class)->generate('2026-05-04', '2026-05-06', false, $this->controller)['created'][0];
    expect($made->content()['look'])->toEqual($look);
    // A report of another customer is not changed by it.
    $other = lookCompany('Other GmbH');
    expect(DB::table('report_looks')->where('company_id', $other->id)->exists())->toBeFalse();

    // The usual look again: nothing is kept any more.
    lookReport(['columns' => ['user', 'package']], ['keep_look' => true]);
    expect(DB::table('report_looks')->count())->toBe(0)->and(lookReport(null)->content())->not->toHaveKey('look');
});

it('does not keep a look for a preview, and shows the look in it', function () {
    lookPost(['look' => ['columns' => ['package'], 'group' => 'package'], 'keep_look' => true], '/draft-preview')->assertOk();
    expect(DB::table('report_looks')->count())->toBe(0);
});

it('starts a new version with the look of the version before, whatever is kept since', function () {
    $look = ['columns' => ['package'], 'group' => 'package', 'order' => 'date_desc', 'locale' => 'bs'];
    $first = lookReport($look, ['with_amounts' => false]);
    $this->post("/service-reports/{$first->id}/approve")->assertSessionHasNoErrors();
    $files = fn (): array => array_map(fn (string $as): string => hash('sha256', app(ReportFiles::class)->bytes($first->refresh(), $as, $this->controller)), ['pdf', 'docx', 'xlsx', 'csv']);
    $approved = $files();
    lookReport(['columns' => ['user', 'package', 'role']], ['keep_look' => true]);
    // The approved one stays, byte for byte.
    expect($files())->toBe($approved);
    $next = app(Reports::class)->newVersion($first->refresh(), $this->controller);
    expect($next->version)->toBe(2)->and($next->content()['look'])->toEqual($look)->and($next->locale)->toBe('bs');

    // One from before there were looks stays as it was.
    $old = lookReport(['columns' => ['user', 'package']], ['scope' => 'user', 'scope_id' => $this->zora->id]);
    $this->post("/service-reports/{$old->id}/approve")->assertSessionHasNoErrors();
    expect(app(Reports::class)->newVersion($old->refresh(), $this->controller)->content())->not->toHaveKey('look');
});

it('gives an invoice the same lines in whatever order they stand', function () {
    $lines = function (ServiceReport $report): array {
        $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors();
        $lines = DB::transaction(fn (): array => app(ApprovedReports::class)->forInvoice($report->id, $this->controller)['lines']);
        usort($lines, fn (array $a, array $b): int => $a['entry'] <=> $b['entry']);

        return $lines;
    };
    expect($lines(lookReport(['columns' => ['user'], 'group' => 'user', 'order' => 'date_desc'])))->toEqual($lines(lookReport(null)));
});

it('keeps the projects together in a report over several', function () {
    $second = Project::query()->create(['number' => 'P-00002', 'name' => 'Support', 'company_id' => $this->company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $gamma = app(WorkBreakdown::class)->add($second, ['name' => 'Gamma', 'billable' => true], null);
    ProjectMember::query()->create(['project_id' => $second->id, 'user_id' => $this->emir->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app()->forgetScopedInstances();
    $entry = app(Timesheets::class)->book($this->emir, $gamma->id, '2026-05-02', 60, 'Task 6');
    app(Timesheets::class)->submitBetween($this->emir, '2026-05-02', '2026-05-02');
    app(Timesheets::class)->approve($this->controller, [(string) $entry?->id]);

    $report = lookReport(['columns' => ['user'], 'group' => 'project', 'order' => 'date_desc'], ['project_id' => null, 'scope' => 'company', 'scope_id' => $this->company->id, 'with_amounts' => false]);
    $html = lookHtml($report);
    expect(lookOrder($html))->toBe(['Task 5', 'Task 4', 'Task 3', 'Task 2', 'Task 1', 'Task 6'])->and($html)->toMatch('/P-00002 Support\s*\|\s*1:00/')
        // With amounts the same money as without groups.
        ->and(($grouped = lookReport(['columns' => ['user', 'package'], 'group' => 'project'], $all = ['project_id' => null, 'scope' => 'company', 'scope_id' => $this->company->id]))->content()['amounts'])->toEqual(lookReport(null, $all)->content()['amounts'])
        ->and(lookHtml($grouped))->toContain(number_format($grouped->content()['amounts']['EUR'] / 100, 2))
        // A report of one project has nothing to group there.
        ->and(lookReport(['group' => 'project'])->content())->not->toHaveKey('look');
});

it('reads and keeps the look of a customer over the API', function () {
    $admin = lookUser('admin', 'Ada Admin');
    $secret = fn (array $scopes): string => app(ApiTokens::class)->create($admin, 't', $scopes, 30)['secret'];
    [$read, $write] = [$secret(['service_reports:read']), $secret(['service_reports:write'])];
    app('auth')->forgetGuards();
    $url = "/api/v1/service-reports/looks/{$this->company->id}";
    $usual = ['columns' => ['user', 'package'], 'group' => null, 'order' => 'date', 'locale' => null];
    $this->withToken($read)->getJson($url)->assertOk()->assertExactJson([...$usual, 'kept' => false]);
    $this->withToken($read)->putJson($url, ['group' => 'package'])->assertForbidden();
    app('auth')->forgetGuards();
    $this->withToken($write)->putJson($url, ['columns' => ['package'], 'group' => 'package'])->assertOk()->assertExactJson(['columns' => ['package'], 'group' => 'package', 'order' => 'date', 'locale' => null, 'kept' => true]);
    $this->withToken($write)->putJson($url, ['columns' => ['package'], 'group' => 'user'])->assertJsonValidationErrors('group');
    $this->withToken($write)->postJson('/api/v1/service-reports', ['project_id' => $this->project->id, 'period_from' => '2026-05-01', 'period_to' => '2026-05-31', 'look' => ['order' => 'date_desc']])->assertCreated();
    expect(ServiceReport::query()->firstOrFail()->content()['look'])->toEqual([...$usual, 'order' => 'date_desc']);
});

it('says nothing about a customer in whose projects one may make no report', function () {
    $other = lookCompany('Other GmbH');
    $this->actingAs($this->controller);
    $lead = lookUser('employee', 'Lea Lead');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $lead->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_lead')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($lead);
    app()->forgetScopedInstances();
    app(RoleManager::class)->grant(Role::query()->where('key', 'employee')->firstOrFail(), ['core.api_tokens.manage']);
    app()->forgetScopedInstances();
    Sanctum::actingAs($lead->fresh(), ['service_reports:read', 'service_reports:write']);
    $this->getJson("/api/v1/service-reports/looks/{$this->company->id}")->assertOk();
    $this->getJson("/api/v1/service-reports/looks/{$other->id}")->assertNotFound();
    $this->putJson("/api/v1/service-reports/looks/{$other->id}", ['group' => 'package'])->assertNotFound();
});

it('starts the next version of a report with amounts in the language of the customer, so it can be invoiced', function () {
    $first = lookReport(['locale' => 'bs', 'order' => 'date_desc']);
    $this->post("/service-reports/{$first->id}/approve")->assertSessionHasNoErrors();
    $next = app(Reports::class)->newVersion($first->refresh(), $this->controller);
    expect($next->locale)->toBe('en')->and($next->content()['look'])->toEqual(['columns' => ['user', 'package'], 'group' => null, 'order' => 'date_desc', 'locale' => null]);
    // Without amounts nobody invoices it: it keeps its language.
    $plain = lookReport(['locale' => 'bs'], ['with_amounts' => false, 'scope' => 'user', 'scope_id' => $this->zora->id]);
    $this->post("/service-reports/{$plain->id}/approve")->assertSessionHasNoErrors();
    expect(app(Reports::class)->newVersion($plain->refresh(), $this->controller)->locale)->toBe('bs');
});

it('says that a report is about one person without naming them', function () {
    $report = lookReport(['columns' => ['package']], ['scope' => 'user', 'scope_id' => $this->emir->id]);
    expect(lookHtml($report))->toContain('Time of one person')->and(lookWord($report))->toContain('Time of one person');
});

it('shows job role and category in no file when they are not chosen', function () {
    $report = lookReport(['columns' => ['package']]);
    expect(json_encode(lookSheet($report)->toArray()).lookHtml($report).lookWord($report))->not->toContain('ob role')->not->toContain('ervice category');
    // As before without a look of its own.
    $usual = lookReport(null);
    expect(json_encode(lookSheet($usual)->toArray()))->toContain('Hours per job role')->and(lookHtml($usual))->toContain('Hours per job role');
});

it('goes back to the filtered list after a report is approved, and to the whole one after a new report (QA of 0.28, M2)', function () {
    $approve = fn (ServiceReport $report) => $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors();
    // Without a list before it, and from another page, the plain list.
    $approve(lookReport(null))->assertRedirect('/service-reports');
    $this->get('/dashboard')->assertOk();
    $approve(lookReport(null))->assertRedirect('/service-reports');
    $this->get($list = '/service-reports?month=last&status=draft')->assertOk();
    // A new report could be hidden by the filter.
    $report = lookReport(null);
    $approve($report)->assertRedirect($list);
    $this->post("/service-reports/{$report->id}/versions")->assertSessionHasNoErrors()->assertRedirect($list);
});
