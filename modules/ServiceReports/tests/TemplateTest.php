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
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Company;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\ProjectMember;
use Modules\Projects\Domain\WorkBreakdown;
use Modules\Rates\Domain\Rates;
use Modules\ServiceReports\Domain\ReportDoc;
use Modules\ServiceReports\Domain\ReportFiles;
use Modules\ServiceReports\Domain\ReportTemplate;
use Modules\ServiceReports\Domain\ServiceReport;
use Modules\Timesheets\Domain\Timesheets;

/*
 * S-1850: service reports as DOCX from a template of the company.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-06-05 09:00:00');
    $this->tenant->update(['base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    foreach (['rates', 'service_reports'] as $module) {
        app(TenantModules::class)->enable($module);
    }
    $this->admin = tplUser('admin', 'Ada Admin');
    [$this->first, $this->second] = [tplCompany('Muster GmbH'), tplCompany('Beispiel AG')];
    $this->project = tplProject('P-00001', 'Migration', $this->first);
    $this->emir = tplUser('employee', 'Emir Worker');
    ProjectMember::query()->create(['project_id' => $this->project->id, 'user_id' => $this->emir->id, 'project_role_id' => ProjectRole::query()->where('key', 'project_member')->firstOrFail()->id]);
    app(Permissions::class)->flush();
    app(RoleManager::class)->refreshUserType($this->emir);
    app()->forgetScopedInstances();
    app(Rates::class)->add('tenant', null, '91.00', 'EUR', '2026-01-01', $this->admin);
    $package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Alpha', 'billable' => true], null);
    foreach (['2026-05-04' => 'Setup', '2026-05-05' => 'Look at ${number} & <b>more</b>'] as $date => $text) {
        $entry = app(Timesheets::class)->book($this->emir, $package->id, $date, 80, $text);
        app(Timesheets::class)->submitBetween($this->emir, $date, $date);
        app(Timesheets::class)->approve($this->admin, [(string) $entry?->id]);
    }
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function tplUser(string $role, string $name): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en', 'name' => $name]);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function tplCompany(string $name, string $locale = 'en'): Company
{
    return Company::query()->create(['number' => 'C-'.strtoupper(bin2hex(random_bytes(3))), 'name' => $name, 'kind' => 'customer', 'status' => 'active', 'document_locale' => $locale, 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf']);
}

function tplProject(string $number, string $name, Company $company): Project
{
    return Project::query()->create(['number' => $number, 'name' => $name, 'company_id' => $company->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
}

/** A paragraph; each text is a run of its own, as an editor cuts them. */
function tplP(string ...$texts): string
{
    return '<w:p>'.implode('', array_map(fn (string $t): string => '<w:r><w:t xml:space="preserve">'.htmlspecialchars($t, ENT_XML1).'</w:t></w:r>', $texts)).'</w:p>';
}

/** All that a template has to have. */
function tplBody(string $more = ''): string
{
    return tplP('Ours: ', '${number}').tplP('${customer}').tplP('${project}').tplP('${period}').$more.tplP('${rows}').tplP('${sums}');
}

