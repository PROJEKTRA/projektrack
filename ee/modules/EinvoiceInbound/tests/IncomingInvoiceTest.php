<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Api\ApiTokens;
use App\Authorization\RoleManager;
use App\Documents\Pdf;
use App\Files\MalwareScan;
use App\Files\ScanRefused;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\LicenseToken;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\CompanyBasics;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Modules\Bank\Contracts\SupplierInvoices;
use Modules\Bank\Domain\Accounts;
use Modules\Bank\Domain\BankSupplierPayout;
use Modules\Bank\Domain\BankTransaction;
use Modules\Bank\Domain\Statements;
use Modules\Crm\Domain\Companies;
use Modules\EinvoiceInbound\Domain\EmbeddedPdfParser;
use Modules\EinvoiceInbound\Domain\Imap;
use Modules\EinvoiceInbound\Domain\ImapServer;
use Modules\EinvoiceInbound\Domain\IncomingAllocation;
use Modules\EinvoiceInbound\Domain\IncomingInvoice;
use Modules\EinvoiceInbound\Domain\IncomingInvoices;
use Modules\EinvoiceInbound\Domain\IncomingMail;
use Modules\EinvoiceInbound\Domain\IncomingPayment;
use Modules\EinvoiceInbound\Domain\InvoiceReader;
use Modules\EinvoiceInbound\Domain\Mailbox;
use Modules\EinvoiceInbound\Domain\Mailboxes;
use Modules\EinvoiceInbound\Domain\MailboxUnreachable;
use Modules\EinvoiceInbound\Domain\MailMessage;
use Modules\EinvoiceInbound\Domain\PaidInvoices;
use Modules\EinvoiceInbound\Domain\Unreadable;
use Modules\Invoices\Domain\EInvoice;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkBreakdown;
use Mpdf\Mpdf;
use Smalot\PdfParser\Config;
use Symfony\Component\Process\Exception\ProcessSignaledException;

/*
 * PRD-INV-14: e-invoices of suppliers.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('invoices');
    $this->file = sys_get_temp_dir().'/instance-id-'.bin2hex(random_bytes(6));
    app()->bind(InstanceId::class, fn () => new InstanceId($this->file));
    $pair = sodium_crypto_sign_keypair();
    config(['license-keys.keys' => [['kid' => 'k', 'public_key' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => '2026-09-01T00:00:00Z', 'valid_until' => '2027-12-31T00:00:00Z', 'status' => 'active']]]);
    app()->forgetScopedInstances();
    app(InstanceLicense::class)->install(LicenseToken::encode([
        'addons' => [], 'features' => [], 'binding' => ['domains' => ['localhost'], 'instance_id' => app(InstanceId::class)->get()], 'customer' => ['id' => 'lc_1', 'name' => 'Primjer d.o.o.'],
        'edition' => 'business', 'plan' => 'founding_customer_business', 'issued_at' => '2026-09-02T09:00:00Z', 'not_before' => '2026-09-02T00:00:00Z', 'expires_at' => '2027-09-01T00:00:00Z',
        'grace' => ['expiry_days' => 14], 'iss' => 'projektra-licensing', 'kid' => 'k', 'license_id' => 'lic_01JD8QA2H6W4C8E0G2J4L6N8Q0', 'seats' => ['full' => 12, 'light' => 5], 'serial' => 3, 'status' => 'active', 'v' => 1,
    ], sodium_crypto_sign_secretkey($pair)));
    app()->forgetScopedInstances();
    app(TenantModules::class)->enable('einvoice_inbound');
    app()->forgetScopedInstances();
    $this->controller = inUser('controller');
    inSettings('registered');
    $this->supplier = app(Companies::class)->create([
        'company' => ['name' => 'Subunternehmer Test GmbH', 'kind' => 'supplier', 'document_locale' => 'de', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => 'DE123456789'],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
    ], $this->controller);
    $this->project = Project::query()->create(['number' => 'P-00012', 'name' => 'Portal', 'company_id' => $this->supplier->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'EUR']);
    $this->package = app(WorkBreakdown::class)->add($this->project, ['name' => 'Design', 'billable' => true], null);
    $this->actingAs($this->controller);
});

afterEach(fn () => @unlink($this->file));

function inUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function inSettings(string $status): void
{
    app(Settings::class)->save('invoices', ['legal_name' => 'Our Company GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => $status, 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], inUser('admin'));
    app()->forgetScopedInstances();
}

/**
 * An e-invoice as a supplier with the same rules of EN 16931 would send it.
 *
 * @param  array<string, mixed>  $changes
 */
function inXml(string $format = 'xrechnung_cii', array $changes = []): string
{
    return app(EInvoice::class)->write(array_replace([
        'kind' => 'invoice', 'number' => 'RE-2026-77', 'currency' => 'EUR', 'issue_date' => '2026-11-02', 'due_date' => '2026-11-16', 'service_from' => '2026-10-01', 'service_to' => '2026-10-31',
        'notices' => ['Thank you'], 'net_minor' => 120_000, 'tax_minor' => 22_800, 'gross_minor' => 142_800,
        'lines' => [
            ['position' => 1, 'description' => 'Design', 'quantity' => '8', 'unit' => 'hour', 'unit_price' => '100', 'category' => 'S', 'rate_ppm' => 190_000, 'net_minor' => 80_000],
            ['position' => 2, 'description' => 'Review & <check>', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '400', 'category' => 'S', 'rate_ppm' => 190_000, 'net_minor' => 40_000],
        ],
        'groups' => [['category' => 'S', 'rate_ppm' => 190_000, 'net_minor' => 120_000, 'tax_minor' => 22_800]],
        'seller' => ['name' => 'Subunternehmer Test GmbH', 'street' => 'Weg 2', 'postal_code' => '10000', 'city' => 'Ort', 'country' => 'DE', 'tax_number' => '11/111/11111', 'vat_id' => 'DE123456789', 'iban' => 'DE02 1203 0000 0000 2020 51', 'bic' => 'BYLADEM1001', 'contact_name' => 'Test', 'contact_phone' => '+49 1', 'contact_email' => 'sub@example.test'],
        'buyer' => ['number' => 'C-1', 'name' => 'Our Company GmbH', 'einvoice_format' => $format, 'leitweg_id' => 'REF-1', 'email' => 'in@example.test', 'address' => ['line1' => 'Teststr. 1', 'line2' => null, 'postal_code' => '70173', 'city' => 'Stuttgart', 'country_code' => 'DE'], 'tax' => ['vat_id' => 'DE999999999']],
        'project' => ['number' => 'P-00012', 'name' => 'Portal'],
    ], $changes));
}

function inUpload(string $content, string $name = 'invoice.xml'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $content);
}

function inTake(string $content): IncomingInvoice
{
    test()->post('/incoming-invoices', ['file' => inUpload($content)])->assertSessionHasNoErrors();

    return IncomingInvoice::query()->orderByDesc('id')->firstOrFail();
}

it('reads CII and UBL into the same invoice', function (string $format, string $syntax) {
    $i = app(InvoiceReader::class)->read(inXml($format));

    expect($i['syntax'])->toBe($syntax)->and($i['kind'])->toBe('invoice')->and($i['number'])->toBe('RE-2026-77')->and($i['issue_date'])->toBe('2026-11-02')->and($i['due_date'])->toBe('2026-11-16')
        ->and([$i['service_from'], $i['service_to']])->toBe(['2026-10-01', '2026-10-31'])->and($i['currency'])->toBe('EUR')
        ->and([$i['net_minor'], $i['tax_minor'], $i['gross_minor'], $i['due_minor']])->toBe([120_000, 22_800, 142_800, 142_800])
        ->and($i['seller']['name'])->toBe('Subunternehmer Test GmbH')->and($i['seller']['vat_id'])->toBe('DE123456789')->and($i['seller']['iban'])->toBe('DE02120300000000202051')->and($i['buyer']['vat_id'])->toBe('DE999999999')
        ->and($i['references']['project'])->toBe('P-00012')->and($i['references']['buyer'])->toBe('REF-1')
        ->and($i['lines'])->toHaveCount(2)->and($i['lines'][0]['net_minor'])->toBe(80_000)->and($i['lines'][0]['unit'])->toBe('HUR')->and($i['lines'][1]['description'])->toBe('Review & <check>')
        ->and($i['taxes'][0]['tax_minor'])->toBe(22_800)->and(InvoiceReader::problems($i))->toBe([]);
})->with([['xrechnung_cii', 'cii'], ['xrechnung_ubl', 'ubl']]);

it('reads the invoice inside a PDF and refuses a PDF without one', function () {
    $pdf = app(Pdf::class);
    $views = sys_get_temp_dir().'/views-'.bin2hex(random_bytes(6));
    File::makeDirectory($views);
    File::put($views.'/page.blade.php', '<p>Invoice</p>');
    View::addNamespace('inbound', $views);
    $html = fn (?string $xml): string => $pdf->render('inbound::page', [], 'en', 'x', [], null, $xml);
    $i = app(InvoiceReader::class)->read($html(inXml('zugferd')));
    expect($i['number'])->toBe('RE-2026-77')->and($i['gross_minor'])->toBe(142_800);

    $this->post('/incoming-invoices', ['file' => inUpload($html(null), 'plain.pdf')])->assertSessionHasErrors('file');
    expect(IncomingInvoice::query()->count())->toBe(0)->and(StoredFile::query()->count())->toBe(0);
    File::deleteDirectory($views);
});

it('gives the amounts of a credit note a minus', function (string $format) {
    $back = fn (array $rows): array => array_map(fn (array $r): array => [...$r, 'net_minor' => -$r['net_minor'], ...(isset($r['quantity']) ? ['quantity' => '-'.$r['quantity']] : []), ...(isset($r['tax_minor']) ? ['tax_minor' => -$r['tax_minor']] : [])], $rows);
    $i = app(InvoiceReader::class)->read(inXml($format, [
        'kind' => 'credit_note', 'net_minor' => -80_000, 'tax_minor' => -15_200, 'gross_minor' => -95_200,
        'lines' => $back([['position' => 1, 'description' => 'Design', 'quantity' => '8', 'unit' => 'hour', 'unit_price' => '100', 'category' => 'S', 'rate_ppm' => 190_000, 'net_minor' => 80_000]]),
        'groups' => $back([['category' => 'S', 'rate_ppm' => 190_000, 'net_minor' => 80_000, 'tax_minor' => 15_200]]),
    ]));
    expect($i['kind'])->toBe('credit_note')->and([$i['net_minor'], $i['tax_minor'], $i['gross_minor']])->toBe([-80_000, -15_200, -95_200])->and($i['lines'][0]['net_minor'])->toBe(-80_000)
        ->and(InvoiceReader::problems($i))->toBe([]);
})->with(['xrechnung_cii', 'xrechnung_ubl']);

it('refuses what is no e-invoice or tries more than that', function (string $content) {
    expect(fn () => app(InvoiceReader::class)->read($content))->toThrow(Unreadable::class);
})->with([
    'nothing' => [''],
    'other XML' => ['<?xml version="1.0"?><Invoice><ID>1</ID></Invoice>'],
    'an external entity' => ['<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2">&e;</Invoice>'],
    'an entity in another encoding' => [mb_convert_encoding('<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x [<!ENTITY e "a">]><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2">&e;</Invoice>', 'UTF-16')],
    'an invoice without a currency' => ['<?xml version="1.0"?><Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"/>'],
    'a broken PDF' => ["%PDF-1.7\nbroken"],
]);

