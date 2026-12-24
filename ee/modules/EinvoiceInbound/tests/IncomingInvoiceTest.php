<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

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
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Inertia\Testing\AssertableInertia;
use Modules\Crm\Domain\Companies;
use Modules\EinvoiceInbound\Domain\Imap;
use Modules\EinvoiceInbound\Domain\ImapServer;
use Modules\EinvoiceInbound\Domain\IncomingAllocation;
use Modules\EinvoiceInbound\Domain\IncomingInvoice;
use Modules\EinvoiceInbound\Domain\IncomingInvoices;
use Modules\EinvoiceInbound\Domain\IncomingMail;
use Modules\EinvoiceInbound\Domain\InvoiceReader;
use Modules\EinvoiceInbound\Domain\Mailbox;
use Modules\EinvoiceInbound\Domain\Mailboxes;
use Modules\EinvoiceInbound\Domain\MailboxUnreachable;
use Modules\EinvoiceInbound\Domain\MailMessage;
use Modules\EinvoiceInbound\Domain\Unreadable;
use Modules\Invoices\Domain\EInvoice;
use Modules\Projects\Domain\Project;
use Modules\Projects\Domain\WorkBreakdown;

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
