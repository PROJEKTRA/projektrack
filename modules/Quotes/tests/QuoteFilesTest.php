<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Files\MalwareScan;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Contracts\ProspectErased;
use Modules\Crm\Domain\Companies;
use Modules\Quotes\Domain\EraseProspectQuotes;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\QuoteDoc;
use Modules\Quotes\Domain\QuoteFile;
use Modules\Quotes\Domain\QuoteMail;

/* S-1835: files that go out with a quote. */
beforeEach(function () {
    config(['queue.default' => 'sync']);
    Storage::fake(config()->string('uploads.disk', 'local'));
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('quotes');
    $this->admin = qfUser('admin');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->company = app(Companies::class)->create([
        'company' => ['name' => 'Customer One', 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
    ], $this->admin);
    $this->actingAs($this->admin);
    $this->post('/quotes', ['company_id' => $this->company->id, 'title' => 'Rollout'])->assertSessionHasNoErrors();
    $this->quote = Quote::query()->sole();
    qfSave();
});

function qfUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());

    return $user;
}

function qfSave(): void
{
    test()->put('/quotes/'.test()->quote->id, ['title' => 'Rollout', 'valid_until' => '2026-12-05', 'discount' => '0', 'intro' => '', 'closing' => '', 'lines' => [['id' => null, 'kind' => 'fixed', 'job_role_id' => null, 'description' => 'Work', 'quantity' => '1', 'unit' => 'flat', 'unit_price' => '100', 'unit_cost' => null, 'discount' => '0', 'rate_class' => 'standard', 'choice' => 'included']]])->assertSessionHasNoErrors()->assertRedirect();
}

function qfAdd(string $name = 'drawing.csv', string $text = 'a;b'): QuoteFile
{
    test()->post('/quotes/'.test()->quote->id.'/attachments', ['file' => UploadedFile::fake()->createWithContent($name, $text)])->assertSessionHasNoErrors()->assertRedirect();

    return QuoteFile::query()->orderByDesc('position')->firstOrFail();
}

/** @param list<string> $to */
function qfSend(array $to = [], array $with = []): void
{
    test()->post('/quotes/'.test()->quote->id.'/send', ['seen' => test()->get('/quotes/'.test()->quote->id)->inertiaProps('version.seen'), 'recipients' => $to, ...$with])->assertSessionHasNoErrors()->assertRedirect();
}

/** @return list<string> the names on the page of the quote */
function qfNames(string $query = ''): array
{
    return array_column(test()->actingAs(test()->admin)->get('/quotes/'.test()->quote->id.$query)->assertOk()->inertiaProps('version.files'), 'name');
}

function qfLink(): string
{
    test()->actingAs(test()->admin)->post('/quotes/'.test()->quote->id.'/link')->assertSessionHasNoErrors();
    $path = (string) parse_url((string) session('quote_link'), PHP_URL_PATH);
    auth()->logout();

    return $path;
}

/** @return array<string, list<string>> the names of what each address got, without the quote itself */
function qfMailed(): array
{
    $mails = [];
    Notification::assertSentOnDemand(QuoteMail::class, function (QuoteMail $mail, array $channels, object $to) use (&$mails): bool {
        $message = $mail->toMail($to);
        $mails[$to->routes['mail']] = [...array_slice(array_column($message->rawAttachments, 'name'), 1), ...array_filter([...$message->introLines, ...$message->outroLines], fn (mixed $l): bool => str_contains((string) $l, 'too large'))];

        return true;
    });

    return $mails;
}