it('takes an invoice in unchanged, proposes supplier and project, and books the costs', function () {
    $xml = inXml();
    $invoice = inTake($xml);
    expect($invoice->status)->toBe('received')->and($invoice->supplier_company_id)->toBe($this->supplier->id)->and($invoice->cost_minor)->toBe(120_000)->and($invoice->problems)->toBe([]);
    $file = StoredFile::query()->findOrFail($invoice->file_id);
    expect(Storage::disk($file->disk)->get($file->storage_key))->toBe($xml)->and($invoice->original_sha256)->toBe(hash('sha256', $xml));
    expect($this->get("/incoming-invoices/{$invoice->id}/original")->assertOk()->streamedContent())->toBe($xml);

    $share = ['work_package_id' => $this->package->id, 'cost_category' => 'subcontractor', 'amount_minor' => 120_000];
    $this->get("/incoming-invoices/{$invoice->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->component('EinvoiceInbound::IncomingInvoice', false)->where('invoice.number', 'RE-2026-77')->where('proposal', [$share])->where('can', true));

    // Not more than it costs, not the wrong way round, and only existing packages.
    foreach ([[...$share, 'amount_minor' => 120_001], [...$share, 'amount_minor' => -1], [...$share, 'work_package_id' => '01JD8QA2H6W4C8E0G2J4M6N8Q0']] as $wrong) {
        $this->put("/incoming-invoices/{$invoice->id}/allocations", ['allocations' => [$wrong]])->assertSessionHasErrors('allocations');
    }
    expect(IncomingAllocation::query()->count())->toBe(0)->and($invoice->refresh()->status)->toBe('received');

    $this->put("/incoming-invoices/{$invoice->id}/allocations", ['supplier_company_id' => $this->supplier->id, 'allocations' => [[...$share, 'amount_minor' => 100_000]]])->assertSessionHasNoErrors();
    expect($invoice->refresh()->status)->toBe('assigned');
    // In the figures of the project, for who may see cost.
    $this->get("/projects/{$this->project->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('project.work_packages.0.purchased_minor', 100_000));

    expect(fn () => $invoice->update(['net_minor' => 1]))->toThrow(LogicException::class)->and(fn () => $invoice->delete())->toThrow(LogicException::class);
    $this->post("/incoming-invoices/{$invoice->id}/reject", ['reason' => 'Wrong'])->assertSessionHasNoErrors();
    expect(IncomingAllocation::query()->count())->toBe(0)->and($invoice->refresh()->status)->toBe('rejected');
});

it('takes a file only once and warns of the same number, a foreign buyer and wrong sums', function () {
    $xml = inXml();
    inTake($xml);
    $this->post('/incoming-invoices', ['file' => inUpload($xml, 'again.xml')])->assertSessionHasErrors('file');
    expect(IncomingInvoice::query()->count())->toBe(1)->and(StoredFile::query()->count())->toBe(1);

    $second = inTake(str_replace(['DE999999999', '<ram:GrandTotalAmount>1428.00'], ['DE111111111', '<ram:GrandTotalAmount>1429.00'], $xml));
    expect($second->problems)->toBe(['totals', 'buyer']);
    $this->get("/incoming-invoices/{$second->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.problems', ['totals', 'buyer', 'twin']));
});

it('counts the tax as cost when the company deducts none', function () {
    inSettings('small_business');
    expect(inTake(inXml())->cost_minor)->toBe(142_800);
});

it('converts the cost at the rate of the day of the invoice', function () {
    $this->project->update(['currency' => 'BAM']);
    $invoice = inTake(inXml());
    $this->put("/incoming-invoices/{$invoice->id}/allocations", ['allocations' => [['work_package_id' => $this->package->id, 'cost_category' => 'license', 'amount_minor' => 120_000]]])->assertSessionHasNoErrors();
    expect(IncomingAllocation::query()->sole()->project_amount_minor)->toBe(234_700);
});

it('is closed to other roles and other companies', function () {
    $invoice = inTake(inXml());
    $this->actingAs(inUser('employee'));
    foreach ([['get', ''], ['post', ''], ['get', "/{$invoice->id}"], ['get', "/{$invoice->id}/original"], ['put', "/{$invoice->id}/allocations"], ['post', "/{$invoice->id}/reject"]] as [$method, $path]) {
        $this->{$method}("/incoming-invoices{$path}")->assertForbidden();
    }
    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(IncomingInvoice::query()->find($invoice->id))->toBeNull()->and(IncomingAllocation::query()->count())->toBe(0));
});

/**
 * A mail server that answers as written down, and keeps what it was asked.
 *
 * @param  list<string>  $answers
 */
function inServer(array $answers): ImapServer
{
    return new class($answers) extends ImapServer
    {
        /** @var list<resource> */
        public array $ends = [];

        /** @param list<string> $answers */
        public function __construct(private array $answers) {}

        public function open(string $host): Imap
        {
            [$client, $server] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            fwrite($server, (string) array_shift($this->answers));
            $this->ends[] = $server;

            return new Imap($client);
        }
    };
}

function inHello(int $validity, int $next): string
{
    return "* OK ready\r\n+ go\r\n+ go\r\nA1 OK in\r\n* 3 EXISTS\r\n* OK [UIDVALIDITY {$validity}] v\r\n* OK [UIDNEXT {$next}] n\r\nA2 OK [READ-ONLY] done\r\n";
}

it('reads only public mail servers', function () {
    foreach (['localhost', 'no-such-host.invalid'] as $host) {
        expect(fn () => app(ImapServer::class)->open($host))->toThrow(MailboxUnreachable::class, 'mail_host');
    }
});

it('takes invoices in from a mailbox, every mail once, and loses none unseen', function () {
    $admin = inUser('admin');
    $this->actingAs($this->controller)->withSession(['auth.password_confirmed_at' => time()])->get('/incoming-invoices/mailbox')->assertForbidden();
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => 0])->get('/incoming-invoices/mailbox')->assertRedirect('/user/confirm-password');

    $xml = inXml();
    $mail = "From: =?UTF-8?Q?Dobavlja=C4=8D?= <sub@example.test>\r\nSubject: Invoice\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed;\r\n boundary=\"b1\"\r\n\r\npreamble\r\n--b1\r\nContent-Type: text/plain\r\n\r\nHello\r\n"
        ."--b1\r\nContent-Type: application/octet-stream\r\nContent-Disposition: attachment; filename*=UTF-8''ra%C4%8Dun.xml\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode($xml))
        ."--b1\r\nContent-Type: application/pdf; name=\"terms.pdf\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode("%PDF-1.4\nno invoice"))."--b1--\r\n";
    $size = strlen($mail);
    $server = inServer([
        inHello(7, 5)."A3 OK bye\r\n",
        inHello(7, 7)."* SEARCH 5 6\r\nA3 OK\r\n* 1 FETCH (UID 5 RFC822.SIZE {$size})\r\nA4 OK\r\n* 1 FETCH (UID 5 BODY[] {{$size}}\r\n{$mail})\r\nA5 OK\r\n* 2 FETCH (UID 6 RFC822.SIZE 99000000)\r\nA6 OK\r\nA7 OK bye\r\n",
        // Nothing new: "*" names the newest mail again.
        inHello(7, 7)."* SEARCH 6\r\nA3 OK\r\nA4 OK bye\r\n",
        "* OK ready\r\n+ go\r\n+ go\r\nA1 NO wrong\r\n",
    ]);
    app()->instance(ImapServer::class, $server);

    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->put('/incoming-invoices/mailbox', ['host' => '127.0.0.1', 'username' => 'in', 'password' => 'x'])->assertSessionHasErrors('host');
    $this->put('/incoming-invoices/mailbox', ['host' => 'imap.example.test', 'username' => 'in', 'password' => "se cret\"\r\nA9 LOGOUT"])->assertSessionHasNoErrors();
    $mailbox = Mailbox::query()->sole();
    expect($mailbox->last_uid)->toBe(4)->and(DB::table('incoming_mailboxes')->value('password'))->not->toContain('cret')
        ->and($this->get('/incoming-invoices/mailbox')->assertOk()->getContent())->not->toContain('se cret');
    // Nothing of the password becomes a command: the server was told its length.
    expect(fread($server->ends[0], 4096))->toBe("A1 LOGIN {2}\r\nin {19}\r\nse cret\"\r\nA9 LOGOUT\r\nA2 EXAMINE INBOX\r\nA3 LOGOUT\r\n");

    $context = app(TenantContext::class);
    $this->artisan('projektrack:einvoices:fetch', ['--tenant' => $this->tenant->slug])->assertSuccessful();
    $context->set($this->tenant);
    $invoice = IncomingInvoice::query()->sole();
    expect($invoice->original_sha256)->toBe(hash('sha256', $xml))->and($invoice->sender)->toBe('Dobavljač <sub@example.test>')->and($invoice->status)->toBe('received')->and($mailbox->refresh()->last_uid)->toBe(6);
    $mails = IncomingMail::query()->orderBy('uid')->get();
    expect($mails)->toHaveCount(2)->and($mails[0]->results)->toHaveCount(2)->and($mails[0]->results[0])->toEqual(['file' => 'račun.xml', 'invoice' => $invoice->id, 'error' => null])->and($mails[0]->results[1]['invoice'])->toBeNull()
        // Too large: named, not skipped in silence.
        ->and($mails[1]->results)->toBeNull();

    $this->artisan('projektrack:einvoices:fetch', ['--tenant' => $this->tenant->slug])->assertSuccessful();
    $context->set($this->tenant);
    expect(IncomingMail::query()->count())->toBe(2)->and($mailbox->refresh()->error)->toBeNull();
    $this->artisan('projektrack:einvoices:fetch', ['--tenant' => $this->tenant->slug])->assertSuccessful();
    $context->set($this->tenant);
    expect($mailbox->refresh()->error)->toBe('mail_login');
    $this->get('/incoming-invoices')->assertInertia(fn (AssertableInertia $p) => $p->where('mailboxFails', true));

    // The password stays with the server it was entered for.
    $this->put('/incoming-invoices/mailbox', ['host' => 'other.example.test', 'username' => 'in', 'password' => ''])->assertSessionHasErrors('password');
    $this->delete('/incoming-invoices/mailbox')->assertSessionHasNoErrors();
    expect(Mailbox::query()->count())->toBe(0)->and(IncomingMail::query()->count())->toBe(0)->and(IncomingInvoice::query()->count())->toBe(1);
});

it('counts the tax of another country as cost', function () {
    $this->tenant->update(['country_code' => 'BA']);
    app()->forgetScopedInstances();
    expect(inTake(inXml())->cost_minor)->toBe(142_800);
});

it('warns when part of the invoice was paid before', function () {
    $xml = str_replace('<ram:DuePayableAmount>1428.00', '<ram:TotalPrepaidAmount>595.00</ram:TotalPrepaidAmount><ram:DuePayableAmount>833.00', inXml());
    expect(inTake($xml)->problems)->toBe(['prepaid']);
});

it('splits a converted cost without losing a cent', function () {
    $this->project->update(['currency' => 'BAM']);
    $invoice = inTake(inXml());
    $other = app(WorkBreakdown::class)->add($this->project, ['name' => 'Review', 'billable' => true], null);
    $share = fn (string $package, int $minor): array => ['work_package_id' => $package, 'cost_category' => 'subcontractor', 'amount_minor' => $minor];
    $this->put("/incoming-invoices/{$invoice->id}/allocations", ['allocations' => [$share($this->package->id, 3_333), $share($other->id, 3_333), $share($this->package->id, 3_334)]])->assertSessionHasNoErrors();
    // 100.00 EUR x 1.95583 = 195.583
    expect((int) IncomingAllocation::query()->sum('project_amount_minor'))->toBe(19_558);
});

it('keeps the currency of a project with costs of suppliers', function () {
    $invoice = inTake(inXml());
    $this->put("/incoming-invoices/{$invoice->id}/allocations", ['allocations' => [['work_package_id' => $this->package->id, 'cost_category' => 'subcontractor', 'amount_minor' => 1_000]]])->assertSessionHasNoErrors();
    $this->put("/projects/{$this->project->id}", ['name' => 'Portal', 'company_id' => $this->supplier->id, 'status' => 'active', 'billing_model' => 'time_and_material', 'currency' => 'BAM'])->assertSessionHasErrors('currency');
});

it('takes a rejection back when somebody books the invoice after all', function () {
    $invoice = inTake(inXml());
    $this->post("/incoming-invoices/{$invoice->id}/reject", ['reason' => 'Wrong click'])->assertSessionHasNoErrors();
    $this->put("/incoming-invoices/{$invoice->id}/allocations", ['allocations' => [['work_package_id' => $this->package->id, 'cost_category' => 'subcontractor', 'amount_minor' => 1_000]]])->assertSessionHasNoErrors();
    expect($invoice->refresh()->only(['status', 'reason']))->toBe(['status' => 'assigned', 'reason' => null]);
});