/** @param array<string, string|null> $parts name of a part => its content, or null for none */
function tplFile(string $body, array $parts = [], string $attributes = ''): string
{
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $types = '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>';
    foreach (array_keys($parts) as $part) {
        $types .= preg_match('~^word/(header|footer|comments|settings|styles|people)\d*\.xml$~', $part, $kind) === 1 ? "<Override PartName=\"/{$part}\" ContentType=\"application/vnd.openxmlformats-officedocument.wordprocessingml.{$kind[1]}+xml\"/>" : '';
    }
    $types .= '</Types>';
    // The document refers to its header, styles and so on, as in every file an office program writes.
    $refers = $named = '';
    foreach (preg_grep('~^word/(header|footer|comments|settings|styles|people)\d*\.xml$~', array_keys(array_diff_key($parts, ['word/document.xml' => 1]))) ?: [] as $i => $part) {
        $refers .= '<Relationship Id="rId'.($i + 1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.preg_replace('/\d*\.xml$/', '', basename($part)).'" Target="'.basename($part).'"/>';
        $named .= preg_match('~/(header|footer)\d*\.xml$~', $part, $kind) === 1 && ! isset($parts['word/_rels/document.xml.rels']) ? "<w:{$kind[1]}Reference w:type=\"default\" r:id=\"rId".($i + 1).'"/>' : '';
    }
    $parts += $refers === '' ? [] : ['word/_rels/document.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$refers.'</Relationships>'];
    $all = array_filter([
        '[Content_Types].xml' => $types,
        '_rels/.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
        'docProps/core.xml' => '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:creator>Inside Person</dc:creator></cp:coreProperties>',
        'word/document.xml' => "<w:document {$w}><w:body>{$body}".($named === '' ? '<w:sectPr/>' : "<w:sectPr>{$named}</w:sectPr>").'</w:body></w:document>',
        ...$parts,
    ], is_string(...));
    $path = (string) tempnam(sys_get_temp_dir(), 'tpl');
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::OVERWRITE);
    foreach ($all as $name => $xml) {
        $zip->addFromString($name, str_starts_with($xml, '<') ? '<?xml version="1.0" encoding="UTF-8"?>'.$xml : $xml);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** @param array<string, mixed> $more */
function tplSave(string $bytes, array $more = [], string $name = 'ours.docx'): TestResponse
{
    app()->forgetScopedInstances();

    return test()->post('/service-reports/templates', ['file' => UploadedFile::fake()->createWithContent($name, $bytes), ...$more]);
}

/** @param array<string, mixed> $more */
function tplReport(array $more = []): ServiceReport
{
    app()->forgetScopedInstances();
    test()->post('/service-reports', ['project_id' => test()->project->id, 'period_from' => '2026-05-01', 'period_to' => '2026-05-31', 'with_amounts' => true, ...$more])->assertSessionHasNoErrors();
    app(TenantContext::class)->set(Tenant::query()->firstOrFail());

    return ServiceReport::query()->orderByDesc('number')->orderByDesc('version')->firstOrFail();
}

/** @return array<string, string> the parts of a DOCX file */
function tplParts(string $bytes): array
{
    $path = (string) tempnam(sys_get_temp_dir(), 'tpl');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $parts = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $parts[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($path);

    return $parts;
}

/** The words of a DOCX file, a line for each paragraph and cell. */
function tplText(string $bytes, string $part = 'word/document.xml'): string
{
    $xml = tplParts($bytes)[$part];
    expect(simplexml_load_string($xml))->not->toBeFalse();

    return html_entity_decode(strip_tags(str_replace('</w:p>', "\n", $xml)), ENT_XML1 | ENT_QUOTES);
}

function tplDocx(ServiceReport $report): string
{
    return app(ReportFiles::class)->render($report, 'docx');
}

it('gives a template that works in the language of the reader, with the list of the placeholders', function () {
    $page = $this->get('/service-reports/templates')->assertOk();
    expect($page->inertiaProps('templates'))->toBe([])->and($page->inertiaProps('placeholders.0'))->toMatchArray(['name' => '${number}', 'required' => true])
        ->and(array_column($page->inertiaProps('companies'), 'text'))->toBe(['Muster GmbH']);
    foreach (array_column($page->inertiaProps('languages'), 'value') as $locale) {
        $starter = (string) $this->get("/service-reports/templates/starter/{$locale}")->assertOk()->assertHeader('Content-Disposition', "attachment; filename=\"template-{$locale}.docx\"")->getContent();
        tplSave($starter, ['locale' => $locale])->assertSessionHasNoErrors()->assertRedirect('/service-reports/templates');
    }
    $this->get('/service-reports/templates/starter/xy')->assertNotFound();
    // Filled, it says what the document of the program says.
    $report = tplReport();
    $lines = fn (string $bytes): array => array_values(array_filter(array_map(trim(...), explode("\n", tplText($bytes)))));
    expect($lines(tplDocx($report)))->toBe($lines(app(ReportDoc::class)->own($report)));
});

it('fills a template with the rows, groups and sums of the program, wherever an editor cut a placeholder (S-1850)', function () {
    $header = '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.tplP('Report $', '{num', 'ber} of ${seller}').'</w:hdr>';
    tplSave(tplFile(tplP('For ${cus', 'tomer}, ', '${hours} h, ${amount}').tplBody(tplP('Own words')).tplP('${signature}'), ['word/header1.xml' => $header]))->assertSessionHasNoErrors();
    $report = tplReport(['look' => ['columns' => ['user', 'package'], 'group' => 'package', 'order' => 'date']]);
    $docx = tplDocx($report);
    $text = tplText($docx);
    expect($text)->toContain(', 2:40 h, Total amount, net: ');
    $money = number_format($report->content()['amounts']['EUR'] / 100, 2);
    expect($text)->toContain('For Muster GmbH, 2:40 h, ')->toContain('Own words')->toContain('Migration')->toContain($money)->toContain('Setup')
        // A text of the report that looks like a placeholder or like markup stays a text.
        ->toContain('Look at ${number} & <b>more</b>')
        ->and(tplText($docx, 'word/header1.xml'))->toContain($report->number.' of ')
        ->and(substr_count($text, '${'))->toBe(1);
    // The tables are the very ones of the own document.
    $tables = function (string $bytes): array {
        preg_match_all('~<w:tbl>.*?</w:tbl>~s', tplParts($bytes)['word/document.xml'], $all);

        return preg_replace('~>\s+<~', '><', $all[0]);
    };
    expect($tables($docx))->toBe($tables(app(ReportDoc::class)->own($report)))->not->toBe([]);
    // Who made the template is not for the customer.
    expect(tplParts($docx)['docProps/core.xml'])->not->toContain('Inside Person');
});

it('takes the nearest template: customer and language, customer, language, company', function () {
    $second = tplProject('P-00002', 'Support', $this->second);
    foreach (['Everybody' => [], 'English' => ['locale' => 'en'], 'Muster' => ['company_id' => strtoupper($this->first->id)], 'Muster English' => ['company_id' => $this->first->id, 'locale' => 'en']] as $says => $for) {
        tplSave(tplFile(tplBody(tplP("Form: {$says}"))), $for)->assertSessionHasNoErrors();
    }
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport();
    $form = function (ServiceReport $of, ?string $locale = null): string {
        app()->forgetScopedInstances();
        $of->locale = $locale ?? $of->locale;
        preg_match('/Form: (.*)/', tplText(tplDocx($of)), $found);

        return $found[1] ?? 'program';
    };
    expect($form($report))->toBe('Muster English')->and($form($report, 'bs'))->toBe('Muster');
    // The customer of the project of now counts as in the head of the report.
    $drop = fn (string $place) => $this->delete('/service-reports/templates/'.ReportTemplate::query()->where('place', $place)->sole()->id)->assertSessionHasNoErrors()->assertRedirect('/service-reports/templates');
    $drop("{$this->first->id}:en");
    expect($form($report, 'en'))->toBe('Muster');
    $drop("{$this->first->id}:-");
    expect($form($report, 'en'))->toBe('English')->and($form($report, 'bs'))->toBe('Everybody');
    $drop('-:en');
    $drop('-:-');
    expect($form($report, 'en'))->toBe('program')->and(StoredFile::query()->where('context', 'report_templates')->count())->toBe(0);
    expect($second->company_id)->toBe($this->second->id);
});

it('replaces the template for the same customer and language, and writes both down', function () {
    tplSave(tplFile(tplBody(tplP('Old'))))->assertSessionHasNoErrors();
    $old = StoredFile::query()->where('context', 'report_templates')->sole();
    tplSave(tplFile(tplBody(tplP('New'))))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $template = ReportTemplate::query()->with('file')->sole();
    $entries = AuditEntry::query()->where('action', 'service_reports.template_saved')->orderBy('seq')->get();
    expect($entries)->toHaveCount(2)->and($entries[1]->contextData())->toEqual(['company_id' => null, 'locale' => null, 'sha256' => $template->file->sha256, 'replaces' => $old->sha256])
        ->and(Storage::disk($old->disk)->exists($old->storage_key))->toBeFalse()->and(tplText(tplDocx(tplReport())))->toContain('New')->not->toContain('Old');
});

it('keeps the files of an approved report when the template changes or goes', function () {
    tplSave(tplFile(tplBody(tplP('First form'))))->assertSessionHasNoErrors();
    $report = tplReport();
    $this->post("/service-reports/{$report->id}/approve")->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $bytes = fn (): string => app(ReportFiles::class)->bytes($report->refresh(), 'docx', $this->admin);
    $approved = $bytes();
    expect(tplText($approved))->toContain('First form');
    tplSave(tplFile(tplBody(tplP('Second form'))))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($bytes())->toBe($approved);
    $this->delete('/service-reports/templates/'.ReportTemplate::query()->sole()->id)->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect($bytes())->toBe($approved);
});

it('changes nothing about the PDF, and never the report on a person', function () {
    $project = tplReport();
    // What the page of the PDF is made of, down to its look and logo.
    $page = function () use ($project): string {
        $data = [];
        View::composer('service_reports::report', function ($view) use (&$data): void {
            $data = $view->getData();
        });
        expect(app(ReportFiles::class)->render($project, 'pdf'))->toStartWith('%PDF');

        return view('service_reports::report', $data)->render();
    };
    [$pdf, $docx] = [$page(), tplText(tplDocx($project))];
    expect($pdf)->toContain('Muster GmbH');
    tplSave(tplFile(tplBody(tplP('Our form'))))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    expect(tplText(tplDocx($project)))->not->toBe($docx)->toContain('Our form')->and($page())->toBe($pdf);
    $report = tplReport(['project_id' => null, 'scope' => 'person', 'scope_id' => $this->emir->id, 'with_amounts' => false]);
    expect(tplText(tplDocx($report)))->not->toContain('Our form');
});

it('shows a sample with invented data and keeps nothing of it', function () {
    tplSave(tplFile(tplBody(tplP('Our form'))), ['company_id' => $this->first->id])->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $id = ReportTemplate::query()->sole()->id;
    $row = $this->get('/service-reports/templates')->assertOk()->inertiaProps('templates.0');
    expect($row)->toMatchArray(['id' => $id, 'company' => 'Muster GmbH', 'locale' => null, 'name' => 'ours.docx', 'usable' => true]);
    $text = tplText((string) $this->get("/service-reports/templates/{$id}/sample")->assertOk()->getContent());
    expect($text)->toContain('Our form')->toContain('SR-0000-0000')->not->toContain('Muster GmbH')->not->toContain('service_reports:')
        ->and(ServiceReport::query()->count())->toBe(0);
});

it('names what a template lacks, what the program does not know and what needs a line of its own', function (string $body, string $why, string $names, array $parts = []) {
    tplSave(tplFile($body, $parts))->assertSessionHasErrors(['file' => __("service_reports:template.{$why}", ['names' => $names], 'en')]);
    app(TenantContext::class)->set($this->tenant);
    expect(ReportTemplate::query()->count())->toBe(0)->and(StoredFile::query()->where('context', 'report_templates')->count())->toBe(0);
})->with([
    'unknown' => [fn () => tplBody(tplP('${nummer} and ${Customer}')), 'unknown', '${nummer}, ${Customer}'],
    'missing' => [fn () => tplP('${number}').tplP('${customer}').tplP('${project}').tplP('${period}').tplP('${rows}'), 'missing', '${sums}'],
    'inside a line' => [fn () => tplBody(tplP('Sign here: ${signature}')), 'not_alone', '${signature}'],
    // A placeholder nobody sees says nothing to the customer.
    'only in the header' => [fn () => str_replace('${number}', 'x', tplBody()), 'missing', '${number}', ['word/header1.xml' => '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.'<w:p><w:r><w:t>${number}</w:t></w:r></w:p></w:hdr>']],
    'rows twice' => [fn () => tplBody(tplP('${rows}')), 'twice', '${rows}'],
    'twice, once inside a line' => [fn () => tplBody(tplP('see ${rows}')), 'not_alone', '${rows}'],
    'a number no program shows' => [fn () => str_replace(tplP('Ours: ', '${number}'), '<x:gone xmlns:x="urn:x">'.tplP('${number}').'</x:gone>', tplBody()), 'missing', '${number}'],
    'a number for a program nobody has' => [fn () => str_replace(tplP('Ours: ', '${number}'), '<mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:u="urn:u"><mc:Choice Requires="u">'.tplP('${number}').'</mc:Choice><mc:Fallback/></mc:AlternateContent>', tplBody()), 'missing', '${number}'],
    'a number in no run' => [fn () => str_replace(tplP('Ours: ', '${number}'), '<w:p><w:t>${number}</w:t></w:p>', tplBody()), 'missing', '${number}'],
    'a number in a made-up drawing' => [fn () => str_replace(tplP('Ours: ', '${number}'), '<w:p><w:r><x:a xmlns:x="urn:schemas-microsoft-com:made-up"><w:txbxContent>'.tplP('${number}').'</w:txbxContent></x:a></w:r></w:p>', tplBody()), 'missing', '${number}'],
    'a number in the second of two branches' => [fn () => str_replace(tplP('Ours: ', '${number}'), '<mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"><mc:Choice/><mc:Fallback>'.tplP('${number}').'</mc:Fallback></mc:AlternateContent>', tplBody()), 'missing', '${number}'],
]);

it('refuses a file that could run, load or tell something', function (Closure $file, string $why, string $what = '') {
    tplSave($file())->assertSessionHasErrors(['file' => __("service_reports:template.refused_{$why}", ['what' => $what], 'en')]);
    app(TenantContext::class)->set($this->tenant);
    expect(StoredFile::query()->where('context', 'report_templates')->count())->toBe(0);
})->with(function () {
    $rels = fn (string $relation): string => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relation.'</Relationships>';
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $field = fn (string ...$pieces): string => '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r>'.implode('', array_map(fn (string $p): string => "<w:r><w:instrText>{$p}</w:instrText></w:r>", $pieces)).'<w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>';

    $begin = '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r>';
    $end = '<w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>';
    $load = ' INCLUDEPICTURE "https://else.example/p.png" \\d ';

    return [
        'macros' => [fn (): string => tplFile(tplBody(), ['word/vbaProject.bin' => 'x']), 'macros'],
        'a type with macros' => [fn (): string => tplFile(tplBody(), ['[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/></Types>']), 'macros'],
        'an embedded file' => [fn (): string => tplFile(tplBody(), ['word/embeddings/oleObject1.bin' => 'x']), 'macros'],
        'a page to load' => [fn (): string => tplFile(tplBody(), ['word/part.html' => 'x']), 'macros'],
        'a picture from elsewhere' => [fn (): string => tplFile(tplBody(), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/image\" Target=\"https://else.example/a.png\" TargetMode=\"External\"/>")]), 'links', 'https://else.example/a.png'],
        'a document template of another part' => [fn (): string => tplFile(tplBody(), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/attachedTemplate\" Target=\"file:///c:/x.dotm\" TargetMode=\"External\"/>")]), 'links', 'file:///c:/x.dotm'],
        'a picture from the document template' => [fn (): string => tplFile(tplBody(), ['word/settings.xml' => '<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><w:pict r:id="t1"/></w:settings>', 'word/_rels/settings.xml.rels' => $rels("<Relationship Id=\"t1\" Type=\"{$type}/attachedTemplate\" Target=\"file:///c:/x.dotm\" TargetMode=\"External\"/>")]), 'links', 't1'],
        'text among the words of a field, but in no run' => [fn (): string => tplFile(tplBody($begin.'<w:t>'.$load.'</w:t><w:r><w:instrText> DATE </w:instrText></w:r>'.$end)), 'links', 'INCLUDEPICTURE "https://else.example/p.p'],
        'thousands of fields over several parts' => [fn (): string => tplFile(tplBody(), array_fill_keys(['word/styles.xml', 'word/numbering.xml'], '<w:p xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.str_repeat('<w:fldSimple w:instr="PAGE"/>', 2_600).'</w:p>')), 'file'],
        'a link to a file' => [fn (): string => tplFile(tplBody(), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/hyperlink\" Target=\"file://else/share\" TargetMode=\"External\"/>")]), 'links', 'file://else/share'],
        'a field that loads' => [fn (): string => tplFile(tplBody($field(' INCLUDE', 'TEXT "c:\\x.txt" '))), 'links', 'INCLUDETEXT "c:\x.txt"'],
        'a field that starts a program' => [fn (): string => tplFile(tplBody('<w:p><w:fldSimple w:instr=" DDEAUTO cmd "/></w:p>')), 'links', 'DDEAUTO cmd'],
        'a comment' => [fn (): string => tplFile(tplBody(), ['word/comments.xml' => '<w:comments xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:comment w:id="0" w:author="A"/></w:comments>']), 'comments'],
        'a tracked change' => [fn (): string => tplFile(tplBody('<w:p><w:del w:id="1" w:author="A"><w:r><w:delText>30 percent off</w:delText></w:r></w:del></w:p>')), 'comments'],
        'an entity' => [fn (): string => tplFile(tplBody(), ['word/document.xml' => '<!DOCTYPE a [<!ENTITY b "c">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>']), 'file'],
        'too much unpacked' => [fn (): string => tplFile(tplBody(), ['word/media/image1.png' => str_repeat("\0", 21_000_000)]), 'file'],
        'too much text' => [fn (): string => tplFile(tplBody(), ['word/styles.xml' => '<a>'.str_repeat(' ', 4_100_000).'</a>']), 'file'],
        // Known only by the exact name, type and relation: everything else is refused, whatever it holds (security review of S-1850).
        'a header elsewhere' => [fn (): string => tplFile(tplBody(), ['x/header1.xml' => "<w:hdr {$w}>".$field('DDEAUTO cmd').'</w:hdr>']), 'part', 'x/header1.xml'],
        'a header with capital letters' => [fn (): string => tplFile(tplBody(), ['Word/header1.xml' => "<w:hdr {$w}/>"]), 'part', 'Word/header1.xml'],
        'a header that is none by its name' => [fn (): string => tplFile(tplBody(), ['word/header1.dat' => "<w:hdr {$w}/>"]), 'part', 'word/header1.dat'],
        'relations with capital letters' => [fn (): string => tplFile(tplBody(), ['word/_rels/settings.xml.RELS' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/attachedTemplate\" Target=\"x.dotm\" TargetMode=\"External\"/>")]), 'part', 'word/_rels/settings.xml.RELS'],
        'another document than the one looked at' => [fn (): string => tplFile(tplBody(), ['word/real.xml' => "<w:document {$w}/>", '_rels/.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/officeDocument\" Target=\"word/real.xml\"/>")]), 'file'],
        'two documents' => [fn (): string => tplFile(tplBody(), ['_rels/.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/officeDocument\" Target=\"word/document.xml\"/><Relationship Id=\"r2\" Type=\"{$type}/officeDocument\" Target=\"word/document.xml\"/>")]), 'file'],
        'an add-in' => [fn (): string => tplFile(tplBody(), ['_rels/.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/officeDocument\" Target=\"word/document.xml\"/><Relationship Id=\"r2\" Type=\"http://schemas.microsoft.com/office/2011/relationships/webextensiontaskpanes\" Target=\"word/webextensions/taskpanes.xml\"/>")]), 'links', 'word/webextensions/taskpanes.xml'],
        'a picture that can load' => [fn (): string => tplFile(tplBody(), ['word/media/image1.svg' => '<svg/>']), 'part', 'word/media/image1.svg'],
        'a serial letter' => [fn (): string => tplFile(tplBody(), ['word/settings.xml' => "<w:settings {$w}><w:mailMerge><w:connectString w:val=\"x\"/></w:mailMerge></w:settings>"]), 'links', 'mailMerge'],
        'a link in a field to a program' => [fn (): string => tplFile(tplBody($field(' HYPERLINK "\\\\evil\\share\\a.exe" '))), 'links', 'HYPERLINK "\\\\evil\\share\\a.exe"'],
        'a field behind a hard space' => [fn (): string => tplFile(tplBody($field("\u{A0}DDEAUTO cmd"))), 'links', "\u{A0}DDEAUTO cmd"],
        'a field named by another field' => [fn (): string => tplFile(tplBody('<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> REF a </w:instrText></w:r><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> REF b </w:instrText></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>')), 'links', 'REF a'],
        'a picture behind a link' => [fn (): string => tplFile(tplBody('<w:p><w:r><a:blip xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" r:link="r1"/></w:r></w:p>'), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/hyperlink\" Target=\"https://else.example/a.png\" TargetMode=\"External\"/>")]), 'links', 'r1'],
        'a picture that takes a link as its own' => [fn (): string => tplFile(tplBody('<w:p><w:r><a:blip xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" r:embed="r1"/></w:r></w:p>'), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/hyperlink\" Target=\"https://else.example/a.png\" TargetMode=\"External\"/>")]), 'links', 'r1'],
        'a picture that takes a link of a part in other letters' => [fn (): string => tplFile(tplBody('<w:p><w:r><a:blip xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" r:embed="r1"/></w:r></w:p>'), ['word/_rels/Document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/hyperlink\" Target=\"https://else.example/a.png\" TargetMode=\"External\"/>")]), 'links', 'r1'],
        'a changed look with a name' => [fn (): string => tplFile(tplBody('<w:p><w:r><w:rPr><w:rPrChange w:id="1" w:author="Inside Person"/></w:rPr></w:r></w:p>')), 'comments'],
        'another alphabet' => [fn (): string => tplFile(tplBody(), ['word/document.xml' => (string) mb_convert_encoding('<?xml version="1.0" encoding="UTF-16LE"?><w:document '.$w.'/>', 'UTF-16LE', 'UTF-8')]), 'file'],
        'a foreign short name' => [fn (): string => tplFile('', ['word/document.xml' => '<x:document xmlns:x="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:w="urn:none"><x:body>'.str_replace('w:', 'x:', tplBody()).'</x:body></x:document>']), 'file'],
        'thousands of attributes' => [fn (): string => tplFile(tplBody(), ['word/styles.xml' => '<a'.implode('', array_map(fn (int $i): string => " a{$i}=\"\"", range(1, 40_000))).'/>']), 'file'],
        'text in thousands of pieces' => [fn (): string => tplFile(tplBody(tplP(...array_fill(0, 21_000, 'a')))), 'file'],
        'a broken part' => [fn (): string => tplFile(tplBody(), ['word/styles.xml' => '<a>']), 'file'],
        // An office program leaves out what it does not know, and reads one of two branches: it would see another field than the check (security review of 0.29).
        'words of a field in a foreign element' => [fn (): string => tplFile(tplBody($begin.'<w:r><x:instrText xmlns:x="urn:x"> DATE </x:instrText></w:r><w:r><w:instrText>'.$load.'</w:instrText></w:r>'.$end)), 'links', 'DATE'],
        'words of a field in a foreign wrapper' => [fn (): string => tplFile(tplBody($begin.'<x:gone xmlns:x="urn:x"><w:r><w:instrText> DATE </w:instrText></w:r></x:gone><w:r><w:instrText>'.$load.'</w:instrText></w:r>'.$end)), 'links', 'DATE'],
        'a foreign element among the words of a field' => [fn (): string => tplFile(tplBody($begin.'<w:r><w:instrText><x:a xmlns:x="urn:x"> DATE </x:a>'.$load.'</w:instrText></w:r>'.$end)), 'links', 'DATE  INCLUDEPICTURE "https://else.examp'],
        'words of a field in two branches' => [fn (): string => tplFile(tplBody($begin.'<mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"><mc:Choice><w:r><w:instrText> DATE </w:instrText></w:r></mc:Choice><mc:Fallback><w:r><w:instrText>'.$load.'</w:instrText></w:r></mc:Fallback></mc:AlternateContent>'.$end)), 'links', 'DATE'],
        'deleted words of a field' => [fn (): string => tplFile(tplBody($begin.'<w:r><w:delInstrText> DATE </w:delInstrText></w:r><w:r><w:instrText>'.$load.'</w:instrText></w:r>'.$end)), 'comments'],
        'words of a field where no text stands' => [fn (): string => tplFile(tplBody($begin.'<w:r><w:rPr><w:instrText> DATE </w:instrText></w:rPr><w:instrText>'.$load.'</w:instrText></w:r>'.$end)), 'links', 'DATE'],
        'plain text among the words of a field' => [fn (): string => tplFile(tplBody($begin.'<w:r><w:t>'.$load.'</w:t></w:r><w:r><w:instrText> DATE </w:instrText></w:r>'.$end)), 'links', 'INCLUDEPICTURE "https://else.example/p.p'],
        'plain text before the words of a field' => [fn (): string => tplFile(tplBody($begin.'<w:r><w:noBreakHyphen/><w:instrText> DATE </w:instrText></w:r>'.$end)), 'links', 'noBreakHyphen'],
        'words of a field in a note where none can stand' => [fn (): string => tplFile(tplBody($begin.'<w:footnote><w:r><w:instrText> DATE </w:instrText></w:r></w:footnote><w:r><w:instrText>'.$load.'</w:instrText></w:r>'.$end)), 'links', 'DATE'],
        'words of a field in a run in a run' => [fn (): string => tplFile(tplBody($begin.'<w:r><w:r><w:instrText> DATE </w:instrText></w:r></w:r>'.$end)), 'links', 'DATE'],
        'words of a field in another element than its beginning' => [fn (): string => tplFile(tplBody($begin.'<w:smartTag><w:r><w:instrText> DATE </w:instrText></w:r></w:smartTag>'.$end)), 'links', 'DATE'],
        'thousands of fields' => [fn (): string => tplFile(tplBody('<w:p>'.str_repeat('<w:fldSimple w:instr="PAGE"/>', 5_100).'</w:p>')), 'file'],
        'a computer in the network' => [fn (): string => tplFile(tplBody(), ['word/styles.xml' => '<styles/>', 'word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/styles\" Target=\"//word/styles.xml\"/>")]), 'links', '//word/styles.xml'],
        'a hidden text box' => [fn (): string => tplFile(tplBody('<w:p><w:r><w:rPr><w:vanish/></w:rPr><w:pict><v:shape xmlns:v="urn:schemas-microsoft-com:vml"><v:textbox><w:txbxContent>'.tplP('30 percent off').'</w:txbxContent></v:textbox></v:shape></w:pict></w:r></w:p>')), 'hidden', '30 percent off'],
        'a hidden row' => [fn (): string => tplFile(tplBody('<w:tbl><w:tr><w:trPr><w:hidden/></w:trPr><w:tc>'.tplP('30 percent off').'</w:tc></w:tr></w:tbl>')), 'hidden', '30 percent off'],
        'a picture of the file that is not in it' => [fn (): string => tplFile(tplBody(), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/image\" Target=\"https://else.example/a.png\"/>")]), 'links', 'https://else.example/a.png'],
        'a picture on another computer' => [fn (): string => tplFile(tplBody(), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/image\" Target=\"file://else.example/a.png\" TargetMode=\"Internal\"/>")]), 'links', 'file://else.example/a.png'],
        'an old picture behind a link' => [fn (): string => tplFile(tplBody('<w:p><w:r><w:pict><v:imagedata xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office" o:relid="r1"/></w:pict></w:r></w:p>'), ['word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/hyperlink\" Target=\"https://else.example/a.png\" TargetMode=\"External\"/>")]), 'links', 'r1'],
        'a filling from elsewhere' => [fn (): string => tplFile(tplBody('<w:p><w:r><w:pict><v:fill xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office" o:althref="https://else.example/a.png"/></w:pict></w:r></w:p>')), 'links', 'https://else.example/a.png'],
        'thousands of links' => [fn (): string => tplFile(tplBody(), ['word/_rels/document.xml.rels' => $rels(implode('', array_map(fn (int $i): string => "<Relationship Id=\"r{$i}\" Type=\"{$type}/hyperlink\" Target=\"https://e.example\" TargetMode=\"External\"/>", range(1, 1_100))))]), 'file'],
        'a hidden placeholder' => [fn (): string => tplFile(str_replace('<w:r><w:t xml:space="preserve">${customer}', '<w:r><w:rPr><w:vanish/></w:rPr><w:t xml:space="preserve">${customer}', tplBody())), 'hidden', '${customer}'],
        'words hidden by a style' => [fn (): string => tplFile(tplBody('<w:p><w:r><w:rPr><w:rStyle w:val="Note"/></w:rPr><w:t>30 percent off</w:t></w:r></w:p>'), ['word/styles.xml' => "<w:styles {$w}><w:style w:type=\"character\" w:styleId=\"Base\"><w:rPr><w:vanish/></w:rPr></w:style><w:style w:type=\"character\" w:styleId=\"Note\"><w:basedOn w:val=\"Base\"/></w:style></w:styles>"]), 'hidden', '30 percent off'],
        'a paragraph hidden by its style, in a header' => [fn (): string => tplFile(tplBody(), ['word/styles.xml' => "<w:styles {$w}><w:style w:type=\"paragraph\" w:styleId=\"Old\"><w:rPr><w:vanish/></w:rPr></w:style></w:styles>", 'word/header1.xml' => "<w:hdr {$w}><w:p><w:pPr><w:pStyle w:val=\"Old\"/></w:pPr><w:r><w:t>Old Customer</w:t></w:r></w:p></w:hdr>"]), 'hidden', 'Old Customer'],
        'hidden words in a footnote' => [fn (): string => tplNotes('<w:p><w:r><w:rPr><w:vanish/></w:rPr><w:t>30 percent off</w:t></w:r></w:p>'), 'hidden', '30 percent off'],
        'a header for the first page that is switched off' => [fn (): string => tplHeaders(['first' => 'Old Customer']), 'header', 'Old Customer'],
        'a header for even pages that is switched off' => [fn (): string => tplHeaders(['even' => 'Old Customer'], '<w:titlePg/>'), 'header', 'Old Customer'],
        'hidden words' => [fn (): string => tplFile(tplBody('<w:p><w:r><w:rPr><w:vanish/></w:rPr><w:t>30 percent off</w:t></w:r></w:p>')), 'hidden', '30 percent off'],
        'building blocks under another name' => [fn (): string => tplFile(tplBody(), ['word/blocks.xml' => '<w:glossaryDocument '.$w.'/>', '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/word/blocks.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.glossary+xml"/></Types>']), 'part', 'word/blocks.xml'],
        'the author in a second place' => [fn (): string => tplFile(tplBody(), ['word/core.xml' => '<core><creator>Inside Person</creator></core>', '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/><Override PartName="/word/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/></Types>']), 'part', 'word/core.xml'],
        // Of the general type nothing tells what a part is but the relation that names it: only the usual part is one that is written anew or left out.
        'the author in a second place, named by its relation alone (retest of 0.29, S2)' => [fn (): string => tplFile(tplBody(), ['word/core.xml' => '<core><creator>Inside Person</creator></core>', '_rels/.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/officeDocument\" Target=\"word/document.xml\"/><Relationship Id=\"r2\" Type=\"http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties\" Target=\"word/core.xml\"/>")]), 'part', 'word/core.xml'],
        'the program in a second place, named by its relation alone (retest of 0.29, S2)' => [fn (): string => tplFile(tplBody(), ['word/app.xml' => '<Properties><Company>Inside Person</Company></Properties>', '_rels/.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/officeDocument\" Target=\"word/document.xml\"/><Relationship Id=\"r2\" Type=\"{$type}/extended-properties\" Target=\"/word/app.xml\"/>")]), 'part', '/word/app.xml'],
        'notes in a second place, named by their relation alone (retest of 0.29, S2)' => [fn (): string => tplFile(tplBody(), ['word/notes.xml' => '<a>Inside Person</a>', 'word/_rels/document.xml.rels' => $rels("<Relationship Id=\"r1\" Type=\"{$type}/comments\" Target=\"notes.xml\"/>")]), 'part', 'notes.xml'],
    ];
});

it('takes links to pages, contents and page numbers as they are', function () {
    $rels = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://seller.example" TargetMode="External"/></Relationships>';
    $body = '<w:p><w:fldSimple w:instr=" PAGE "/></w:p><w:p><w:r><w:instrText> HYPERLINK "https://seller.example/link" </w:instrText></w:r></w:p>';
    tplSave(tplFile(tplBody($body), ['word/_rels/document.xml.rels' => $rels]))->assertSessionHasNoErrors();
});

it('takes no other kind of file, and none that is too large', function () {
    tplSave('plain text', name: 'ours.docx')->assertSessionHasErrors('file');
    tplSave(tplFile(tplBody()), name: 'ours.docm')->assertSessionHasErrors('file');
    tplSave(tplFile(tplBody(), ['word/media/image1.png' => random_bytes(5_300_000)]))->assertSessionHasErrors('file');
    expect(ReportTemplate::query()->count())->toBe(0);
});

it('fills a template from right to left', function () {
    $this->tenant->update(['default_locale' => 'en']);
    tplSave(tplFile(tplBody()))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport();
    $report->locale = 'xx-rtl';
    app()->forgetScopedInstances();
    $xml = tplParts(tplDocx($report))['word/document.xml'];
    // The number stays together between words read from the right, and the tables start there.
    expect($xml)->toContain("\u{200E}{$report->number}\u{200E}")->toContain('w:bidiVisual')
        ->and(tplParts(app(ReportDoc::class)->starter('xx-rtl'))['word/document.xml'])->toContain('<w:bidi');
});

it('stops the DOCX of a report whose template was locked or changed, and says so', function (Closure $harm) {
    tplSave(tplFile(tplBody()))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport();
    $harm(StoredFile::query()->where('context', 'report_templates')->sole());
    app()->forgetScopedInstances();
    expect(fn () => tplDocx($report))->toThrow(ValidationException::class, __('service_reports:template.unusable', [], 'en'));
    app(ReportFiles::class)->render($report, 'csv');
    $this->get('/service-reports/templates/'.ReportTemplate::query()->sole()->id.'/sample')->assertRedirect()->assertSessionHasErrors('report');
})->with([
    'infected' => [fn (StoredFile $f) => $f->forceFill(['scan_status' => 'infected'])->save()],
    'changed' => [fn (StoredFile $f) => Storage::disk($f->disk)->put($f->storage_key, 'x')],
    'gone' => [fn (StoredFile $f) => Storage::disk($f->disk)->delete($f->storage_key)],
]);

it('is only for who sets up the company, and names no customer one does not see', function () {
    tplSave(tplFile(tplBody()), ['company_id' => $this->first->id])->assertSessionHasNoErrors();
    // A customer without a project of the person is not there.
    tplSave(tplFile(tplBody()), ['company_id' => $this->second->id])->assertSessionHasErrors('company_id');
    tplSave(tplFile(tplBody()), ['locale' => 'tlh'])->assertSessionHasErrors('locale');
    app(TenantContext::class)->set($this->tenant);
    $id = ReportTemplate::query()->sole()->id;
    expect($this->get('/service-reports')->assertOk()->inertiaProps('templatesUrl'))->toBe('/service-reports/templates');
    $controller = tplUser('controller', 'Lena Lead');
    $this->actingAs($controller);
    expect($this->get('/service-reports')->assertOk()->inertiaProps('templatesUrl'))->toBeNull();
    foreach ([['get', ''], ['get', "/{$id}/sample"], ['get', '/starter/en'], ['post', ''], ['delete', "/{$id}"]] as [$method, $path]) {
        app()->forgetScopedInstances();
        $this->{$method}("/service-reports/templates{$path}")->assertForbidden();
    }
    // The password was entered too long ago.
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => 0]);
    $this->answersConfirmations = false;
    $this->get('/service-reports/templates')->assertRedirect();
});

it('does the same over the API', function () {
    $token = fn (array $scopes): string => app(ApiTokens::class)->create($this->admin, 't', $scopes, 30)['secret'];
    [$read, $all] = [$token(['service_reports:read']), $token(['service_reports:read', 'core:admin'])];
    app('auth')->forgetGuards();
    $to = '/api/v1/service-reports/templates';
    $file = fn (): UploadedFile => UploadedFile::fake()->createWithContent('ours.docx', tplFile(tplBody(tplP('Our form'))));
    $this->withToken($read)->post($to, ['file' => $file()], ['Accept' => 'application/json'])->assertForbidden();
    app('auth')->forgetGuards();
    $id = $this->withToken($all)->post($to, ['file' => $file(), 'locale' => 'en'], ['Accept' => 'application/json'])->assertCreated()->assertJson(['company_id' => null, 'locale' => 'en', 'name' => 'ours.docx', 'usable' => true])->json('id');
    $this->getJson($to)->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('placeholders.0.name', '${number}');
    expect(tplText((string) $this->get("{$to}/{$id}/sample")->assertOk()->getContent()))->toContain('Our form');
    $this->get("{$to}/starter/en")->assertOk();
    $this->deleteJson("{$to}/{$id}")->assertNoContent();
    $this->deleteJson("{$to}/{$id}")->assertNotFound();
});

/** @param array<string, string> $of the id of a relation => 'kind target' */
function tplRels(array $of): string
{
    $relations = array_map(function (string $id, string $to): string {
        [$kind, $target] = explode(' ', $to, 2);

        return "<Relationship Id=\"{$id}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/{$kind}\" Target=\"{$target}\"/>";
    }, array_keys($of), $of);

    return '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.implode('', $relations).'</Relationships>';
}

/** The names in a list of content types and in every relation have a part each: an office program repairs a file where one is missing. */
function tplWhole(string $bytes): void
{
    $parts = tplParts($bytes);
    $names = array_map(strtolower(...), array_keys($parts));
    preg_match_all('~PartName="/([^"]+)"~', $parts['[Content_Types].xml'], $types);
    expect(array_diff(array_map(strtolower(...), $types[1]), $names))->toBe([]);
    $lists = array_change_key_case($parts);
    foreach ($parts as $name => $xml) {
        // And whatever a part asks for by an id has its relation.
        if (str_ends_with($name, '.xml') && $name !== '[Content_Types].xml' && preg_match_all('~\sr:\w+="([^"]+)"~', $xml, $ids) > 0) {
            preg_match_all('~\sId="([^"]+)"~', $lists[strtolower(dirname($name).'/_rels/'.basename($name).'.rels')] ?? '', $known);
            expect(array_diff($ids[1], $known[1]))->toBe([], $name);
        }
        if (str_ends_with($name, '.rels')) {
            $folder = dirname($name, 2);
            preg_match_all('~<Relationship (?![^>]*External)[^>]*Target="([^"#]+)"~', $xml, $targets);
            foreach ($targets[1] as $target) {
                $path = str_starts_with($target, '/') ? substr($target, 1) : ($folder === '.' ? '' : $folder.'/').$target;
                expect($names)->toContain(strtolower((string) preg_replace('~[^/]+/\.\./|(?<=/)\./~', '', $path)));
            }
        }
    }
}

it('gives the customer no part that nothing in the document refers to, and says how many there are (S-1947)', function () {
    $says = fn (): string => session('inertia.flash_data')['toast']['message'];
    tplSave(tplFile(tplBody(tplP('${seller}'))))->assertSessionHasNoErrors()->assertRedirect();
    expect($says())->not->toContain('nothing in the document refers to');

    $file = tplFile(tplBody(tplP('${seller}')), ['word/core.xml' => '<a>Mia</a>', 'word/extra.xml' => '<a>Mia</a>', 'word/_rels/document.xml.rels' => tplRels([]), 'word/_rels/core.xml.rels' => tplRels(['r1' => 'styles extra.xml'])]);
    tplSave($file)->assertSessionHasNoErrors()->assertRedirect();
    expect($says())->toContain('2 parts of the file that nothing in the document refers to are not given out.');
    $docx = tplDocx(tplReport());
    expect(array_keys(tplParts($docx)))->toEqualCanonicalizing(['[Content_Types].xml', '_rels/.rels', 'docProps/core.xml', 'word/_rels/document.xml.rels', 'word/document.xml'])
        ->and(implode('', tplParts($docx)))->not->toContain('Mia');
    tplWhole($docx);

    $token = app(ApiTokens::class)->create($this->admin, 't', ['core:admin'], 30)['secret'];
    app('auth')->forgetGuards();
    $this->withToken($token)->post('/api/v1/service-reports/templates', ['file' => UploadedFile::fake()->createWithContent('ours.docx', $file)], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('unused_parts', 2);
});

it('follows relations however they are written, in circles, and never into what is left out (S-1947)', function () {
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    $picture = '<w:p><w:r><w:drawing><a:blip xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" r:embed="r1"/></w:drawing></w:r></w:p>';
    $types = tplParts(tplFile(tplBody(), ['word/header1.xml' => '<w/>', 'word/footer1.xml' => '<w/>', 'word/styles.xml' => '<w/>']))['[Content_Types].xml'];
    $more = '<Default Extension="png" ContentType="image/png"/><Default Extension="odttf" ContentType="application/vnd.openxmlformats-officedocument.obfuscatedFont"/>';
    tplSave(tplFile(tplBody(), [
        '[Content_Types].xml' => str_replace('</Types>', $more.'<Override PartName="/word/HIDDEN.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.numbering+xml"/></Types>', substr($types, (int) strpos($types, '<Types'))),
        // A relation of the package to a part the document does not know keeps nothing.
        '_rels/.rels' => tplRels(['r1' => 'officeDocument /word/Document.xml', 'r2' => 'image word/hidden.xml']),
        'word/document.xml' => null, 'word/Document.xml' => "<w:document {$w}><w:body>".tplBody().'<w:sectPr><w:headerReference w:type="default" r:id="r1"/><w:footerReference w:type="default" r:id="r2"/></w:sectPr></w:body></w:document>',
        'word/_rels/document.xml.rels' => tplRels(['r1' => 'header HEADER1.xml', 'r2' => 'footer /word/footer1.xml', 'r3' => 'styles ../word/./styles.xml', 'r4' => 'fontTable fontTable.xml', 'r5' => 'comments comments.xml']),
        'word/header1.xml' => "<w:hdr {$w}>".tplP('Head').$picture.'<w:hyperlink r:id="r2"/></w:hdr>', 'word/_rels/header1.xml.rels' => tplRels(['r1' => 'image media/image1.png', 'r2' => 'footer footer1.xml']),
        'word/footer1.xml' => "<w:ftr {$w}>".tplP('Foot').'<w:hyperlink r:id="r1"/></w:ftr>', 'word/_rels/footer1.xml.rels' => tplRels(['r1' => 'header header1.xml']),
        'word/styles.xml' => '<styles/>', 'word/fontTable.xml' => "<w:fonts {$w}><w:font><w:embedRegular r:id=\"r1\"/></w:font></w:fonts>", 'word/_rels/fontTable.xml.rels' => tplRels(['r1' => 'font fonts/font1.odttf']), 'word/fonts/font1.odttf' => 'font',
        'word/media/image1.png' => 'picture', 'word/media/image2.png' => 'Mia', 'word/media/image3.png' => 'Mia', 'word/hidden.xml' => '<a>Mia</a>',
        'word/comments.xml' => '<comments/>', 'word/_rels/comments.xml.rels' => tplRels(['r1' => 'image media/image3.png']),
    ]))->assertSessionHasNoErrors();
    $docx = tplDocx(tplReport());
    $parts = tplParts($docx);
    expect(array_keys($parts))->toEqualCanonicalizing([
        '[Content_Types].xml', '_rels/.rels', 'docProps/core.xml', 'word/Document.xml', 'word/_rels/document.xml.rels', 'word/header1.xml', 'word/_rels/header1.xml.rels', 'word/footer1.xml', 'word/_rels/footer1.xml.rels',
        'word/styles.xml', 'word/fontTable.xml', 'word/_rels/fontTable.xml.rels', 'word/fonts/font1.odttf', 'word/media/image1.png',
    ])->and($parts['word/media/image1.png'])->toBe('picture')->and(implode('', $parts))->not->toContain('Mia')->not->toContain('hidden');
    tplWhole($docx);
});

/** A template with a header for all pages and those of the types given. */
function tplHeaders(array $texts, string $section = '', string $settings = '', string $before = ''): string
{
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
    [$parts, $named, $relations] = [[], '', ['s1' => 'settings settings.xml']];
    foreach (array_values(array_unique(['default', ...array_keys($texts)])) as $i => $type) {
        $parts["word/header{$i}.xml"] = "<w:hdr {$w}>".tplP($texts[$type] ?? 'Ours').'</w:hdr>';
        $named .= "<w:headerReference w:type=\"{$type}\" r:id=\"h{$i}\"/>";
        $relations["h{$i}"] = "header header{$i}.xml";
    }

    return tplFile('', [
        'word/settings.xml' => "<w:settings {$w}>{$settings}</w:settings>", ...$parts, 'word/_rels/document.xml.rels' => tplRels($relations),
        'word/document.xml' => "<w:document {$w}><w:body>".($before === '' ? '' : "<w:p><w:pPr><w:sectPr>{$named}{$before}</w:sectPr></w:pPr></w:p>").tplBody().'<w:sectPr>'.($before === '' ? $named : '').$section.'</w:sectPr></w:body></w:document>',
    ]);
}

function tplNotes(string $text, array $more = []): string
{
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';

    return tplFile(tplBody('<w:p><w:r><w:footnoteReference w:id="2"/></w:r></w:p>'), [
        'word/footnotes.xml' => "<w:footnotes {$w}><w:footnote w:id=\"2\">{$text}</w:footnote></w:footnotes>", ...$more,
        'word/_rels/document.xml.rels' => tplRels(['n1' => 'footnotes footnotes.xml', ...(isset($more['word/styles.xml']) ? ['s1' => 'styles styles.xml'] : [])]),
    ]);
}

/** A template as it was saved before it was looked at like today. */
function tplBefore(string $bytes): void
{
    tplSave(tplFile(tplBody()))->assertSessionHasNoErrors();
    $file = StoredFile::query()->withoutGlobalScopes()->findOrFail(ReportTemplate::query()->withoutGlobalScopes()->latest('id')->firstOrFail()->file_id);
    Storage::disk($file->disk)->put($file->storage_key, $bytes);
    $file->forceFill(['sha256' => hash('sha256', $bytes)])->save();
}

it('takes headers that some page shows, and leaves out empty ones that none shows (S-1947)', function (string $file, array $headers) {
    tplSave($file)->assertSessionHasNoErrors()->assertRedirect();
    // What an office program leaves behind in every other file is no news.
    expect(session('inertia.flash_data')['toast']['message'])->not->toContain('nothing in the document refers to');
    $docx = tplDocx(tplReport());
    expect(array_values(preg_grep('~^word/header~', array_keys(tplParts($docx))) ?: []))->toBe($headers);
    tplWhole($docx);
})->with([
    'another first page' => [fn (): string => tplHeaders(['first' => 'Welcome'], '<w:titlePg/>'), ['word/header0.xml', 'word/header1.xml']],
    'another first page only in a later section, which takes over the header' => [fn (): string => tplHeaders(['first' => 'Welcome'], '<w:titlePg/>', before: '<w:titlePg w:val="0"/>'), ['word/header0.xml', 'word/header1.xml']],
    'other even pages' => [fn (): string => tplHeaders(['even' => 'Left'], '', '<w:evenAndOddHeaders/>'), ['word/header0.xml', 'word/header1.xml']],
    'both empty and off' => [fn (): string => tplHeaders(['first' => ' ', 'even' => '']), ['word/header0.xml']],
]);

it('gives out nothing unseen of a template saved before (S-1947)', function () {
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $styles = "<w:styles {$w}><w:style w:type=\"character\" w:styleId=\"Note\"><w:rPr><w:vanish/></w:rPr></w:style></w:styles>";
    foreach ([
        tplHeaders(['first' => 'Mia', 'even' => 'Mia']),
        tplFile(tplBody('<w:p><w:r><w:rPr><w:rStyle w:val="Note"/></w:rPr><w:t>Mia</w:t></w:r></w:p>'), ['word/styles.xml' => $styles]),
        tplNotes('<w:p><w:r><w:rPr><w:vanish/></w:rPr><w:t>Mia</w:t></w:r><w:r><w:rPr><w:rStyle w:val="Note"/></w:rPr><w:t>Mia</w:t></w:r><w:r><w:t>Seen</w:t></w:r></w:p>', ['word/styles.xml' => $styles]),
    ] as $file) {
        tplBefore($file);
        $docx = tplDocx(tplReport());
        expect(implode('', tplParts($docx)))->not->toContain('Mia')->toContain('2:40');
        tplWhole($docx);
    }
    expect(tplParts($docx)['word/footnotes.xml'])->toContain('Seen');
});

it('shows text whose own look switches off what the style hides (S-1947)', function () {
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $styles = "<w:styles {$w}><w:style w:type=\"character\" w:styleId=\"Note\"><w:rPr><w:vanish/></w:rPr></w:style><w:style w:type=\"character\" w:styleId=\"Open\"><w:basedOn w:val=\"Note\"/><w:rPr><w:vanish w:val=\"0\"/></w:rPr></w:style></w:styles>";
    tplSave(tplFile(tplBody('<w:p><w:r><w:rPr><w:rStyle w:val="Note"/><w:vanish w:val="false"/></w:rPr><w:t>Seen one</w:t></w:r><w:r><w:rPr><w:rStyle w:val="Open"/></w:rPr><w:t>Seen two</w:t></w:r></w:p>'), ['word/styles.xml' => $styles]))->assertSessionHasNoErrors();
    expect(tplText(tplDocx(tplReport())))->toContain('Seen one')->toContain('Seen two');
});

it('drops what only a relation nobody uses leads to: a header, a picture and a link (S-1947)', function () {
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    tplSave(tplFile(tplBody(), [
        'word/header1.xml' => "<w:hdr {$w}>".tplP('Mia').'</w:hdr>', 'word/media/image1.png' => 'Mia',
        '[Content_Types].xml' => str_replace('</Types>', '<Default Extension="png" ContentType="image/png"/></Types>', strstr(tplParts(tplFile(tplBody(), ['word/header1.xml' => '<w/>']))['[Content_Types].xml'], '<Types') ?: ''),
        'word/_rels/document.xml.rels' => str_replace('</Relationships>', "<Relationship Id=\"r3\" Type=\"{$type}/hyperlink\" Target=\"https://mia.example/\" TargetMode=\"External\"/></Relationships>", tplRels(['r1' => 'header header1.xml', 'r2' => 'image media/image1.png'])),
    ]))->assertSessionHasNoErrors()->assertRedirect();
    expect(session('inertia.flash_data')['toast']['message'])->toContain('2 parts of the file that nothing in the document refers to are not given out.');
    $docx = tplDocx(tplReport());
    expect(implode('', tplParts($docx)))->not->toContain('Mia')->not->toContain('mia.example')->and(array_keys(tplParts($docx)))->not->toContain('word/header1.xml')->not->toContain('word/media/image1.png');
    tplWhole($docx);
});

it('gives the customer nothing that stands beside the parts of the file (S-1947)', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'tpl');
    file_put_contents($path, tplFile(tplBody()));
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->setArchiveComment('By Mia');
    $zip->setCommentName('word/document.xml', 'By Mia');
    $zip->addFromString('Mia/', 'Mia');
    $zip->close();
    tplSave((string) file_get_contents($path))->assertSessionHasNoErrors();
    unlink($path);
    expect(tplDocx(tplReport()))->not->toContain('Mia');
});

it('lets nobody save a template who may only write reports, over the API too (S-1947)', function () {
    $file = UploadedFile::fake()->createWithContent('ours.docx', tplFile(tplBody()));
    $writer = tplUser('controller', 'Lena Lead');
    expect(app(Permissions::class)->allows($writer, 'service_reports.generate', $this->project->id))->toBeTrue();
    $this->actingAs($writer)->post('/service-reports/templates', ['file' => $file])->assertForbidden();
    app()->forgetScopedInstances();
    Sanctum::actingAs($writer, ['*']);
    $this->post('/api/v1/service-reports/templates', ['file' => $file], ['Accept' => 'application/json'])->assertForbidden();
});

it('takes at most 200 placeholders, and writes them quickly', function () {
    tplSave(tplFile(tplBody(tplP(str_repeat('${hours} ', 193)))))->assertSessionHasNoErrors();
    tplSave(tplFile(tplBody(tplP(str_repeat('${hours} ', 20_000)))))->assertSessionHasErrors(['file' => __('service_reports:template.many', ['count' => 200], 'en')]);
});

it('gives the customer nothing about the people and programs behind the template', function () {
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $rels = fn (string ...$of): string => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.implode('', array_map(fn (string $t, string $kind): string => "<Relationship Id=\"r{$kind}\" Type=\"{$type}/{$kind}\" Target=\"{$t}\"/>", $of, array_keys($of))).'</Relationships>';
    tplSave(tplFile(tplBody('<w:sdt><w:sdtPr><w:dataBinding w:xpath="/a" w:storeItemID="{x}"/></w:sdtPr><w:sdtContent>'.tplP('${hours}').'</w:sdtContent></w:sdt>'), [
        '_rels/.rels' => $rels(...['officeDocument' => 'word/document.xml', 'extended-properties' => 'docProps/app.xml', 'custom-properties' => 'docProps/custom.xml', 'thumbnail' => 'docProps/Thumbnail.png']),
        'docProps/app.xml' => '<Properties><Manager>Inside Person</Manager><Company>Inside Person</Company></Properties>', 'docProps/custom.xml' => '<Properties><a>Inside Person</a></Properties>', 'docProps/Thumbnail.png' => 'Inside Person',
        'customXml/item1.xml' => '<a>Inside Person</a>', 'word/people.xml' => '<people><person>Inside Person</person></people>', 'word/comments.xml' => '<comments/>', 'word/_rels/Comments.xml.rels' => str_replace('/><', ' TargetMode="External"/><', $rels(hyperlink: 'https://inside.example/Inside Person')),
        'word/_rels/document.xml.rels' => $rels(people: 'people.xml', comments: 'comments.xml', customXml: '../customXml/item1.xml', styles: 'styles.xml'), 'word/styles.xml' => '<styles/>',
        '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/></Types>',
    ]))->assertSessionHasNoErrors();
    $parts = tplParts(tplDocx(tplReport()));
    ksort($parts);
    expect(array_keys($parts))->toBe(['[Content_Types].xml', '_rels/.rels', 'docProps/core.xml', 'word/_rels/document.xml.rels', 'word/document.xml', 'word/styles.xml'])
        ->and(implode('', $parts))->not->toContain('Inside Person')->not->toContain('people')->not->toContain('docProps/app')->not->toContain('customXml')->not->toContain('dataBinding')
        ->and($parts['word/_rels/document.xml.rels'])->toContain('styles.xml')->and($parts['word/document.xml'])->toContain('2:40');
});

it('keeps a text box, a section and the end of a cell where the rows take the place of a paragraph', function () {
    $box = '<w:r><w:pict><v:shape xmlns:v="urn:schemas-microsoft-com:vml"><v:textbox><w:txbxContent>'.tplP('Beside the rows').'</w:txbxContent></v:textbox></v:shape></w:pict></w:r>';
    $body = str_replace(tplP('${rows}'), '<w:p>'.$box.'<w:r><w:t>${rows}</w:t></w:r></w:p>', str_replace(tplP('${sums}'), '<w:tbl><w:tr><w:tc>'.tplP('${sums}').'</w:tc></w:tr></w:tbl>', tplBody()));
    tplSave(tplFile($body))->assertSessionHasNoErrors();
    $xml = tplParts(tplDocx(tplReport()))['word/document.xml'];
    expect($xml)->toContain('Beside the rows')->toContain('Setup')->not->toContain('${rows}')->toMatch('~</w:p></w:tc></w:tr></w:tbl>\s*<w:sectPr/>~');
});

it('writes a text with a character XML does not know', function () {
    tplSave(tplFile(tplBody()))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport();
    $content = $report->content();
    [$content['company'], $content['lines'][0]['description']] = ["Muster\x0B GmbH", "Set\x0Bup"];
    $report->snapshot = json_encode($content, JSON_THROW_ON_ERROR);
    $report->content_hash = hash('sha256', $report->snapshot);
    expect(tplText(tplDocx($report)))->toContain('Muster GmbH')->toContain('Setup');
});

it('says in the DOCX, own or from a template, what the PDF says', function (Closure $change, bool $amounts) {
    tplSave(tplFile(tplBody()))->assertSessionHasNoErrors();
    app(TenantContext::class)->set($this->tenant);
    $report = tplReport(['with_amounts' => $amounts]);
    $content = $change($report->content());
    $report->snapshot = json_encode($content, JSON_THROW_ON_ERROR);
    $report->content_hash = hash('sha256', $report->snapshot);
    $report->version = 2;
    $html = '';
    View::composer('service_reports::report', function ($view) use (&$html): void {
        $html = $html === '' ? 'busy' : $html;
        if ($html === 'busy') {
            $html = View::file($view->getPath(), $view->getData())->render();
        }
    });
    app(ReportFiles::class)->render($report, 'pdf');
    // Every word and number of the PDF, in any order; the title says the version in the PDF beside the page number.
    $words = fn (string $text): array => array_values(array_unique(preg_split('/[\s:|_]+/u', html_entity_decode(strip_tags(str_replace('<', ' <', (string) preg_replace('~<style>.*?</style>~s', '', $text))), ENT_QUOTES | ENT_HTML5), -1, PREG_SPLIT_NO_EMPTY) ?: []));
    $own = app(ReportDoc::class)->own($report);
    expect(array_diff($words($html), $words(str_replace("\u{200E}", '', tplParts($own)['word/document.xml']))))->toBe([])
        ->and(tplText($own))->toContain("{$report->number} v2");
    // The template of the test writes no titles of its own.
    $labels = ['Service', 'report', 'Issued', 'by', 'Customer', 'Period', 'Project', 'Seller', 'Test', ...$words((string) ($content['seller'] ?? ''))];
    expect(array_diff($words($html), $words(str_replace("\u{200E}", '', tplParts(tplDocx($report))['word/document.xml'])), $labels))->toBe([]);
})->with([
    'a correction' => [fn (array $c): array => array_replace_recursive($c, ['lines' => [['correction' => true, 'minutes' => -80]]]), true],
    'without amounts and sums' => [fn (array $c): array => [...$c, 'totals' => ['package' => $c['totals']['package'], 'user' => $c['totals']['user']], 'look' => ['columns' => [], 'group' => null, 'order' => 'date', 'sums' => []]], false],
    'time without a rate, two currencies and a contract' => [fn (array $c): array => [...$c, 'unvalued' => 3, 'left_out' => 2, 'amounts' => ['EUR' => 12345, 'USD' => 6789], 'contracts' => [['number' => 'C-0042']]], true],
    'one from before the choices of the look' => [fn (array $c): array => array_diff_key($c, ['look' => 1, 'scope' => 1, 'contracts' => 1, 'labels' => 1, 'format' => 1, 'left_out' => 1]), true],
]);

it('says when a template nowhere names the company (S-1850)', function () {
    $says = fn (): string => session('inertia.flash_data')['toast']['message'];
    tplSave(tplFile(tplBody()))->assertSessionHasNoErrors()->assertRedirect();
    expect($says())->toContain(__('service_reports:template.unnamed'));
    tplSave(tplFile(tplBody(tplP('${seller}'))))->assertSessionHasNoErrors()->assertRedirect();
    expect($says())->not->toContain(__('service_reports:template.unnamed'));
});

it('looks through a template in thousands of pieces and attributes quickly (security review of 0.29)', function () {
    $time = function (Closure $do): float {
        $of = fn (array $u): float => $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6;
        $before = $of((array) getrusage());
        $do();

        return $of((array) getrusage()) - $before;
    };
    $pieces = '<w:p>'.str_repeat('<w:r><w:t>a</w:t></w:r>', 9_000).'<w:r>'.str_repeat('<w:t>a</w:t>', 9_000).'<w:t>${hours} ${hours} ${hours}</w:t></w:r></w:p>';
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $links = '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.implode('', array_map(fn (int $i): string => "<Relationship Id=\"r{$i}\" Type=\"{$type}/hyperlink\" Target=\"https://e.example\" TargetMode=\"External\"/>", range(1, 900))).'</Relationships>';
    $names = '<w:p>'.str_repeat('<w:hyperlink r:id="r899" r:a="b" r:c="d"/>', 20_000).'</w:p>';
    $nested = '<w:p>'.str_repeat('<w:r><w:rPr><w:vanish/></w:rPr>', 100).str_repeat('<w:x/>', 100_000).str_repeat('</w:r>', 100).'</w:p>';
    foreach ([tplFile(tplBody($pieces)), tplFile(tplBody($nested)), tplFile(tplBody($names), ['word/_rels/document.xml.rels' => $links])] as $file) {
        // Under a coverage driver every line costs many times more.
        expect($time(fn () => tplSave($file)->assertSessionHasNoErrors()))->toBeLessThan(extension_loaded('pcov') ? 60 : 4);
    }
});

it('gives the customer no variables, marks for people and places of pictures (security review of 0.29)', function () {
    $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
    $picture = fn (string $says): string => '<w:p><w:r><w:drawing><wp:docPr xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" id="1" name="Logo" descr="'.$says.'"/></w:drawing></w:r></w:p>';
    tplSave(tplFile(tplBody('<w:permStart w:id="1" w:ed="FIRM\Inside"/><w:permEnd w:id="1"/>'.$picture('C:\Inside\logo.png').$picture('Muster A/S').'<w:p><w:r><w:pict><v:imagedata xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office" o:title="/home/Inside/a.png"/></w:pict></w:r></w:p>'), ['word/settings.xml' => "<w:settings {$w}><w:docVars><w:docVar w:name=\"a\" w:val=\"Inside\"/></w:docVars><w:zoom/></w:settings>"]))->assertSessionHasNoErrors();
    $parts = tplParts(tplDocx(tplReport()));
    expect(implode('', $parts))->not->toContain('Inside')->and($parts['word/document.xml'])->toContain('descr="Muster A/S"')->and($parts['word/settings.xml'])->toContain('w:zoom');
});

it('takes what an office program writes in an ordinary file (security review of 0.29)', function () {
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $page = '<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:proofErr w:type="spellStart"/><w:r><w:rPr><w:b/></w:rPr><w:instrText> PA</w:instrText></w:r><w:r><w:instrText>GE </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>1</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>';
    $box = '<w:p><w:r><mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><mc:Choice Requires="wps"><w:drawing><wps:txbx><w:txbxContent>'.$page.tplP('${hours}').'</w:txbxContent></wps:txbx></w:drawing></mc:Choice><mc:Fallback><w:pict><v:textbox xmlns:v="urn:schemas-microsoft-com:vml"><w:txbxContent>'.$page.tplP('${hours}').'</w:txbxContent></v:textbox></w:pict></mc:Fallback></mc:AlternateContent></w:r></w:p>';
    $contents = '<w:sdt><w:sdtContent><w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> TOC \o "1-3" </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:hyperlink w:anchor="a"><w:r><w:rPr><w:webHidden/></w:rPr><w:t>1</w:t></w:r></w:hyperlink></w:p><w:p><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p></w:sdtContent></w:sdt>';
    $label = 'docMetadata/LabelInfo.xml';
    $types = tplParts(tplFile(tplBody()))['[Content_Types].xml'];
    // A picture somebody can press to get to a place in the document.
    $picture = '<w:p><w:r><w:drawing><wp:docPr xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" id="1" name="Logo"><a:hlinkClick xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" r:id="r1"/></wp:docPr><a:blip xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" r:embed="r2"/></w:drawing></w:r></w:p>';
    tplSave(tplFile(tplBody($box.$contents.$picture), [
        $label => '<a>Inside</a>', 'word/media/image1.JPG' => 'x',
        '[Content_Types].xml' => str_replace('</Types>', '<Default Extension="jpg" ContentType="image/jpeg"/><Override PartName="/docMetadata/LabelInfo.xml" ContentType="application/vnd.ms-office.classificationlabels+xml"/></Types>', substr($types, (int) strpos($types, '<Types'))),
        '_rels/.rels' => "<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"r1\" Type=\"{$type}/officeDocument\" Target=\"/word/document.xml\"/><Relationship Id=\"r2\" Type=\"http://schemas.microsoft.com/office/2020/02/relationships/classificationlabels\" Target=\"{$label}\"/></Relationships>",
        'word/_rels/document.xml.rels' => "<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"r1\" Type=\"{$type}/hyperlink\" Target=\"#Bookmark1\"/><Relationship Id=\"r2\" Type=\"{$type}/image\" Target=\"media/image1.JPG\"/></Relationships>",
    ]))->assertSessionHasNoErrors();
    $docx = tplDocx(tplReport());
    expect(array_keys(tplParts($docx)))->not->toContain($label)->toContain('word/media/image1.JPG')
        ->and(tplParts($docx)['word/_rels/document.xml.rels'])->toContain('Target="#Bookmark1"');
    tplWhole($docx);
});

it('takes a template made from the letter template of the company, and never gives its place on (security review of 0.29)', function () {
    $type = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    tplSave(tplFile(tplBody(), [
        'word/settings.xml' => "<w:settings xmlns:w=\"http://schemas.openxmlformats.org/wordprocessingml/2006/main\" xmlns:r=\"{$type}\"><w:zoom/><w:attachedTemplate r:id=\"r1\"/></w:settings>",
        'word/_rels/settings.xml.rels' => "<Relationships xmlns=\"http://schemas.openxmlformats.org/package/2006/relationships\"><Relationship Id=\"r1\" Type=\"{$type}/attachedTemplate\" Target=\"file:///C:/Inside/Letter.dotx\" TargetMode=\"External\"/></Relationships>",
    ]))->assertSessionHasNoErrors()->assertRedirect();
    $all = implode('', tplParts(tplDocx(tplReport())));
    expect($all)->toContain('w:zoom')->not->toContain('attachedTemplate')->not->toContain('Letter.dotx');
});