it('adds, orders and removes files of a draft', function () {
    $first = qfAdd('drawing.csv');
    $second = qfAdd('terms.txt', 'Terms');
    expect(qfNames())->toBe(['drawing.csv', 'terms.txt']);
    $this->put("/quotes/{$this->quote->id}/attachments", ['files' => [$second->id, $first->id]])->assertSessionHasNoErrors();
    expect(qfNames())->toBe(['terms.txt', 'drawing.csv']);
    expect(AuditEntry::query()->where('action', 'like', 'quotes.file%')->orderBy('seq')->get()->map(fn (AuditEntry $e): array => [$e->action, $e->contextData()['file'] ?? null])->all())
        ->toBe([['quotes.file_added', $first->file_id], ['quotes.file_added', $second->file_id], ['quotes.files_ordered', null]]);
    // Every file is named, no other one, none twice.
    foreach ([[$first->id], [$first->id, $first->id], [$first->id, $this->quote->id]] as $wrong) {
        $this->put("/quotes/{$this->quote->id}/attachments", ['files' => $wrong])->assertSessionHasErrors();
    }
    $this->get("/quotes/{$this->quote->id}/attachments/{$second->id}")->assertOk()->assertDownload('terms.txt');
    $key = $second->file->storage_key;
    $this->delete("/quotes/{$this->quote->id}/attachments/{$second->id}")->assertRedirect();
    expect(qfNames())->toBe(['drawing.csv'])->and(Storage::disk($first->file->disk)->exists($key))->toBeFalse()->and(StoredFile::query()->count())->toBe(1);
});