it('takes in XML without its optional first line', function () {
    expect(inTake((string) preg_replace('/^<\?xml.*?\?>\s*/s', '', inXml()))->number)->toBe('RE-2026-77');
    $this->post('/incoming-invoices', ['file' => inUpload('just some text')])->assertSessionHasErrors('file');
});

/** @param array<int, string> $objects */
function inPdf(array $objects): string
{
    [$pdf, $at] = ["%PDF-1.4\n", ''];
    foreach ($objects as $i => $object) {
        $at .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= "{$i} 0 obj\n{$object}\nendobj\n";
    }
    $size = count($objects) + 1;

    return "{$pdf}xref\n0 {$size}\n0000000000 65535 f \n{$at}trailer\n<</Size {$size}/Root 1 0 R>>\nstartxref\n".strlen($pdf)."\n%%EOF";
}

// A font asks for as many steps as it likes: no text is read here, so none is started.
it('refuses a small PDF that would keep the reader busy for hours', function (array $objects, bool $refused) {
    $read = fn () => (new EmbeddedPdfParser(new Config, 10_000_000))->parseContent(inPdf($objects));
    $refused ? expect($read)->toThrow(Error::class, 'too much work')->and(fn () => (new InvoiceReader)->read(inPdf($objects)))->toThrow(Unreadable::class, 'no_xml') : expect($read()->getPages())->toHaveCount(1);
})->with(function () {
    $map = fn (string $ranges): string => '<</Length '.strlen($map = "begincmap\n1 beginbfrange\n{$ranges}endbfrange\nendcmap").">>\nstream\n{$map}\nendstream";
    $page = [1 => '<</Type/Catalog/Pages 2 0 R>>', 2 => '<</Type/Pages/Kids[3 0 R]/Count 1>>', 3 => '<</Type/Page/Parent 2 0 R/Resources<</Font<</F1 5 0 R>>>>>>'];
    $font = '<</Type/Font/Subtype/Type0/BaseFont/Demo/Encoding/Identity-H/ToUnicode 4 0 R>>';
    // Each level holds the next one twice.
    $tree = [1 => '<</Type/Catalog/Pages 2 0 R>>'];
    for ($i = 2; $i < 22; $i++) {
        $tree[$i] = '<</Type/Pages/Kids['.($i + 1).' 0 R '.($i + 1).' 0 R]>>';
    }

    return [
        'a usual one' => [$page + [4 => $map("<0000> <FFFF> <0000>\n"), 5 => $font], false],
        'a wide range of characters' => [$page + [4 => $map("<0000> <0FFFFF> <0041>\n"), 5 => $font], false],
        'many fonts with one map' => [$page + [4 => $map("<0000> <FFFF> <0000>\n")] + array_fill(5, 10, $font), false],
        'pages in pages' => [$tree + [22 => '<</Type/Pages/Kids[]>>'], true],
        'a range that never ends' => [$page + [4 => $map("<FFFFFFFFFFFFFFFFFFFF> <FFFFFFFFFFFFFFFFFFFF> <00>\n"), 5 => $font], false],
        'values that only look like pairs' => [$page + [4 => $map("<00> <00> <FFFFFFFFFF><00>\n"), 5 => $font], false],
        'a map as a text' => [$page + [4 => '<<>>', 5 => '<</Type/Font/Subtype/Type0/ToUnicode(\376\377'.implode(array_map(fn (string $c): string => "\\000{$c}", str_split("beginbfrange <00> <FFFFFFFF> <00>\n endbfrange"))).')>>'], false],
        'one page again and again' => [[1 => '<</Type/Catalog/Pages 2 0 R>>', 2 => '<</Type/Pages/Kids['.str_repeat('3 0 R ', 30_000).']>>', 3 => '<</Type/Page>>'], true],
        'pages in themselves' => [[1 => '<</Type/Catalog/Pages 2 0 R>>', 2 => '<</Type/Pages/Kids[3 0 R]>>', 3 => '<</Type/Pages/Kids[2 0 R]>>'], true],
    ];
});

it('refuses a table of contents of a PDF with fields wider than any file (retest of 0.29)', function (string $entries) {
    $data = (string) gzcompress("\1\0\0");
    $pdf = "%PDF-1.5\n1 0 obj\n<</Type/Catalog>>\nendobj\n";
    $pdf .= "2 0 obj\n<<{$entries}/Type/XRef/Size 3/Root 1 0 R/Filter/FlateDecode/Length ".strlen($data).">>\nstream\n{$data}\nendstream\nendobj\nstartxref\n".strlen($pdf)."\n%%EOF";
    expect(fn () => (new EmbeddedPdfParser(new Config, 10_000_000))->parseContent($pdf))->toThrow(Error::class, 'too much work');
})->with(['wide fields' => '/W[1 9000000000000000 1]', 'wide rows' => '/W[1 1 1]/DecodeParms<</Predictor 12/Columns 20000000>>']);

// What nobody thought of ends the process: that can only be seen from outside.
it('ends the reading of a PDF that takes too long (retest of 0.29)', function () {
    $lists = '<</A ['.str_repeat('[]', 60_000).']>>';
    $stream = (string) gzcompress("7 0 {$lists}");
    $file = storage_path('framework/testing/slow.pdf');
    File::ensureDirectoryExists(dirname($file));
    File::put($file, inPdf([1 => '<</Type/Catalog>>', 2 => '<</Type/ObjStm/N 1/First 4/Filter/FlateDecode/Length '.strlen($stream).">>\nstream\n{$stream}\nendstream"]));
    $code = 'require "vendor/autoload.php"; (new Modules\\EinvoiceInbound\\Domain\\InvoiceReader)->read(file_get_contents($argv[1]));';
    $start = microtime(true);
    $result = Process::path(base_path())->timeout(100)->run([PHP_BINARY, '-d', 'display_errors=1', '-r', $code, $file]);
    File::delete($file);
    expect($result->output().$result->errorOutput())->toContain('Maximum execution time')->and($result->exitCode())->toBe(255)->and(microtime(true) - $start)->toBeLessThan(60);
});

it('goes on with the next company when the mailbox of one takes too long (retest of 0.29)', function () {
    $other = Tenant::factory()->create(['slug' => 'zz-next']);
    $box = fn (User $user) => Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $user->id]);
    $box($this->controller);
    app(TenantContext::class)->run($other, function () use ($box): void {
        foreach (['crm', 'projects', 'rates', 'timesheets', 'expenses', 'invoices', 'bank', 'einvoice_inbound'] as $module) {
            app(TenantModules::class)->enable($module);
        }
        $box(User::factory()->create());
    });
    $asked = [];
    Process::fake(function (PendingProcess $process) use (&$asked) {
        $asked[] = is_array($process->command) ? end($process->command) : '';
        throw_if(count($asked) === 1, new ProcessTimedOutException(new Symfony\Component\Process\Exception\ProcessTimedOutException(new Symfony\Component\Process\Process(['x']), 1), Process::result()));

        return Process::result('ok');
    });
    $this->artisan('projektrack:einvoices:fetch')->assertSuccessful();
    expect($asked)->toBe(["--tenant={$this->tenant->slug}", '--tenant=zz-next']);
});

it('reads the invoice in a PDF with many fonts (retest of 0.29)', function () {
    $pdf = new Mpdf(['tempDir' => sys_get_temp_dir()]);
    $pdf->SetAssociatedFiles([['name' => 'factur-x.xml', 'mime' => 'text/xml', 'description' => 'x', 'AFRelationship' => 'Alternative', 'content' => inXml()]]);
    foreach (['dejavusans', 'dejavuserif'] as $family) {
        $pdf->WriteHTML("<div style=\"font-family: {$family}\">a <b>b</b> <i>c</i> <b><i>d</i></b></div>");
    }
    expect((new InvoiceReader)->read($pdf->OutputBinaryData())['number'])->toBe('RE-2026-77');
});

it('refuses files that unpack to far more than they are', function () {
    // Every stream within its own limit, all of them together not.
    $stream = (string) gzcompress(str_repeat('0', 20 * 1024 * 1024));
    $pdf = "%PDF-1.4\n";
    $at = [];
    for ($i = 1; $i <= 8; $i++) {
        $at[] = strlen($pdf);
        $pdf .= "{$i} 0 obj\n<</Filter/FlateDecode/Length ".strlen($stream).">>\nstream\n{$stream}\nendstream\nendobj\n";
    }
    $table = strlen($pdf);
    $pdf .= "xref\n0 9\n0000000000 65535 f \n".implode('', array_map(fn (int $x): string => sprintf("%010d 00000 n \n", $x), $at))."trailer\n<</Size 9/Root 1 0 R>>\nstartxref\n{$table}\n%%EOF";
    memory_reset_peak_usage();
    $before = memory_get_usage();
    expect(fn () => (new InvoiceReader)->read($pdf))->toThrow(Unreadable::class, 'no_xml')->and(memory_get_peak_usage() - $before)->toBeLessThan(150 * 1024 * 1024)
        ->and(fn () => (new InvoiceReader)->read('<r>'.str_repeat('<a/>', 200_001).'</r>'))->toThrow(Unreadable::class, 'too_long')
        ->and(fn () => (new InvoiceReader)->read((string) preg_replace('~(<ram:GrandTotalAmount>)[^<]*~', '${1}99999999999999999999.00', inXml())))->toThrow(Unreadable::class, 'incomplete');
    // A mail in a mail in a mail is not opened without end.
    $mail = "Content-Type: application/xml; name=\"a.xml\"\r\n\r\n<a/>";
    expect(MailMessage::read("Content-Type: message/rfc822\r\n\r\n{$mail}")->files)->toHaveCount(1);
    for ($i = 0; $i < 5; $i++) {
        $mail = "Content-Type: message/rfc822\r\n\r\n{$mail}";
    }
    expect(MailMessage::read($mail)->files)->toBe([]);
});

it('reads every company in a process of its own and goes on after one that broke', function () {
    Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);
    Process::fake(['*' => Process::sequence()->push(Process::result(exitCode: 255))->push(Process::result('ok'))]);
    $this->artisan('projektrack:einvoices:fetch')->assertSuccessful();
    Process::assertRanTimes(fn (PendingProcess $p): bool => is_array($p->command) && end($p->command) === "--tenant={$this->tenant->slug}", 2);
});

it('gives the process of a company a limit of memory, and goes on when the system ended it (security retest of 0.30)', function () {
    Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);
    $asked = [];
    Process::fake(function (PendingProcess $process) use (&$asked) {
        $asked[] = (array) $process->command;
        throw_if(count($asked) === 1, (new ReflectionClass(ProcessSignaledException::class))->newInstanceWithoutConstructor());

        return Process::result('ok');
    });
    $this->artisan('projektrack:einvoices:fetch')->assertSuccessful();
    expect($asked)->toHaveCount(2)->and(array_slice($asked[0], 1, 3))->toBe(['-d', 'memory_limit=256M', 'artisan']);
});

// A file that ends the process while it is read must not stay behind without anybody knowing of it.
it('keeps a file only after it could be read, and unpacks a mail where leftovers are cleared (security retest of 0.30)', function () {
    $files = Storage::fake('local');
    $kept = null;
    app()->instance(ImapServer::class, inServer([inHello(7, 6)."* SEARCH 5\r\nA3 OK\r\n* 1 FETCH (UID 5 RFC822.SIZE ".strlen($mail = inMailOf('RE-1')).")\r\nA4 OK\r\n* 1 FETCH (UID 5 BODY[] {".strlen($mail)."}\r\n{$mail})\r\nA5 OK\r\nA6 OK bye\r\n"]));
    Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);
    $unpacked = 0;
    StoredFile::creating(function () use (&$unpacked): void {
        $unpacked = count(File::glob(storage_path('framework/sheets/ein*')));
    });
    expect(app(Mailboxes::class)->check())->toBe(1)->and($unpacked)->toBe(1)->and(File::glob(storage_path('framework/sheets/ein*')))->toBe([])->and($files->allFiles())->toHaveCount(1);

    // The store is not even asked for a file that cannot be read.
    $broken = inUpload('<Invoice xmlns="urn:oasis:names:specification:ubl:schema:xsd:Invoice-2"/>', 'broken.xml');
    Storage::shouldReceive('disk')->never();
    expect(fn () => app(IncomingInvoices::class)->receive($broken, $this->controller))->toThrow(ValidationException::class);
});

it('leaves mails in the mailbox when there is no room, and shows when a check fails', function () {
    $mail = "From: a@example.test\r\nContent-Type: application/xml; name=\"a.xml\"\r\n\r\n".inXml();
    $size = strlen($mail);
    app()->instance(ImapServer::class, inServer([
        inHello(7, 6)."* SEARCH 5\r\nA3 OK\r\n* 1 FETCH (UID 5 RFC822.SIZE {$size})\r\nA4 OK\r\n* 1 FETCH (UID 5 BODY[] {{$size}}\r\n{$mail})\r\nA5 OK\r\nA6 OK bye\r\n",
    ]));
    $mailbox = Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);
    config(['uploads.quota_tenant_mb' => 0]);
    $this->artisan('projektrack:einvoices:fetch', ['--tenant' => $this->tenant->slug])->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect($mailbox->refresh()->only(['last_uid', 'error']))->toBe(['last_uid' => 4, 'error' => 'mail_quota'])->and(IncomingMail::query()->count())->toBe(0);

    app()->instance(ImapServer::class, new class extends ImapServer
    {
        public function open(string $host): Imap
        {
            throw new RuntimeException('fgets(): broken pipe');
        }
    });
    $this->artisan('projektrack:einvoices:fetch', ['--tenant' => $this->tenant->slug])->assertSuccessful();
    app(TenantContext::class)->set($this->tenant);
    expect($mailbox->refresh()->error)->toBe('mail_failed');
});

/** A scanner whose n-th connection answers with the n-th reply. */
function inScanner(string ...$replies): MalwareScan
{
    return new MalwareScan('unix:///fake', 5, function () use (&$replies) {
        [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($theirs, (string) array_shift($replies));
        stream_socket_shutdown($theirs, STREAM_SHUT_WR);
        $GLOBALS['clamdPeers'][] = $theirs;

        return $ours;
    });
}

it('keeps a mail for the next check when the virus scanner gave no answer, and takes in nothing of it', function () {
    $mail = "From: a@example.test\r\nContent-Type: application/xml; name=\"a.xml\"\r\n\r\n".inXml();
    $size = strlen($mail);
    $fetch = inHello(7, 6)."* SEARCH 5\r\nA3 OK\r\n* 1 FETCH (UID 5 RFC822.SIZE {$size})\r\nA4 OK\r\n* 1 FETCH (UID 5 BODY[] {{$size}}\r\n{$mail})\r\nA5 OK\r\nA6 OK bye\r\n";
    app()->instance(ImapServer::class, inServer([$fetch, $fetch]));
    $mailbox = Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);

    // A scanner that answers nothing: the file is refused as not checked.
    app()->instance(MalwareScan::class, inScanner(''));
    expect(app(Mailboxes::class)->check())->toBe(0);

    expect($mailbox->refresh()->last_uid)->toBe(4)->and($mailbox->error)->toBe('mail_scan')
        ->and(IncomingInvoice::query()->count())->toBe(0)->and(StoredFile::query()->count())->toBe(0)->and(IncomingMail::query()->count())->toBe(0);

    // The next check, with a scanner that works, takes the same mail in.
    app()->instance(MalwareScan::class, inScanner("stream: OK\0"));
    expect(app(Mailboxes::class)->check())->toBe(1);

    expect($mailbox->refresh()->last_uid)->toBe(5)->and($mailbox->error)->toBeNull()->and(IncomingInvoice::query()->count())->toBe(1)->and(IncomingMail::query()->count())->toBe(1);
});

it('does not keep a mail for ever whose file gets no answer while the scanner itself answers', function () {
    $mail = "From: a@example.test\r\nContent-Type: application/xml; name=\"a.xml\"\r\n\r\n".inXml();
    $size = strlen($mail);
    app()->instance(ImapServer::class, inServer([inHello(7, 6)."* SEARCH 5\r\nA3 OK\r\n* 1 FETCH (UID 5 RFC822.SIZE {$size})\r\nA4 OK\r\n* 1 FETCH (UID 5 BODY[] {{$size}}\r\n{$mail})\r\nA5 OK\r\nA6 OK bye\r\n"]));
    $mailbox = Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);
    // No answer for the file, but PING and the EICAR test of the probe answer: the file is the problem, not the scanner.
    app()->instance(MalwareScan::class, inScanner('', "PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0"));

    expect(app(Mailboxes::class)->check())->toBe(0);

    expect($mailbox->refresh()->last_uid)->toBe(5)->and($mailbox->error)->toBeNull()->and(IncomingInvoice::query()->count())->toBe(0)->and(IncomingMail::query()->sole()->results[0]['invoice'])->toBeNull();
});

it('goes on after a mail whose file the virus scanner found infected, and shows it', function () {
    $mail = "From: a@example.test\r\nContent-Type: application/xml; name=\"a.xml\"\r\n\r\n".inXml();
    $size = strlen($mail);
    app()->instance(ImapServer::class, inServer([inHello(7, 6)."* SEARCH 5\r\nA3 OK\r\n* 1 FETCH (UID 5 RFC822.SIZE {$size})\r\nA4 OK\r\n* 1 FETCH (UID 5 BODY[] {{$size}}\r\n{$mail})\r\nA5 OK\r\nA6 OK bye\r\n"]));
    $mailbox = Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);
    app()->instance(MalwareScan::class, inScanner("stream: Win.Test.EICAR_HDB-1 FOUND\0"));

    expect(app(Mailboxes::class)->check())->toBe(0);

    expect($mailbox->refresh()->last_uid)->toBe(5)->and(IncomingInvoice::query()->count())->toBe(0)->and(IncomingMail::query()->sole()->results[0]['invoice'])->toBeNull();
    // The refusal is in the audit log although the transaction of the invoice was rolled back.
    expect(AuditEntry::query()->where('action', 'files.refused')->count())->toBe(1)
        ->and(AuditEntry::query()->where('action', 'files.refused')->sole()->contextData())->toEqual(['context' => 'incoming_invoices', 'reason' => 'infected', 'source' => 'mail']);
});

it('names an upload as the source of the refusal in the audit log', function () {
    app()->instance(MalwareScan::class, inScanner("stream: Win.Test.EICAR_HDB-1 FOUND\0"));

    expect(fn () => app(IncomingInvoices::class)->receive(inUpload(inXml()), $this->controller))->toThrow(ScanRefused::class)
        ->and(AuditEntry::query()->where('action', 'files.refused')->sole()->contextData())->toEqual(['context' => 'incoming_invoices', 'reason' => 'infected', 'source' => 'upload']);
});

/** A mail with one invoice file for each number. */
function inMailOf(string ...$numbers): string
{
    $parts = '';
    foreach ($numbers as $number) {
        $parts .= "--b1\r\nContent-Type: application/xml; name=\"{$number}.xml\"\r\nContent-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode(inXml('xrechnung_cii', ['number' => $number])));
    }

    return "From: a@example.test\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n{$parts}--b1--\r\n";
}

it('asks the probe once in a check, however many files get no answer', function () {
    $mail = inMailOf('RE-1', 'RE-2', 'RE-3');
    $size = strlen($mail);
    app()->instance(ImapServer::class, inServer([inHello(7, 6)."* SEARCH 5\r\nA3 OK\r\n* 1 FETCH (UID 5 RFC822.SIZE {$size})\r\nA4 OK\r\n* 1 FETCH (UID 5 BODY[] {{$size}}\r\n{$mail})\r\nA5 OK\r\nA6 OK bye\r\n"]));
    $mailbox = Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);
    // One probe (PING, EICAR) after the first file; the scanner has no replies left for another one.
    app()->instance(MalwareScan::class, inScanner('', "PONG\0", "stream: Win.Test.EICAR_HDB-1 FOUND\0", '', ''));

    expect(app(Mailboxes::class)->check())->toBe(0);

    expect($mailbox->refresh()->last_uid)->toBe(5)->and($mailbox->error)->toBeNull()->and(IncomingMail::query()->sole()->results)->toHaveCount(3);
});