it('takes at most ten files and only the kinds the company allows', function () {
    $this->post("/quotes/{$this->quote->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('page.html', '<html></html>')])->assertSessionHasErrors('file');
    foreach (range(1, 10) as $n) {
        qfAdd("f{$n}.csv", "a;{$n}");
    }
    $this->post("/quotes/{$this->quote->id}/attachments", ['file' => UploadedFile::fake()->createWithContent('f11.csv', 'a;11')])->assertSessionHasErrors('file');
    expect(QuoteFile::query()->count())->toBe(10)->and(StoredFile::query()->count())->toBe(10);
});

it('lets only who writes quotes change them, and only who sees quotes open them', function () {
    $file = qfAdd();
    $role = Role::query()->create(['key' => 'reads', 'name' => 'Reads', 'user_type' => 'full'])->refresh();
    app(RoleManager::class)->grant($role, ['quotes.view'], null);
    $reader = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($reader, $role);
    app()->forgetScopedInstances();
    $url = "/quotes/{$this->quote->id}/attachments";
    $this->actingAs($reader->fresh())->get("{$url}/{$file->id}")->assertOk();
    $this->post($url, ['file' => UploadedFile::fake()->createWithContent('x.csv', 'a')])->assertForbidden();
    $this->put($url, ['files' => [$file->id]])->assertForbidden();
    $this->delete("{$url}/{$file->id}")->assertForbidden();
    app()->forgetScopedInstances();
    $this->actingAs(User::factory()->create())->get("{$url}/{$file->id}")->assertForbidden();
    // Not through another quote.
    app()->forgetScopedInstances();
    $this->actingAs($this->admin)->post('/quotes', ['company_id' => $this->company->id, 'title' => 'Other']);
    $other = Quote::query()->where('title', 'Other')->sole();
    $this->get("/quotes/{$other->id}/attachments/{$file->id}")->assertNotFound();
    $this->delete("/quotes/{$other->id}/attachments/{$file->id}")->assertNotFound();
});

it('mails the files, offers them by the link and names them on the documents', function () {
    Notification::fake();
    qfAdd('drawing.csv', 'a;b');
    qfAdd('terms.txt', 'Terms');
    qfSend(['buyer@customer.test'], ['cc' => ['copy@customer.test']]);
    expect(qfMailed())->toBe(['buyer@customer.test' => ['drawing.csv', 'terms.txt'], 'copy@customer.test' => ['drawing.csv', 'terms.txt']]);

    $html = '';
    View::composer('quotes::quote', function ($view) use (&$html): void {
        $html = json_encode($view->getData()['q']['files'] ?? null);
    });
    $this->get("/quotes/{$this->quote->id}/pdf")->assertOk();
    expect($html)->toContain('drawing.csv')->toContain('terms.txt');
    $word = tempnam(sys_get_temp_dir(), 'q');
    file_put_contents($word, app(QuoteDoc::class)->render($this->quote->latest()));
    $zip = new ZipArchive;
    $zip->open($word);
    expect((string) $zip->getFromName('word/document.xml'))->toContain('Attached files')->toContain('terms.txt');
    $zip->close();

    $path = qfLink();
    $page = $this->get($path)->assertOk()->inertiaProps('files');
    expect($page['title'])->toBe('Attached files')->and(array_column($page['rows'], 'name', 'n'))->toBe([1 => 'drawing.csv', 2 => 'terms.txt']);
    $answer = $this->get("{$path}/file?n=2")->assertOk()->assertDownload('terms.txt');
    expect($answer->streamedContent())->toBe('Terms')->and($answer->headers->get('Content-Security-Policy'))->toContain('sandbox');
    foreach (['', '?n=0', '?n=3', '?n=-1', '?n=x'] as $wrong) {
        $this->get("{$path}/file{$wrong}")->assertNotFound();
    }
    // Ended, the link opens nothing any more.
    $this->actingAs($this->admin)->delete("/quotes/{$this->quote->id}/links");
    auth()->logout();
    $this->get("{$path}/file?n=1")->assertNotFound();
});

it('seals them with the version; the next one takes them along and may change them', function () {
    $file = qfAdd('drawing.csv');
    qfSend();
    $url = "/quotes/{$this->quote->id}/attachments";
    $this->post($url, ['file' => UploadedFile::fake()->createWithContent('late.csv', 'a')])->assertSessionHasErrors('file');
    $this->put($url, ['files' => [$file->id]])->assertSessionHasErrors('file');
    $this->delete("{$url}/{$file->id}")->assertSessionHasErrors('file');
    expect(fn () => $file->delete())->toThrow(LogicException::class)->and(StoredFile::query()->count())->toBe(1);
    $old = qfLink();

    $this->actingAs($this->admin);
    qfSave();
    expect(qfNames())->toBe(['drawing.csv']);
    $carried = QuoteFile::query()->whereKeyNot($file->id)->sole();
    $this->delete("{$url}/{$carried->id}")->assertSessionHasNoErrors();
    qfAdd('new.csv');
    // The version before keeps its own, also the bytes.
    expect(qfNames())->toBe(['new.csv'])->and(qfNames('?version=1'))->toBe(['drawing.csv']);
    $this->get("{$url}/{$file->id}")->assertOk();
    // A draft that is thrown away takes only its own files with it.
    $this->delete("/quotes/{$this->quote->id}")->assertRedirect();
    expect(StoredFile::query()->pluck('original_name')->all())->toBe(['drawing.csv']);
    auth()->logout();
    $this->get("{$old}/file?n=1")->assertOk();
});

it('refuses to send what changed since the person looked', function () {
    $seen = $this->get("/quotes/{$this->quote->id}")->inertiaProps('version.seen');
    qfAdd();
    $this->post("/quotes/{$this->quote->id}/send", ['seen' => $seen])->assertSessionHasErrors('quote');
});

it('mails only the link when the files are larger than ten MB together', function () {
    Notification::fake();
    qfAdd('a.csv', str_repeat('a', 6 * 1024 * 1024));
    qfAdd('b.csv', str_repeat('b', 6 * 1024 * 1024));
    qfSend(['buyer@customer.test'], ['bcc' => ['copy@customer.test']]);
    expect(qfMailed())->toBe([
        'buyer@customer.test' => ['The files are too large for an email. You find them on the page of the quote.'],
        'copy@customer.test' => ['The files named on the quote are too large for an email and are not attached.'],
    ])->and($this->get(qfLink())->inertiaProps('files.rows'))->toHaveCount(2);
});

it('neither sends nor offers a file the virus scan found infected, or one that was changed', function () {
    $file = qfAdd('bad.csv');
    qfAdd('good.csv', 'good');
    $file->file->update(['scan_status' => 'infected']);
    $this->post("/quotes/{$this->quote->id}/send", ['seen' => $this->get("/quotes/{$this->quote->id}")->inertiaProps('version.seen')])->assertSessionHasErrors('quote');
    $file->file->update(['scan_status' => 'clean']);
    qfSend();
    $file->file->update(['scan_status' => 'infected']);
    $path = qfLink();
    expect(array_column($this->get($path)->inertiaProps('files.rows'), 'name', 'n'))->toBe([2 => 'good.csv']);
    $this->get("{$path}/file?n=1")->assertNotFound();
    $good = StoredFile::query()->where('original_name', 'good.csv')->sole();
    Storage::disk($good->disk)->put($good->storage_key, 'other');
    $this->get("{$path}/file?n=2")->assertNotFound();
    Notification::fake();
    $this->actingAs($this->admin);
    qfSend(['buyer@customer.test']);
    expect(qfMailed())->toBe(['buyer@customer.test' => []]);
    // The next version starts without the infected one.
    qfSave();
    expect(qfNames())->toBe(['good.csv']);
    $this->get("/quotes/{$this->quote->id}/attachments/{$file->id}")->assertForbidden();
});

it('takes the files of drafts along when a prospect is erased', function () {
    qfAdd('sent.csv');
    qfSend();
    qfSave();
    qfAdd('draft.csv');
    app(EraseProspectQuotes::class)->handle(new ProspectErased($this->company->id, $this->admin));
    expect(StoredFile::query()->pluck('original_name')->all())->toBe(['sent.csv']);
});

it('does the same over the API', function () {
    app(RoleManager::class)->grant(Role::query()->where('key', 'admin')->firstOrFail(), ['core.api_tokens.manage'], null);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->admin->fresh(), ['quotes:read', 'quotes:write']);
    $url = "/api/v1/quotes/{$this->quote->id}/attachments";
    $one = $this->post($url, ['file' => UploadedFile::fake()->createWithContent('one.csv', 'a;b')], ['Accept' => 'application/json'])->assertCreated()->json('id');
    $two = $this->post($url, ['file' => UploadedFile::fake()->createWithContent('two.csv', 'c;d')], ['Accept' => 'application/json'])->assertCreated()->json('id');
    $this->putJson($url, ['files' => [$two, $one]])->assertOk()->assertJsonPath('data.0.name', 'two.csv');
    $this->get("{$url}/{$one}")->assertOk()->assertDownload('one.csv');
    $this->deleteJson("{$url}/{$two}")->assertOk();
    $this->getJson($url)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0', ['id' => $one, 'name' => 'one.csv', 'bytes' => 3, 'infected' => false]);
    app()->forgetScopedInstances();
    Sanctum::actingAs($this->admin->fresh(), ['quotes:read']);
    $this->deleteJson("{$url}/{$one}")->assertForbidden();
});

it('keeps in the audit log that a file was refused as malware, once, although the change was taken back', function (bool $json) {
    [$ours, $theirs] = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    fwrite($theirs, "stream: Win.Test.Synthetic FOUND\0");
    stream_socket_shutdown($theirs, STREAM_SHUT_WR);
    app()->bind(MalwareScan::class, fn (): MalwareScan => new MalwareScan('unix:///fake', 5, fn () => $ours));
    $url = "/quotes/{$this->quote->id}/attachments";
    $file = ['file' => UploadedFile::fake()->createWithContent('bad.csv', 'a;b')];
    $json ? $this->post($url, $file, ['Accept' => 'application/json'])->assertUnprocessable() : $this->post($url, $file)->assertSessionHasErrors('file');

    $entry = AuditEntry::query()->where('action', 'files.refused')->sole();
    expect($entry->actor_id)->toBe($this->admin->id)->and(json_encode($entry->context))->toContain('infected')->not->toContain('bad.csv')
        ->and(QuoteFile::query()->exists())->toBeFalse();
})->with(['page' => false, 'json' => true]);