it('stops a check at its time budget and takes the mails that are left at the next one', function () {
    config(['uploads.scan_budget' => 1]);
    $first = inMailOf('RE-1');
    $second = inMailOf('RE-2');
    [$one, $two] = [strlen($first), strlen($second)];
    $both = inHello(7, 7)."* SEARCH 5 6\r\nA3 OK\r\n* 1 FETCH (UID 5 RFC822.SIZE {$one})\r\nA4 OK\r\n* 1 FETCH (UID 5 BODY[] {{$one}}\r\n{$first})\r\nA5 OK\r\n* 2 FETCH (UID 6 RFC822.SIZE {$two})\r\nA6 OK\r\n* 2 FETCH (UID 6 BODY[] {{$two}}\r\n{$second})\r\nA7 OK\r\nA8 OK bye\r\n";
    $rest = inHello(7, 7)."* SEARCH 6\r\nA3 OK\r\n* 2 FETCH (UID 6 RFC822.SIZE {$two})\r\nA4 OK\r\n* 2 FETCH (UID 6 BODY[] {{$two}}\r\n{$second})\r\nA5 OK\r\nA6 OK bye\r\n";
    app()->instance(ImapServer::class, inServer([$both, $rest]));
    $mailbox = Mailbox::query()->create(['host' => 'imap.example.test', 'username' => 'in', 'password' => 'x', 'uid_validity' => 7, 'last_uid' => 4, 'set_up_by' => $this->controller->id]);
    // A slow scanner: every scan takes longer than the budget of a check.
    app()->instance(MalwareScan::class, new MalwareScan('unix:///fake', 5, function () {
        usleep(1_100_000);
        [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($theirs, "stream: OK\0");
        stream_socket_shutdown($theirs, STREAM_SHUT_WR);
        $GLOBALS['clamdPeers'][] = $theirs;

        return $ours;
    }));

    // The first mail is always taken; the mark does not pass the second one, which waits for the next check.
    expect(app(Mailboxes::class)->check())->toBe(1);
    expect($mailbox->refresh()->last_uid)->toBe(5)->and($mailbox->error)->toBeNull()->and(IncomingInvoice::query()->count())->toBe(1);

    expect(app(Mailboxes::class)->check())->toBe(1);
    expect($mailbox->refresh()->last_uid)->toBe(6)->and(IncomingInvoice::query()->count())->toBe(2);
});

it('counts a supplier invoice in the expenses of the result of the period until it is rejected (S-1742)', function () {
    app(TenantModules::class)->enable('expenses');
    app()->forgetScopedInstances();
    $invoice = inTake(inXml());
    $result = function (): array {
        app()->forgetScopedInstances();

        return $this->get('/dashboard')->assertOk()->inertiaProps('result');
    };

    expect($result()['totals'])->toEqual(['income' => 0, 'expense' => 120_000, 'result' => -120_000]);

    // The same invoice of the supplier received again in another form is not a second cost,
    // and one addressed to another company is none of ours.
    $invoice->replicate()->forceFill(['original_sha256' => str_repeat('a', 64)])->save();
    $invoice->replicate()->forceFill(['original_sha256' => str_repeat('b', 64), 'number' => 'OTHER-1', 'problems' => ['buyer']])->save();
    expect($result()['totals']['expense'])->toBe(120_000);
    IncomingInvoice::query()->whereKeyNot($invoice->id)->delete();

    $this->post("/incoming-invoices/{$invoice->id}/reject", ['reason' => 'Not ordered'])->assertSessionHasNoErrors();
    expect($result()['totals']['expense'])->toBe(0);
});

it('lets the tax adviser read the invoices of suppliers and change none (S-1737)', function () {
    $invoice = inTake(inXml());
    $this->actingAs(inUser('tax_adviser'))->get('/incoming-invoices')->assertOk();
    $this->get("/incoming-invoices/{$invoice->id}")->assertOk();
    $this->get("/incoming-invoices/{$invoice->id}/original")->assertOk();
    $this->post('/incoming-invoices', ['file' => inUpload(inXml(), 'again.xml')])->assertForbidden();
    $this->put("/incoming-invoices/{$invoice->id}/allocations", ['allocations' => []])->assertForbidden();
    $this->post("/incoming-invoices/{$invoice->id}/reject", ['reason' => 'No'])->assertForbidden();
});

/**
 * What a person types in for an invoice on paper or in a plain PDF (S-1748).
 *
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function inTyped(array $changes = []): array
{
    return array_replace(['supplier' => 'Papir d.o.o.', 'number' => 'R-17/2026', 'issue_date' => '2026-11-03', 'due_date' => '2026-11-18', 'currency' => 'EUR', 'net_minor' => 10_000, 'tax_minor' => 1_900, 'gross_minor' => 11_900], $changes);
}

it('takes an invoice in by hand with its plain PDF, for a project and in the result (S-1748)', function () {
    app(TenantModules::class)->enable('expenses');
    app()->forgetScopedInstances();
    $pdf = "%PDF-1.4\nno invoice data\n%%EOF";
    $this->post('/incoming-invoices/manual', inTyped(['file' => inUpload($pdf, 'racun.pdf')]))->assertSessionHasNoErrors();

    $invoice = IncomingInvoice::query()->sole();
    $this->get("/incoming-invoices/{$invoice->id}/original")->assertOk()->assertStreamedContent($pdf);
    expect($invoice->only(['syntax', 'kind', 'number', 'supplier_name', 'currency', 'net_minor', 'tax_minor', 'gross_minor', 'cost_minor', 'status', 'problems']))->toEqual(['syntax' => 'manual', 'kind' => 'invoice', 'number' => 'R-17/2026', 'supplier_name' => 'Papir d.o.o.', 'currency' => 'EUR', 'net_minor' => 10_000, 'tax_minor' => 1_900, 'gross_minor' => 11_900, 'cost_minor' => 10_000, 'status' => 'received', 'problems' => []])
        ->and([$invoice->issue_date->toDateString(), $invoice->due_date?->toDateString()])->toBe(['2026-11-03', '2026-11-18'])
        ->and(AuditEntry::query()->where('action', 'einvoice_inbound.received')->sole()->contextData())->toEqual(['number' => 'R-17/2026', 'gross_minor' => 11_900, 'currency' => 'EUR', 'source' => 'manual']);

    $this->get('/incoming-invoices')->assertInertia(fn (AssertableInertia $p) => $p->has('invoices', 1)->where('invoices.0.by_hand', true)->where('currency', 'EUR'));
    $this->get("/incoming-invoices/{$invoice->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.syntax', 'manual')->where('invoice.has_file', true)->where('invoice.gross_minor', 11_900)->where('invoice.due_minor', 11_900)->where('invoice.problems', []));
    $this->put("/incoming-invoices/{$invoice->id}/allocations", ['allocations' => [['work_package_id' => $this->package->id, 'cost_category' => 'other', 'amount_minor' => 10_000]]])->assertSessionHasNoErrors();
    $this->get("/projects/{$this->project->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('project.work_packages.0.purchased_minor', 10_000));
    app()->forgetScopedInstances();
    expect($this->get('/dashboard')->assertOk()->inertiaProps('result')['totals'])->toEqual(['income' => 0, 'expense' => 10_000, 'result' => -10_000]);
});

it('needs no file for an invoice by hand, also for two of them, and names a missing due day (S-1748)', function () {
    $this->post('/incoming-invoices/manual', inTyped(['due_date' => null]))->assertSessionHasNoErrors();
    $this->post('/incoming-invoices/manual', inTyped(['number' => 'R-18/2026']))->assertSessionHasNoErrors();

    $first = IncomingInvoice::query()->where('number', 'R-17/2026')->sole();
    expect(IncomingInvoice::query()->count())->toBe(2)->and($first->file_id)->toBeNull()->and($first->problems)->toBe(['due_date']);
    $this->get("/incoming-invoices/{$first->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.has_file', false));
    $this->get("/incoming-invoices/{$first->id}/original")->assertNotFound();
});

it('saves nothing by hand when the amounts, days or the currency do not fit, and says it at the field (S-1748)', function (array $wrong, string $field) {
    $this->post('/incoming-invoices/manual', inTyped([...$wrong, 'file' => inUpload("%PDF-1.4\nx", 'racun.pdf')]))->assertSessionHasErrors($field);
    expect(IncomingInvoice::query()->count())->toBe(0)->and(StoredFile::query()->count())->toBe(0);
})->with([
    'a cent too much' => [['gross_minor' => 11_901], 'gross_minor'],
    'a cent too little' => [['gross_minor' => 11_899], 'gross_minor'],
    'nothing at all' => [['net_minor' => 0, 'tax_minor' => 0, 'gross_minor' => 0], 'gross_minor'],
    'a minus' => [['net_minor' => -100, 'tax_minor' => 0, 'gross_minor' => -100], 'net_minor'],
    'no whole minor units' => [['net_minor' => '100.5'], 'net_minor'],
    'due before it was written' => [['due_date' => '2026-11-02'], 'due_date'],
    'no currency' => [['currency' => 'XX1'], 'currency'],
    'no number' => [['number' => ' '], 'number'],
    'no country' => [['country' => 'Germany'], 'country'],
]);

it('takes no file by hand that is neither a PDF nor a picture (S-1748)', function () {
    $this->post('/incoming-invoices/manual', inTyped(['file' => inUpload('<svg/>', 'racun.svg')]))->assertSessionHasErrors('file');
    expect(IncomingInvoice::query()->count())->toBe(0)->and(StoredFile::query()->count())->toBe(0);
    // A photo of the paper is fine.
    $this->post('/incoming-invoices/manual', inTyped(['file' => UploadedFile::fake()->image('racun.jpg', 20, 20)]))->assertSessionHasNoErrors();
    expect(IncomingInvoice::query()->count())->toBe(1);
});

it('keeps the audit entry of a file that the virus scanner refused by hand, and nothing else (S-1748)', function () {
    app()->instance(MalwareScan::class, inScanner("stream: Win.Test.EICAR_HDB-1 FOUND\0"));
    $this->post('/incoming-invoices/manual', inTyped(['file' => inUpload("%PDF-1.4\nx", 'racun.pdf')]))->assertSessionHasErrors('file');
    expect(IncomingInvoice::query()->count())->toBe(0)->and(StoredFile::query()->count())->toBe(0)->and(AuditEntry::query()->where('action', 'files.refused')->count())->toBe(1);
});

it('warns of the same supplier and number and saves only what was confirmed (S-1748)', function () {
    $file = fn () => inUpload("%PDF-1.4\nx", 'racun.pdf');
    $this->post('/incoming-invoices/manual', inTyped(['file' => $file()]))->assertSessionHasNoErrors();

    // Written a little differently: still the same supplier.
    $again = inTyped(['supplier' => 'PAPIR  d.o.o', 'file' => $file()]);
    $this->post('/incoming-invoices/manual', $again)->assertSessionHasErrors('twin');
    expect(IncomingInvoice::query()->count())->toBe(1)->and(StoredFile::query()->count())->toBe(1);
    // Another supplier with that number is no reason to ask.
    $this->post('/incoming-invoices/manual', inTyped(['supplier' => 'Drugi d.o.o.']))->assertSessionHasNoErrors();

    $this->post('/incoming-invoices/manual', [...$again, 'file' => $file(), 'confirmed' => true])->assertSessionHasNoErrors();
    expect(IncomingInvoice::query()->count())->toBe(3);
    $second = IncomingInvoice::query()->orderByDesc('id')->firstOrFail();
    $this->get("/incoming-invoices/{$second->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.problems', ['twin']));

    // An entry with a mistake is rejected and typed in again, with the same file and without a question.
    IncomingInvoice::query()->get()->each(fn (IncomingInvoice $i) => app(IncomingInvoices::class)->reject($i, 'Typing mistake', $this->controller));
    $this->post('/incoming-invoices/manual', inTyped(['file' => $file()]))->assertSessionHasNoErrors();
});

it('knows an e-invoice that was typed in before or after, and counts its cost once (S-1748)', function () {
    app(TenantModules::class)->enable('expenses');
    $totals = function (): array {
        app()->forgetScopedInstances();

        return $this->get('/dashboard')->assertOk()->inertiaProps('result')['totals'];
    };
    // Not in the customer list: the e-invoice names it by VAT ID, the person only by name.
    $this->supplier->update(['name' => 'Somebody Else']);
    $typed = inTyped(['supplier' => 'Subunternehmer Test GmbH', 'number' => 'RE-2026-77', 'net_minor' => 120_000, 'tax_minor' => 22_800, 'gross_minor' => 142_800]);
    $xml = str_replace('DE123456789', 'DE111111125', inXml());
    $this->post('/incoming-invoices/manual', $typed)->assertSessionHasNoErrors();
    $received = inTake($xml);
    $this->get("/incoming-invoices/{$received->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.problems', ['twin']));
    expect($totals()['expense'])->toBe(120_000);

    $this->post('/incoming-invoices/manual', $typed)->assertSessionHasErrors('twin');
});

it('decides by the country of the supplier and the own tax status what an invoice by hand costs (S-1748)', function () {
    $cost = function (array $changes): int {
        $this->post('/incoming-invoices/manual', inTyped([...$changes, 'number' => 'N-'.IncomingInvoice::query()->count()]))->assertSessionHasNoErrors();

        return IncomingInvoice::query()->orderByDesc('id')->firstOrFail()->cost_minor;
    };
    // Registered: the tax of the own country is deducted, the one of another country is a cost.
    expect($cost([]))->toBe(10_000)->and($cost(['country' => 'AT']))->toBe(11_900)
        // In the list: linked, and its country counts unless the person says another one.
        ->and($cost(['supplier' => 'Subunternehmer Test GmbH']))->toBe(10_000)
        ->and(IncomingInvoice::query()->orderByDesc('id')->firstOrFail()->supplier_company_id)->toBe($this->supplier->id);
    $this->tenant->update(['country_code' => 'BA']);
    app()->forgetScopedInstances();
    expect($cost(['supplier' => 'Subunternehmer Test GmbH']))->toBe(11_900)->and($cost(['supplier' => 'Subunternehmer Test GmbH', 'country' => 'BA']))->toBe(10_000);
    $this->tenant->update(['country_code' => 'DE']);
    app()->forgetScopedInstances();
    app(TenantContext::class)->set($this->tenant);
    app(CompanyBasics::class)->change(['vat_status' => 'small_business', 'vat_status_from' => '2026-01-01'], inUser('admin'));
    app()->forgetScopedInstances();
    expect($cost([]))->toBe(11_900);
});

it('takes the tax of a supplier by the day of the service, and follows another VAT status of the company (S-1787)', function () {
    inSettings('small_business');
    $basics = app(CompanyBasics::class);
    // Service of October, invoice of November; registered from November on.
    $october = inTake(inXml());
    $november = inTake(inXml(changes: ['number' => 'RE-2026-78', 'service_from' => '2026-11-01', 'service_to' => '2026-11-02']));
    expect([$october->cost_minor, $november->cost_minor])->toBe([142_800, 142_800]);
    $this->put("/incoming-invoices/{$november->id}/allocations", ['allocations' => [['work_package_id' => $this->package->id, 'cost_category' => 'subcontractor', 'amount_minor' => 142_800]]])->assertSessionHasNoErrors();
    expect($november->refresh()->status)->toBe('assigned');

    $answer = ['vat_status' => 'registered', 'vat_status_from' => '2026-11-01'];
    expect(fn () => $basics->change($answer, inUser('admin')))->toThrow(ValidationException::class, 'RE-2026-78');
    app()->forgetScopedInstances();
    $basics->change([...$answer, 'vat_status_confirmed' => true], inUser('admin'));
    app()->forgetScopedInstances();

    expect([$october->refresh()->cost_minor, $november->refresh()->cost_minor])->toBe([142_800, 120_000])
        ->and(inTake(inXml(changes: ['number' => 'RE-2026-79']))->cost_minor)->toBe(142_800)
        ->and(AuditEntry::query()->where('action', 'einvoice_inbound.cost_changed')->count())->toBe(1);
});

it('refuses the entry by hand to who may only view, on the screen and by the API (S-1748)', function () {
    $this->actingAs(inUser('tax_adviser'))->get('/incoming-invoices')->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('canReceive', false));
    $this->post('/incoming-invoices/manual', inTyped())->assertForbidden();

    $admin = inUser('admin');
    $api = function (array $scopes) use ($admin) {
        $secret = app(ApiTokens::class)->create($admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    $api(['einvoice_inbound:read'])->postJson('/api/v1/incoming-invoices/manual', inTyped())->assertForbidden();
    expect(IncomingInvoice::query()->count())->toBe(0);
    $id = $api(['einvoice_inbound:read', 'einvoice_inbound:write'])->postJson('/api/v1/incoming-invoices/manual', inTyped())->assertCreated()->json('id');
    $this->getJson("/api/v1/incoming-invoices/{$id}")->assertOk()->assertJsonPath('syntax', 'manual')->assertJsonPath('sha256', null);
    $this->getJson('/api/v1/incoming-invoices')->assertOk()->assertJsonPath('data.0.by_hand', true);
    $this->postJson('/api/v1/incoming-invoices/manual', inTyped())->assertUnprocessable()->assertJsonValidationErrors('twin');
    // The right of the person counts on top of the scope of the token.
    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'admin')->firstOrFail(), ['einvoice_inbound.receive']);
    app()->forgetScopedInstances();
    $this->postJson('/api/v1/incoming-invoices/manual', inTyped(['number' => 'X-1']))->assertForbidden();
    expect(IncomingInvoice::query()->count())->toBe(1);
});

it('shows and asks about the invoices by hand of the own company only (S-1748)', function () {
    $this->post('/incoming-invoices/manual', inTyped())->assertSessionHasNoErrors();
    $id = IncomingInvoice::query()->sole()->id;
    $other = Tenant::factory()->withDomain('other.test')->create();
    app(TenantContext::class)->run($other, function () use ($id): void {
        expect(IncomingInvoice::query()->find($id))->toBeNull();
        app(TenantModules::class)->enable('invoices');
        app()->forgetScopedInstances();
        $actor = inUser('admin');
        // The same supplier and number is known to the first company only: no question here.
        app(IncomingInvoices::class)->enter(['supplier' => 'Papir d.o.o.', 'number' => 'R-17/2026', 'country' => null, 'issue_date' => '2026-11-03', 'due_date' => null, 'currency' => 'EUR', 'net_minor' => 100, 'tax_minor' => 0, 'gross_minor' => 100], null, false, $actor);
        expect(IncomingInvoice::query()->count())->toBe(1);
    });
});

/** An outgoing payment of the bank in BAM, imported like a real file (S-1749). */
function inPaid(string $amount, string $text): BankTransaction
{
    $n = BankTransaction::query()->count() + 1;
    $xml = '<?xml version="1.0" encoding="UTF-8"?><Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02"><BkToCstmrStmt><Stmt><Id>IN-'.$n.'</Id><Acct><Id><IBAN>BA391290079401028494</IBAN></Id><Ccy>BAM</Ccy></Acct>'
        .'<Ntry><Amt Ccy="BAM">'.$amount.'</Amt><CdtDbtInd>DBIT</CdtDbtInd><Sts>BOOK</Sts><BookgDt><Dt>2026-11-04</Dt></BookgDt><AcctSvcrRef>IN-REF-'.$n.'</AcctSvcrRef>'
        ."<NtryDtls><TxDtls><RmtInf><Ustrd>{$text}</Ustrd></RmtInf></TxDtls></NtryDtls></Ntry></Stmt></BkToCstmrStmt></Document>";
    app(Statements::class)->import(test()->account, UploadedFile::fake()->createWithContent("p{$n}.xml", $xml), test()->controller);

    return BankTransaction::query()->where('bank_ref', "IN-REF-{$n}")->firstOrFail();
}

function inBank(): void
{
    app(TenantModules::class)->enable('bank');
    app()->forgetScopedInstances();
    test()->account = app(Accounts::class)->create(['name' => 'Main', 'currency' => 'BAM', 'iban' => 'BA39 1290 0794 0102 8494'], test()->controller);
}

/** @param array<string, mixed> $changes */
function inBill(array $changes = []): IncomingInvoice
{
    test()->post('/incoming-invoices/manual', inTyped(['currency' => 'BAM', 'net_minor' => 8_547, 'tax_minor' => 1_453, 'gross_minor' => 10_000, 'confirmed' => true, ...$changes]))->assertSessionHasNoErrors();

    return IncomingInvoice::query()->orderByDesc('id')->firstOrFail();
}

it('pays a supplier invoice with the payment that names it, on the day of the bank, and opens it again (S-1749)', function () {
    inBank();
    $invoice = inBill();
    $state = fn (): array => $this->get("/incoming-invoices/{$invoice->id}")->assertOk()->inertiaProps('invoice');
    $tx = inPaid('100.00', 'Racun R-17/2026');
    $page = "/bank/accounts/{$this->account->id}";
    $this->get($page)->assertInertia(fn (AssertableInertia $p) => $p->has('supplierPayouts', 1)->where('supplierPayouts.0', ['transaction_id' => $tx->id, 'invoice_id' => $invoice->id, 'number' => 'R-17/2026', 'supplier' => 'Papir d.o.o.', 'amount_minor' => 10_000]));
    expect($state()['payment'])->toBe('open')->and(IncomingPayment::query()->count())->toBe(0);

    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $invoice->id])->assertSessionHasNoErrors();
    $payment = IncomingPayment::query()->sole();
    expect($payment->amount_minor)->toBe(10_000)->and($payment->paid_on->toDateString())->toBe('2026-11-04')
        ->and($state()['payment'])->toBe('paid')->and($state()['paid_on'])->toBe('2026-11-04')
        ->and(AuditEntry::query()->where('action', 'einvoice_inbound.paid')->sole()->contextData())->toEqual(['number' => 'R-17/2026', 'payment' => $payment->id, 'amount_minor' => 10_000, 'currency' => 'BAM', 'paid_on' => '2026-11-04', 'source' => 'bank']);
    $this->get('/incoming-invoices')->assertInertia(fn (AssertableInertia $p) => $p->where('invoices.0.payment', 'paid')->where('invoices.0.paid_on', '2026-11-04'));
    // An old payment, taken back before, opens nothing.
    $old = IncomingPayment::query()->create(['incoming_invoice_id' => $invoice->id, 'amount_minor' => 10_000, 'paid_on' => '2026-11-04', 'source' => 'bank', 'recorded_by' => $this->controller->id, 'reversed_at' => now()]);
    expect(fn () => app(SupplierInvoices::class)->takeBack($old->id, $this->controller))->toThrow(ValidationException::class)->and($state()['payment'])->toBe('paid');

    $this->post("/bank/transactions/{$tx->id}/supplier-invoice/undo")->assertSessionHasNoErrors();
    expect($state()['payment'])->toBe('open')->and($state()['paid_on'])->toBeNull()
        ->and($payment->refresh()->reversed_at)->not->toBeNull()->and(BankSupplierPayout::query()->sole()->reversed_at)->not->toBeNull()
        ->and(AuditEntry::query()->where('action', 'einvoice_inbound.payment_taken_back')->count())->toBe(1)
        ->and(fn () => $payment->update(['amount_minor' => 1]))->toThrow(LogicException::class)->and(fn () => $payment->delete())->toThrow(LogicException::class);
    $this->get($page)->assertInertia(fn (AssertableInertia $p) => $p->has('supplierPayouts', 1));
});

it('offers only invoices that are still to be paid in the currency of the account (S-1749)', function () {
    inBank();
    $contract = fn (): array => array_column(app(SupplierInvoices::class)->unpaid($this->controller, 'BAM'), 'number');
    inBill(['number' => 'EUR-1', 'currency' => 'EUR']);
    $rejected = inBill(['number' => 'NO-1']);
    app(IncomingInvoices::class)->reject($rejected, 'Not ours', $this->controller);
    $credit = inBill(['number' => 'BACK-1']);
    DB::table('incoming_invoices')->where('id', $credit->id)->update(['kind' => 'credit_note']);
    $bill = inBill(['number' => 'YES-1']);
    expect($contract())->toBe(['YES-1']);

    // What was paid before is not to pay: the rest of the e-invoice counts.
    $prepaid = inTake(str_replace('<ram:DuePayableAmount>1428.00', '<ram:TotalPrepaidAmount>595.00</ram:TotalPrepaidAmount><ram:DuePayableAmount>833.00', inXml()));
    expect(app(SupplierInvoices::class)->due($this->controller, [$bill->id, $prepaid->id]))->toEqual([$bill->id => 10_000, $prepaid->id => 83_300]);

    // Never another amount, another currency, a second time or a rejected invoice, whatever the caller says.
    $pay = fn (IncomingInvoice $i, string $currency, int $minor) => app(SupplierInvoices::class)->pay($i->id, $currency, $minor, '2026-11-04', $this->controller);
    foreach ([[$bill, 'BAM', 9_999], [$bill, 'EUR', 10_000], [$rejected, 'BAM', 10_000], [$credit, 'BAM', 10_000], [$prepaid, 'EUR', 142_800]] as [$i, $currency, $minor]) {
        expect(fn () => $pay($i, $currency, $minor))->toThrow(ValidationException::class);
    }
    $pay($bill, 'BAM', 10_000);
    expect(fn () => $pay($bill, 'BAM', 10_000))->toThrow(ValidationException::class)->and(IncomingPayment::query()->count())->toBe(1)->and($contract())->toBe([]);
});

it('says nothing about payment for a rejected or prepaid invoice or one without anything to pay (S-1749)', function () {
    $bill = inBill();
    $shown = fn (): array => array_column($this->get('/incoming-invoices')->inertiaProps('invoices'), 'payment', 'number');
    // Without the bank too: it can be marked by hand (S-1754).
    expect($shown())->toBe(['R-17/2026' => 'open']);
    inTake(str_replace('<ram:DuePayableAmount>1428.00', '<ram:TotalPrepaidAmount>1428.00</ram:TotalPrepaidAmount><ram:DuePayableAmount>0.00', inXml()));
    app(IncomingInvoices::class)->reject($bill, 'Not ours', $this->controller);
    inTake(inXml('xrechnung_cii', ['number' => 'ZERO', 'net_minor' => 0, 'tax_minor' => 0, 'gross_minor' => 0,
        'lines' => [['position' => 1, 'description' => 'Goodwill', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '0', 'category' => 'S', 'rate_ppm' => 190_000, 'net_minor' => 0]], 'groups' => [['category' => 'S', 'rate_ppm' => 190_000, 'net_minor' => 0, 'tax_minor' => 0]]]));
    inTake(str_replace(['<ram:ID>RE-2026-77</ram:ID>', '<ram:GrandTotalAmount>'], ['<ram:ID>BELOW</ram:ID>', '<ram:GrandTotalAmount>-'], inXml()));
    expect($shown())->toEqual(['R-17/2026' => null, 'RE-2026-77' => null, 'ZERO' => null, 'BELOW' => null])
        ->and(array_column(app(SupplierInvoices::class)->unpaid($this->controller, 'EUR'), 'number'))->toBe(['RE-2026-77']);
});

it('proposes and marks nothing without the module, the right or the scope, or for another company (S-1749)', function () {
    inBank();
    $invoice = inBill();
    $tx = inPaid('100.00', 'R-17/2026');
    $admin = inUser('admin');
    $api = function (array $scopes) use ($admin) {
        $secret = app(ApiTokens::class)->create($admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    [$list, $pay, $undo] = ["/api/v1/bank/accounts/{$this->account->id}/supplier-proposals", "/api/v1/bank/transactions/{$tx->id}/supplier-invoice", "/api/v1/bank/transactions/{$tx->id}/supplier-invoice/undo"];
    $api(['bank:read', 'bank:write'])->getJson($list)->assertForbidden();
    $this->postJson($pay, ['invoice_id' => $invoice->id])->assertForbidden();
    $api(['bank:read', 'bank:write', 'einvoice_inbound:read'])->getJson($list)->assertOk()->assertJsonPath('data.0.invoice_id', $invoice->id);
    $this->postJson($pay, ['invoice_id' => $invoice->id])->assertForbidden();
    expect(IncomingPayment::query()->count())->toBe(0)->and($tx->fresh()->status)->toBe('open');
    $api(['bank:write', 'einvoice_inbound:read', 'einvoice_inbound:write'])->postJson($pay, ['invoice_id' => $invoice->id])->assertOk()->assertExactJson(['done' => true]);
    $this->postJson($undo)->assertOk();
    expect(IncomingPayment::query()->whereNull('reversed_at')->count())->toBe(0);

    app(TenantContext::class)->run(Tenant::factory()->create(), fn () => expect(IncomingPayment::query()->count())->toBe(0)->and(BankSupplierPayout::query()->count())->toBe(0)->and(fn () => app(SupplierInvoices::class)->pay($invoice->id, 'BAM', 10_000, '2026-11-04', $this->controller))->toThrow(AuthorizationException::class));

    app(TenantModules::class)->disable('einvoice_inbound');
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->actingAs($this->controller)->get("/bank/accounts/{$this->account->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('transactions', 1)->has('supplierPayouts', 0)->where('can.supplier', false));
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $invoice->id])->assertForbidden();
});

it('keeps two payments of one invoice out in the database itself (S-1749)', function () {
    $invoice = inBill();
    $pay = fn (): IncomingPayment => IncomingPayment::query()->create(['incoming_invoice_id' => $invoice->id, 'active_key' => $invoice->id, 'amount_minor' => 10_000, 'paid_on' => '2026-11-04', 'source' => 'bank', 'recorded_by' => $this->controller->id]);
    $first = $pay();
    expect(fn () => DB::transaction($pay))->toThrow(UniqueConstraintViolationException::class);

    // Taken back, it holds no place any more, however often.
    $first->update(['active_key' => null, 'reversed_at' => now(), 'reversed_by' => $this->controller->id]);
    $pay()->update(['active_key' => null, 'reversed_at' => now(), 'reversed_by' => $this->controller->id]);
    $pay();
    expect(IncomingPayment::query()->count())->toBe(3)->and(IncomingPayment::query()->whereNotNull('active_key')->count())->toBe(1);
});

it('writes nothing about payments without a license and offers no action (S-1749)', function () {
    inBank();
    $invoice = inBill();
    $tx = inPaid('100.00', 'R-17/2026');
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $invoice->id])->assertSessionHasNoErrors();
    $open = inBill(['number' => 'R-18']);
    inPaid('100.00', 'R-18');

    // No license counts any more.
    config(['license-keys.keys' => []]);
    app()->forgetScopedInstances();
    $this->get("/bank/accounts/{$this->account->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->has('supplierPayouts', 0)->where('can.supplier', false));
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice/undo")->assertForbidden();
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $open->id])->assertForbidden();
    expect(fn () => app(SupplierInvoices::class)->pay($open->id, 'BAM', 10_000, '2026-11-04', $this->controller))->toThrow(AuthorizationException::class);
    // What is there can still be read.
    $this->get("/incoming-invoices/{$invoice->id}")->assertOk()->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.payment', 'paid')->where('canPay', false));
    $this->post('/incoming-invoices/paid', ['ids' => [$open->id], 'paid_on' => '2026-11-04'])->assertForbidden();
    expect(IncomingPayment::query()->whereNull('reversed_at')->count())->toBe(1);
});

/** The expenses of the result of the period on the overview. */
function inExpense(): int
{
    app(TenantModules::class)->enable('expenses');
    app()->forgetScopedInstances();

    return test()->get('/dashboard')->assertOk()->inertiaProps('result')['totals']['expense'];
}

it('knows the same bill by the company it was linked to and by a number written another way (S-1748)', function () {
    $typed = ['number' => 're-2026-77', 'net_minor' => 120_000, 'tax_minor' => 22_800, 'gross_minor' => 142_800];
    // The name on the e-invoice is not the one that was typed; the company in the list is the same.
    $this->post('/incoming-invoices/manual', inTyped(['supplier' => 'Subunternehmer', ...$typed]))->assertSessionHasNoErrors();
    $hand = IncomingInvoice::query()->sole();
    $this->put("/incoming-invoices/{$hand->id}/allocations", ['supplier_company_id' => $this->supplier->id, 'allocations' => []])->assertSessionHasNoErrors();
    $received = inTake(inXml());
    expect(inExpense())->toBe(120_000);
    $this->get("/incoming-invoices/{$received->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.problems', ['twin'])->where('invoice.twin', $hand->id));

    $this->post('/incoming-invoices/manual', inTyped(['supplier' => 'Subunternehmer Test GmbH', ...$typed, 'number' => 'RE - 2026-77']))->assertSessionHasErrors('twin');
});

it('counts a credit note with the number of an invoice as a bill of its own (S-1748)', function () {
    $this->post('/incoming-invoices/manual', inTyped(['number' => '17']))->assertSessionHasNoErrors();
    $invoice = IncomingInvoice::query()->sole();
    $invoice->replicate()->forceFill(['kind' => 'credit_note', 'net_minor' => -4_000, 'tax_minor' => 0, 'gross_minor' => -4_000, 'cost_minor' => -4_000])->save();
    expect(inExpense())->toBe(6_000);
    $this->get("/incoming-invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.problems', []));
});

it('counts a bill of another year with the same number as one of its own (S-1748)', function () {
    $this->travelTo('2027-03-20 09:00:00');
    $this->post('/incoming-invoices/manual', inTyped(['number' => '5', 'issue_date' => '2026-04-10', 'due_date' => null, 'net_minor' => 10_000, 'tax_minor' => 0, 'gross_minor' => 10_000]))->assertSessionHasNoErrors();
    // Another year: no question, and both count.
    $this->post('/incoming-invoices/manual', inTyped(['number' => '5', 'issue_date' => '2027-03-10', 'due_date' => null, 'net_minor' => 20_000, 'tax_minor' => 0, 'gross_minor' => 20_000]))->assertSessionHasNoErrors();
    expect(inExpense())->toBe(30_000);
});

it('counts sales tax of the United States as cost, as it is not given back (S-1748)', function () {
    $this->tenant->update(['country_code' => 'US', 'base_currency' => 'USD']);
    app()->forgetScopedInstances();
    $this->post('/incoming-invoices/manual', inTyped(['currency' => 'USD', 'net_minor' => 10_000, 'tax_minor' => 800, 'gross_minor' => 10_800]))->assertSessionHasNoErrors();
    expect(IncomingInvoice::query()->sole()->cost_minor)->toBe(10_800);
});

it('does not reject an invoice that is paid (S-1749)', function () {
    $invoice = inBill();
    $this->post('/incoming-invoices/paid', ['ids' => [$invoice->id], 'paid_on' => '2026-11-04'])->assertSessionHasNoErrors();
    $this->post("/incoming-invoices/{$invoice->id}/reject", ['reason' => 'Not ours'])->assertSessionHasErrors(['reason' => __('einvoice_inbound:errors.paid')]);
    expect($invoice->refresh()->status)->toBe('received');
    $this->post("/incoming-invoices/{$invoice->id}/paid/undo")->assertSessionHasNoErrors();
    $this->post("/incoming-invoices/{$invoice->id}/reject", ['reason' => 'Not ours'])->assertSessionHasNoErrors();
    expect($invoice->refresh()->status)->toBe('rejected');
});

it('tells the VAT ID from the customer list only to who may see customers (S-1748)', function () {
    $this->post('/incoming-invoices/manual', inTyped(['supplier' => 'Subunternehmer Test GmbH']))->assertSessionHasNoErrors();
    $typed = IncomingInvoice::query()->sole();
    $received = inTake(inXml());
    $vat = fn (IncomingInvoice $i): string => $this->get("/incoming-invoices/{$i->id}")->assertOk()->inertiaProps('invoice.seller.vat_id');
    expect($vat($typed))->toBe('DE123456789')->and($typed->supplier_key)->toBe('DE123456789');
    $api = function (array $scopes) use ($typed): string {
        $secret = app(ApiTokens::class)->create(inUser('admin'), 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret)->getJson("/api/v1/incoming-invoices/{$typed->id}")->assertOk()->json('seller.vat_id');
    };
    expect($api(['einvoice_inbound:read']))->toBe('')->and($api(['einvoice_inbound:read', 'crm:read']))->toBe('DE123456789');

    app(RoleManager::class)->revokePermissions(Role::query()->where('key', 'controller')->firstOrFail(), ['crm.view']);
    app()->forgetScopedInstances();
    app('auth')->forgetGuards();
    $this->flushHeaders()->actingAs($this->controller->fresh());
    // The one printed on an e-invoice is part of that invoice.
    expect($vat($typed))->toBe('')->and($vat($received))->toBe('DE123456789');
});

it('marks an invoice paid by hand with day and note, and opens it again (S-1754)', function () {
    inBank();
    $invoice = inBill();
    $tx = inPaid('100.00', 'R-17/2026');
    $before = inExpense();
    $proposals = fn (): array => $this->get("/bank/accounts/{$this->account->id}")->inertiaProps('supplierPayouts');
    $this->get('/incoming-invoices?open=1')->assertInertia(fn (AssertableInertia $p) => $p->where('canPay', true)->where('open', true)->has('invoices', 1));

    $this->post('/incoming-invoices/paid', ['ids' => [$invoice->id], 'paid_on' => '2026-11-03', 'note' => 'cash'])->assertSessionHasNoErrors();
    $payment = IncomingPayment::query()->sole();
    expect([$payment->amount_minor, $payment->paid_on->toDateString(), $payment->source, $payment->note])->toBe([10_000, '2026-11-03', 'manual', 'cash'])
        ->and(DB::table('incoming_invoice_payments')->value('note'))->not->toContain('cash')
        ->and(AuditEntry::query()->where('action', 'einvoice_inbound.paid')->sole()->contextData())->toEqual(['number' => 'R-17/2026', 'payment' => $payment->id, 'amount_minor' => 10_000, 'currency' => 'BAM', 'paid_on' => '2026-11-03', 'source' => 'manual'])
        ->and($proposals())->toBe([])->and(inExpense())->toBe($before);
    $this->get("/incoming-invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.payment', 'paid')->where('invoice.paid_on', '2026-11-03')->where('invoice.payment_note', 'cash')->where('invoice.paid_by_hand', true)->where('canPay', true));
    $this->get('/incoming-invoices?open=1')->assertInertia(fn (AssertableInertia $p) => $p->has('invoices', 0));
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $invoice->id])->assertSessionHasErrors('invoice_id');

    $this->post("/incoming-invoices/{$invoice->id}/paid/undo")->assertSessionHasNoErrors();
    $this->post("/incoming-invoices/{$invoice->id}/paid/undo")->assertSessionHasErrors('payment');
    expect($payment->refresh()->reversed_at)->not->toBeNull()->and($payment->active_key)->toBeNull()->and($proposals())->toHaveCount(1);
    $this->get("/incoming-invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.payment', 'open')->where('invoice.payment_note', null));
});

it('marks several paid at once, or none when one of them cannot be (S-1754)', function () {
    $ids = array_map(fn (int $n): string => inBill(['number' => "OLD-{$n}"])->id, range(1, 12));
    $rejected = inBill(['number' => 'NO']);
    app(IncomingInvoices::class)->reject($rejected, 'Not ours', $this->controller);

    $this->post('/incoming-invoices/paid', ['ids' => [...$ids, $rejected->id], 'paid_on' => '2026-11-04'])->assertSessionHasErrors(['ids' => __('einvoice_inbound:errors.not_open', ['number' => 'NO'])]);
    expect(IncomingPayment::query()->count())->toBe(0);
    $this->post('/incoming-invoices/paid', ['ids' => $ids, 'paid_on' => '2026-11-04'])->assertSessionHasNoErrors();
    expect(IncomingPayment::query()->whereNotNull('active_key')->count())->toBe(12);
    // A second time none of them.
    $this->post('/incoming-invoices/paid', ['ids' => [$ids[0]], 'paid_on' => '2026-11-04'])->assertSessionHasErrors('ids');
    expect(IncomingPayment::query()->count())->toBe(12);
});

it('takes no day in the future of the company, no missing day, no empty choice and no long note (S-1754)', function (array $wrong, string $field) {
    // Already the 6th in Berlin, still the 5th in UTC.
    $this->travelTo('2026-11-05 23:30:00');
    $invoice = inBill();
    $this->post('/incoming-invoices/paid', ['ids' => [$invoice->id], 'paid_on' => '2026-11-06', ...$wrong])->assertSessionHasErrors($field);
    expect(IncomingPayment::query()->count())->toBe(0);
    $this->post('/incoming-invoices/paid', ['ids' => [$invoice->id], 'paid_on' => '2026-11-06'])->assertSessionHasNoErrors();
})->with([
    'tomorrow' => [['paid_on' => '2026-11-07'], 'paid_on'],
    'no day' => [['paid_on' => null], 'paid_on'],
    'nothing chosen' => [['ids' => []], 'ids'],
    'a long note' => [['note' => str_repeat('x', 121)], 'note'],
]);

it('leaves what the bank paid to the bank (S-1754)', function () {
    inBank();
    $invoice = inBill();
    $tx = inPaid('100.00', 'R-17/2026');
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $invoice->id])->assertSessionHasNoErrors();

    $this->post('/incoming-invoices/paid', ['ids' => [$invoice->id], 'paid_on' => '2026-11-04'])->assertSessionHasErrors('ids');
    $this->post("/incoming-invoices/{$invoice->id}/paid/undo")->assertSessionHasErrors(['payment' => __('einvoice_inbound:errors.paid_by_bank')]);
    $this->get("/incoming-invoices/{$invoice->id}")->assertInertia(fn (AssertableInertia $p) => $p->where('invoice.payment', 'paid')->where('invoice.paid_by_hand', false));
    expect(IncomingPayment::query()->sole()->reversed_at)->toBeNull()->and($tx->fresh()->status)->toBe('matched');
});

it('marks paid only with the right and the scope, and never for another company (S-1754)', function () {
    $invoice = inBill();
    $data = ['ids' => [$invoice->id], 'paid_on' => '2026-11-04'];
    $this->actingAs(inUser('tax_adviser'))->get('/incoming-invoices')->assertInertia(fn (AssertableInertia $p) => $p->where('canPay', false));
    $this->post('/incoming-invoices/paid', $data)->assertForbidden();
    $this->post("/incoming-invoices/{$invoice->id}/paid/undo")->assertForbidden();

    $admin = inUser('admin');
    $api = function (array $scopes) use ($admin) {
        $secret = app(ApiTokens::class)->create($admin, 't', $scopes, 30)['secret'];
        app('auth')->forgetGuards();

        return $this->withToken($secret);
    };
    $api(['einvoice_inbound:read'])->postJson('/api/v1/incoming-invoices/paid', $data)->assertForbidden();
    $this->postJson("/api/v1/incoming-invoices/{$invoice->id}/paid/undo")->assertForbidden();
    $api(['einvoice_inbound:read', 'einvoice_inbound:write'])->postJson('/api/v1/incoming-invoices/paid', [...$data, 'note' => 'card'])->assertOk()->assertExactJson(['paid' => 1]);
    $this->getJson("/api/v1/incoming-invoices/{$invoice->id}")->assertJsonPath('payment_note', 'card')->assertJsonPath('paid_by_hand', true);
    $this->getJson('/api/v1/incoming-invoices?open=1')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/v1/incoming-invoices/{$invoice->id}/paid/undo")->assertOk()->assertExactJson(['payment' => 'open']);

    app(TenantContext::class)->run(Tenant::factory()->create(), function () use ($invoice): void {
        app(TenantModules::class)->enable('invoices');
        app()->forgetScopedInstances();
        app(TenantModules::class)->enable('einvoice_inbound');
        app()->forgetScopedInstances();
        // The right in the own company is there: the refusal is about the invoice.
        $stranger = inUser('admin');
        $payments = app(PaidInvoices::class);
        expect($payments->writable($stranger))->toBeTrue()
            ->and(fn () => $payments->mark([$invoice->id], '2026-11-04', null, $stranger))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $payments->unmark($invoice->id, $stranger))->toThrow(ModelNotFoundException::class);
    });
    expect(IncomingPayment::query()->whereNotNull('active_key')->count())->toBe(0);
});

it('counts one bill once however its copies are found and in whatever order they came (S-1748)', function (array $order) {
    $make = [
        // The e-invoice names a VAT ID and is linked to nobody.
        'A' => fn (): IncomingInvoice => inTake(str_replace('DE123456789', 'DE111111125', inXml())),
        // The same VAT ID, linked by a person to the company in the list.
        'B' => function (): IncomingInvoice {
            $invoice = inTake(str_replace(['DE123456789', 'Thank you'], ['DE111111125', 'Copy'], inXml()));
            $this->put("/incoming-invoices/{$invoice->id}/allocations", ['supplier_company_id' => $this->supplier->id, 'allocations' => []])->assertSessionHasNoErrors();

            return $invoice;
        },
        // Typed under another name, linked to the same company: nothing in common with the first.
        'C' => function (): IncomingInvoice {
            $invoice = inBill(['supplier' => 'Short name', 'number' => 'RE-2026-77', 'currency' => 'EUR', 'net_minor' => 120_000, 'tax_minor' => 22_800, 'gross_minor' => 142_800]);
            $this->put("/incoming-invoices/{$invoice->id}/allocations", ['supplier_company_id' => $this->supplier->id, 'allocations' => []])->assertSessionHasNoErrors();

            return $invoice;
        },
    ];
    $this->supplier->update(['name' => 'Somebody Else']);
    $copies = [];
    foreach ($order as $name) {
        $copies[$name] = $make[$name]();
    }
    expect(inExpense())->toBe(120_000);
    // The warning follows the same rule: the first of the others is named on each.
    foreach ($copies as $name => $copy) {
        $others = array_values(array_diff($order, [$name]));
        expect($this->get("/incoming-invoices/{$copy->id}")->inertiaProps('invoice.twin'))->toBe($copies[$others[0]]->id);
    }
})->with([[['A', 'B', 'C']], [['A', 'C', 'B']], [['C', 'A', 'B']]]);

it('does not join two suppliers with different VAT IDs by a name alone (S-1748)', function (bool $first) {
    $this->supplier->update(['name' => 'Somebody Else']);
    $typed = fn () => inBill(['supplier' => 'Subunternehmer Test GmbH', 'number' => 'RE-2026-77', 'currency' => 'EUR', 'net_minor' => 120_000, 'tax_minor' => 22_800, 'gross_minor' => 142_800]);
    if ($first) {
        $typed();
    }
    foreach (['DE111111125', 'DE222222220'] as $vat) {
        inTake(str_replace('DE123456789', $vat, inXml()));
    }
    if (! $first) {
        $typed();
    }
    expect(inExpense())->toBe(240_000);
})->with([true, false]);

it('reads all invoices under their locks before it writes the first payment (S-1754)', function () {
    $ids = array_map(fn (int $n): string => inBill(['number' => "OLD-{$n}"])->id, range(1, 3));
    DB::enableQueryLog();
    app(PaidInvoices::class)->mark($ids, '2026-11-04', null, $this->controller);
    $queries = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();
    $at = fn (string $start): array => array_keys(array_filter($queries, fn (string $q): bool => str_starts_with(str_replace('`', '"', $q), $start)));

    // The audit log locks its chain with the first entry: nothing may be waited for after that.
    expect($at('insert into "incoming_invoice_payments"'))->toHaveCount(3)->and(max($at('select * from "incoming_invoices"')))->toBeLessThan(min($at('insert into "incoming_invoice_payments"')));
});

it('answers as paid already when another payment came first, and writes nothing of the others (S-1749, S-1754)', function () {
    inBank();
    $bills = [inBill(['number' => 'R-1']), inBill(['number' => 'R-2'])];
    $tx = inPaid('100.00', 'R-2');
    // Another connection was faster: seen only by the unique key.
    $faster = false;
    IncomingPayment::creating(function (IncomingPayment $p) use ($bills, &$faster): void {
        if ($p->incoming_invoice_id === $bills[1]->id && ! $faster) {
            $faster = true;
            IncomingPayment::query()->create(['incoming_invoice_id' => $p->incoming_invoice_id, 'active_key' => $p->active_key, 'amount_minor' => 1, 'paid_on' => '2026-11-01', 'source' => 'manual', 'recorded_by' => $p->recorded_by]);
            $faster = false;
        }
    });
    $this->post('/incoming-invoices/paid', ['ids' => array_column($bills, 'id'), 'paid_on' => '2026-11-04'])->assertSessionHasErrors('ids');
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $bills[1]->id])->assertSessionHasErrors('invoice_id');

    expect(IncomingPayment::query()->count())->toBe(0)->and(BankSupplierPayout::query()->count())->toBe(0)->and($tx->fresh()->status)->toBe('open')
        ->and(AuditEntry::query()->where('action', 'einvoice_inbound.paid')->count())->toBe(0);
});

it('lists the open ones behind three hundred that were paid in advance (S-1754)', function () {
    $prepaid = inTake(str_replace('<ram:DuePayableAmount>1428.00', '<ram:TotalPrepaidAmount>1428.00</ram:TotalPrepaidAmount><ram:DuePayableAmount>0.00', inXml()));
    $row = (array) DB::table('incoming_invoices')->where('id', $prepaid->id)->first();
    foreach (array_chunk(range(1, 300), 50) as $part) {
        DB::table('incoming_invoices')->insert(array_map(fn (int $n): array => [...$row, 'id' => strtolower((string) Str::ulid()), 'number' => "PRE-{$n}", 'original_sha256' => hash('sha256', (string) $n)], $part));
    }
    inBill(['number' => 'OLD', 'issue_date' => '2026-01-05', 'due_date' => null]);

    $this->get('/incoming-invoices?open=1')->assertInertia(fn (AssertableInertia $p) => $p->has('invoices', 1)->where('invoices.0.number', 'OLD'));
    $this->get('/incoming-invoices')->assertInertia(fn (AssertableInertia $p) => $p->has('invoices', 300));
});

it('proposes no bank payment for a bill of which another copy is paid, and names the paid one (S-1749)', function () {
    inBank();
    $first = inBill();
    $copy = inBill(['number' => 'r-17 / 2026']);
    $tx = inPaid('100.00', 'R-17/2026 r-17 / 2026');
    $proposed = fn (): array => array_column($this->get("/bank/accounts/{$this->account->id}")->inertiaProps('supplierPayouts'), 'invoice_id');
    $shown = fn (IncomingInvoice $i): array => $this->get("/incoming-invoices/{$i->id}")->inertiaProps('invoice');
    expect($shown($copy)['problems'])->toBe(['twin']);

    $this->post('/incoming-invoices/paid', ['ids' => [$first->id], 'paid_on' => '2026-11-04'])->assertSessionHasNoErrors();
    expect($proposed())->toBe([])->and($shown($copy)['problems'])->toBe(['twin', 'twin_paid'])->and($shown($copy)['twin_paid'])->toBe(['id' => $first->id, 'number' => 'R-17/2026'])
        ->and($shown($first)['problems'])->toBe(['twin']);
    $this->post("/bank/transactions/{$tx->id}/supplier-invoice", ['invoice_id' => $copy->id])->assertSessionHasErrors('invoice_id');
    expect(fn () => app(SupplierInvoices::class)->pay($copy->id, 'BAM', 10_000, '2026-11-04', $this->controller))->toThrow(ValidationException::class);

    // By hand it stays possible: the page has said it.
    $this->post('/incoming-invoices/paid', ['ids' => [$copy->id], 'paid_on' => '2026-11-04'])->assertSessionHasNoErrors();
    foreach ([$copy, $first] as $i) {
        $this->post("/incoming-invoices/{$i->id}/paid/undo")->assertSessionHasNoErrors();
    }
    // With the copy rejected, the bill is proposed again.
    app(IncomingInvoices::class)->reject($copy, 'Twice', $this->controller);
    expect($proposed())->toBe([$first->id]);
});
