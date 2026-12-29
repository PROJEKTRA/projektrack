<?php

// Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
// SPDX-License-Identifier: AGPL-3.0-only

use App\Authorization\RoleManager;
use App\Models\AuditEntry;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Modules\Crm\Domain\Companies;
use Modules\Crm\Domain\Company;
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Invoices\Domain\CustomerLook;
use Modules\Invoices\Domain\DocumentLook;
use Modules\Invoices\Domain\DocumentLooks;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\Invoices;
use Modules\Quotes\Domain\Quotes;

/*
 * Looks of documents with a name, for customers and single drafts (S-1853).
 */
beforeEach(function () {
    config(['queue.default' => 'sync']);
    $this->travelTo('2026-11-05 09:00:00');
    $this->tenant->update(['country_code' => 'DE', 'base_currency' => 'EUR', 'timezone' => 'Europe/Berlin']);
    app(TenantModules::class)->enable('quotes');
    $this->admin = dlUser('admin');
    app(Settings::class)->save('invoices', ['legal_name' => 'Synthetic Seller GmbH', 'street' => 'Teststr. 1', 'postal_code' => '70173', 'city' => 'Stuttgart', 'tax_number' => '99/999/99999', 'vat_id' => 'DE999999999', 'vat_status' => 'registered', 'bank' => 'Test Bank', 'iban' => 'DE89 3704 0044 0532 0130 00', 'bic' => 'TESTDEXX', 'contact' => 'billing@example.test', 'contact_name' => 'Test Contact', 'contact_phone' => '+49 000 0000', 'contact_email' => 'billing@example.test', 'legal_texts_confirmed' => true], $this->admin);
    app()->forgetScopedInstances();
    $this->company = dlCompany('Customer One');
    $this->actingAs($this->admin)->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
});

function dlUser(string $role): User
{
    $user = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($user, Role::query()->where('key', $role)->firstOrFail());
    app()->forgetScopedInstances();

    return $user;
}

function dlCompany(string $name): Company
{
    $company = app(Companies::class)->create([
        'company' => ['name' => $name, 'kind' => 'customer', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'],
        'tax' => ['tax_status' => 'domestic', 'country_code' => 'DE', 'vat_id' => null],
        'address' => ['line1' => 'Weg 2', 'city' => 'Ort', 'postal_code' => '10000', 'country_code' => 'DE'],
    ], test()->admin);
    $company->contacts()->create(['last_name' => 'Buyer', 'email' => 'buyer@customer.test', 'email_normalized' => 'buyer@customer.test']);

    return $company;
}

/** @param array<string, mixed> $options */
function dlLook(string $name, array $options = []): DocumentLook
{
    return app(DocumentLooks::class)->save(null, $name, ['layout' => 'modern', ...$options], test()->admin);
}

function dlDraft(?Company $company = null): Invoice
{
    return app(Invoices::class)->draft(($company ?? test()->company)->id, '2026-10-01', '2026-10-31', [['description' => 'Work', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '100', 'rate_class' => 'standard']], test()->admin);
}

/** @return array<string, mixed> */
function dlDesign(Invoice $draft): array
{
    app()->forgetScopedInstances();

    return app(Invoices::class)->draftContent($draft->refresh())['design'];
}

it('takes the look of the draft, else of the customer, else of the company', function () {
    $draft = dlDraft();
    $company = dlDesign($draft);
    $studio = dlLook('Studio', ['color' => '#112233', 'font' => 'serif']);
    $other = dlLook('Other', ['layout' => 'classic', 'color' => '#445566']);
    expect(dlDesign($draft))->toEqual($company);

    $this->put("/invoices/looks/customers/{$this->company->id}", ['look' => $studio->id])->assertRedirect("/crm/companies/{$this->company->id}")->assertSessionHasNoErrors();
    expect(dlDesign($draft))->toMatchArray(['layout' => 'modern', 'accent' => '#112233', 'font' => 'serif']);

    $this->put("/invoices/{$draft->id}/look", ['look' => $other->id])->assertRedirect("/invoices/{$draft->id}")->assertSessionHasNoErrors();
    expect(dlDesign($draft))->toMatchArray(['layout' => 'classic', 'accent' => '#445566'])
        ->and(dlDesign(dlDraft(dlCompany('Customer Two'))))->toEqual($company);

    // Back again, step by step.
    $this->put("/invoices/{$draft->id}/look", ['look' => null])->assertSessionHasNoErrors();
    expect(dlDesign($draft)['accent'])->toBe('#112233');
    $this->put("/invoices/looks/customers/{$this->company->id}", ['look' => null])->assertSessionHasNoErrors();
    expect(dlDesign($draft))->toEqual($company)
        ->and(AuditEntry::query()->whereIn('action', ['invoices.customer_look_changed', 'invoices.look_changed'])->orderBy('seq')->get()->map(fn (AuditEntry $e): array => [$e->contextData()['from'], $e->contextData()['to']])->all())->toEqual([[null, $studio->id], [null, $other->id], [$other->id, null], [$studio->id, null]]);
});

it('changes nothing but the look', function () {
    $draft = dlDraft();
    $before = app(Invoices::class)->draftContent($draft);
    dlLook('Studio', ['color' => '#112233', 'header_line' => 'Studio North', 'footer_line' => 'Thank you', 'size' => 'large']);
    $this->put("/invoices/{$draft->id}/look", ['look' => DocumentLook::query()->sole()->id])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $after = app(Invoices::class)->draftContent($draft->refresh());

    expect($after['design'])->not->toEqual($before['design']);
    unset($before['design'], $after['design']);
    expect($after)->toEqual($before);
});

it('keeps the look of an issued invoice when the look changes or is deleted, and says who had it', function () {
    $look = dlLook('Studio', ['color' => '#112233']);
    app(DocumentLooks::class)->choose($this->company->id, $look->id, $this->admin);
    $issued = app(Invoices::class)->finalizeUnseen(dlDraft(), $this->admin);
    $draft = dlDraft();
    $sealed = $issued->content();
    $pdf = $this->get("/invoices/{$issued->id}/pdf")->assertOk()->getContent();

    $this->put("/invoices/design/looks/{$look->id}", ['name' => 'Studio', 'layout' => 'classic', 'color' => '#445566'])->assertRedirect('/invoices/design')->assertSessionHasNoErrors();
    expect(dlDesign($draft)['accent'])->toBe('#445566');

    expect($this->get('/invoices/design')->assertOk()->inertiaProps('design.looks.0.customers'))->toBe(1);
    $this->delete("/invoices/design/looks/{$look->id}")->assertRedirect('/invoices/design')->assertSessionHasNoErrors();
    expect(dlDesign($draft)['accent'])->not->toBe('#445566')
        ->and(CustomerLook::query()->count())->toBe(0)
        ->and($issued->refresh()->content())->toEqual($sealed)
        ->and($sealed['design'])->toMatchArray(['layout' => 'modern', 'accent' => '#112233'])
        ->and($this->get("/invoices/{$issued->id}/pdf")->assertOk()->getContent())->toBe($pdf)
        ->and(AuditEntry::query()->where('action', 'invoices.look_removed')->sole()->contextData())->toMatchArray(['name' => 'Studio', 'customers' => 1]);
    // An issued one can choose no other.
    $this->put("/invoices/{$issued->id}/look", ['look' => dlLook('New')->id])->assertSessionHasErrors();
    expect($issued->refresh()->document_look_id)->toBeNull();
});

it('asks to look again when the look changed between looking and issuing', function () {
    $draft = dlDraft();
    $seen = (string) app(Invoices::class)->preview($draft)['seen'];
    app(Invoices::class)->setLook($draft, dlLook('Studio', ['color' => '#112233'])->id, $this->admin);
    $this->post("/invoices/{$draft->id}/finalize", ['seen' => $seen])->assertSessionHasErrors();
    expect($draft->refresh()->isDraft())->toBeTrue();
});

it('gives quotes, reports and reminders of the customer the same look, but no layout', function () {
    $look = dlLook('Studio', ['color' => '#112233', 'font' => 'condensed', 'logo_position' => 'end']);
    app(DocumentLooks::class)->choose($this->company->id, $look->id, $this->admin);
    $basis = app(DocumentBasis::class);
    expect($basis->colors(DocumentBasis::QUOTES, $this->company->id)['accent'])->toBe('#112233')
        ->and($basis->colors(DocumentBasis::REPORTS, $this->company->id)['accent'])->toBe('#112233')
        ->and($basis->colors(companyId: $this->company->id)['accent'])->toBe('#112233')
        ->and($basis->design(DocumentBasis::QUOTES, $this->company->id))->toHaveKey('font')
        ->and($basis->colors(DocumentBasis::QUOTES)['accent'])->not->toBe('#112233');
});

it('lets a quote choose while it is a draft, keeps the look it was sent in, and gives a copy the look for the same customer only', function () {
    $look = dlLook('Studio', ['color' => '#112233']);
    $quote = app(Quotes::class)->create($this->company->id, 'Rollout', $this->admin);
    $this->put("/quotes/{$quote->id}", ['title' => 'Rollout', 'valid_until' => '2026-12-05', 'discount' => '0', 'intro' => '', 'closing' => '', 'lines' => [['id' => null, 'kind' => 'material', 'job_role_id' => null, 'description' => 'Licence', 'quantity' => '1', 'unit' => 'piece', 'unit_price' => '10', 'unit_cost' => null, 'discount' => '0', 'rate_class' => 'standard', 'choice' => 'included']]])->assertSessionHasNoErrors();
    expect($this->get("/quotes/{$quote->id}")->assertOk()->inertiaProps('look'))->toMatchArray(['value' => '', 'follows' => null]);
    $seen = $this->get("/quotes/{$quote->id}")->inertiaProps('version.seen');
    $this->put("/quotes/{$quote->id}/look", ['look' => $look->id])->assertRedirect("/quotes/{$quote->id}")->assertSessionHasNoErrors();
    expect($this->get("/quotes/{$quote->id}")->inertiaProps('look.value'))->toBe($look->id);
    // Somebody who looked before the change does not send the other look.
    $this->post("/quotes/{$quote->id}/send", ['seen' => $seen])->assertSessionHasErrors('quote');
    expect($quote->refresh()->latest()->isDraft())->toBeTrue();

    $two = dlCompany('Customer Two');
    $same = app(Quotes::class)->duplicate($quote->refresh(), $this->company->id, $this->admin);
    $foreign = app(Quotes::class)->duplicate($quote->refresh(), $two->id, $this->admin);
    expect([$same->document_look_id, $foreign->document_look_id])->toBe([$look->id, null]);

    app()->forgetScopedInstances();
    $version = app(Quotes::class)->send($quote->refresh(), ['buyer@customer.test'], $this->admin);
    app(DocumentLooks::class)->remove($look, $this->admin);
    expect($version->refresh()->content()['colors']['accent'])->toBe('#112233')
        ->and($this->get("/quotes/{$quote->id}")->assertOk()->inertiaProps('look'))->toBeNull();
    $this->put("/quotes/{$quote->id}/look", ['look' => null])->assertSessionHasErrors(['look' => __('quotes:errors.look_sent', [], 'en')]);
});

it('gives the copy of an invoice the look of the invoice it is made from', function () {
    $look = dlLook('Studio', ['color' => '#112233']);
    $draft = dlDraft();
    app(Invoices::class)->setLook($draft, $look->id, $this->admin);
    $issued = app(Invoices::class)->finalizeUnseen($draft->refresh(), $this->admin);
    expect(app(Invoices::class)->copy($issued, $this->admin)->document_look_id)->toBe($look->id);
});

it('takes a name once, 20 looks at most, and only choices that exist', function () {
    $save = fn (array $data) => $this->from('/invoices/design')->post('/invoices/design/looks', $data);
    $save(['name' => ' Studio ', 'layout' => 'modern', 'color' => '#112233'])->assertRedirect('/invoices/design')->assertSessionHasNoErrors();
    expect(DocumentLook::query()->sole()->name)->toBe('Studio');
    $save(['name' => 'STUDIO', 'layout' => 'modern'])->assertSessionHasErrors(['name' => __('invoices:looks.taken', [], 'en')]);
    $save(['name' => '', 'layout' => 'x', 'color' => 'red', 'font' => 'x', 'header_line' => str_repeat('a', 201)])->assertSessionHasErrors(['name', 'layout', 'color', 'font', 'header_line']);
    foreach (range(2, 20) as $i) {
        dlLook("Look {$i}");
    }
    $save(['name' => 'One more', 'layout' => 'modern'])->assertSessionHasErrors(['name' => __('invoices:looks.too_many', ['count' => 20], 'en')]);
    expect(DocumentLook::query()->count())->toBe(20);
});

it('is for who may change settings, and choosing for who writes invoices', function () {
    $look = dlLook('Studio');
    $draft = dlDraft();
    // A project lead sees the customer, but neither the choice nor the looks.
    $lead = dlUser('project_lead');
    $this->actingAs($lead);
    $this->put("/invoices/looks/customers/{$this->company->id}", ['look' => $look->id])->assertForbidden();
    $this->put("/invoices/{$draft->id}/look", ['look' => $look->id])->assertForbidden();
    $this->post('/invoices/design/looks', ['name' => 'X', 'layout' => 'modern'])->assertForbidden();
    $this->delete("/invoices/design/looks/{$look->id}")->assertForbidden();
    expect($this->get("/crm/companies/{$this->company->id}")->assertOk()->inertiaProps('look'))->toBeNull()
        ->and(CustomerLook::query()->count())->toBe(0);

    $this->actingAs($this->admin);
    expect($this->get("/crm/companies/{$this->company->id}")->assertOk()->inertiaProps('look'))->toMatchArray(['value' => '', 'options' => [['value' => $look->id, 'text' => 'Studio']]]);
    app(DocumentLooks::class)->remove($look, $this->admin);
    expect($this->get("/crm/companies/{$this->company->id}")->assertOk()->inertiaProps('look'))->toBeNull();
});

it('knows no look and no customer of another company', function () {
    $draft = dlDraft();
    [$foreignLook, $foreignCustomer] = app(TenantContext::class)->run(Tenant::factory()->create(['slug' => 'dl-other']), fn (): array => [
        DocumentLook::query()->create(['name' => 'Foreign', 'options' => ['layout' => 'modern', 'color' => '#112233']])->id,
        Company::query()->create(['number' => 'C-9', 'name' => 'Foreign', 'kind' => 'customer', 'status' => 'active', 'document_locale' => 'en', 'currency' => 'EUR', 'payment_days' => 14, 'einvoice_format' => 'pdf'])->id,
    ]);
    $own = dlLook('Studio');
    $this->put("/invoices/{$draft->id}/look", ['look' => $foreignLook])->assertSessionHasErrors('look');
    $this->put("/invoices/looks/customers/{$this->company->id}", ['look' => $foreignLook])->assertSessionHasErrors('look');
    $this->put("/invoices/looks/customers/{$foreignCustomer}", ['look' => $own->id])->assertNotFound();
    $this->put("/invoices/design/looks/{$foreignLook}", ['name' => 'X', 'layout' => 'modern'])->assertNotFound();
    $this->delete("/invoices/design/looks/{$foreignLook}")->assertNotFound();
    // Written past the checks, it still paints nothing.
    $draft->update(['document_look_id' => $foreignLook]);
    expect(dlDesign($draft)['accent'])->not->toBe('#112233')
        ->and(collect(app(DocumentLooks::class)->all())->pluck('name')->all())->toBe(['Studio']);
});

it('gives a quote no look of another company (retest of 0.29, S6)', function () {
    $foreignLook = app(TenantContext::class)->run(Tenant::factory()->create(['slug' => 'dl-other']), fn (): string => DocumentLook::query()->create(['name' => 'Foreign', 'options' => ['layout' => 'modern', 'color' => '#112233']])->id);
    $quote = app(Quotes::class)->create($this->company->id, 'Rollout', $this->admin);
    $this->put("/quotes/{$quote->id}/look", ['look' => $foreignLook])->assertSessionHasErrors('look');
    Sanctum::actingAs($this->admin, ['quotes:write']);
    $this->putJson("/api/v1/quotes/{$quote->id}/look", ['look' => $foreignLook])->assertUnprocessable()->assertJsonValidationErrors('look');
    expect($quote->refresh()->document_look_id)->toBeNull();
});

it('does the same over the API', function () {
    Sanctum::actingAs($this->admin, ['core:admin', 'invoices:read', 'invoices:write', 'quotes:write']);
    $id = $this->postJson('/api/v1/invoices/design/looks', ['name' => 'Studio', 'layout' => 'modern', 'color' => '#112233'])->assertCreated()->json('looks.0.id');
    $this->putJson("/api/v1/invoices/design/looks/{$id}", ['name' => 'Studio 2', 'layout' => 'classic'])->assertOk()->assertJsonPath('looks.0.name', 'Studio 2')->assertJsonPath('looks.0.color', null);
    expect($this->getJson('/api/v1/invoices/design')->assertOk()->json('looks.0.layout'))->toBe('classic');
    $draft = dlDraft();
    $quote = app(Quotes::class)->create($this->company->id, 'Rollout', $this->admin);
    $customer = "/api/v1/invoices/looks/customers/{$this->company->id}";
    $this->putJson($customer, ['look' => strtoupper($id)])->assertOk()->assertExactJson(['look' => $id]);
    $this->getJson($customer)->assertOk()->assertExactJson(['look' => $id]);
    $this->putJson("/api/v1/invoices/{$draft->id}/look", ['look' => $id])->assertOk()->assertExactJson(['look' => $id]);
    $this->putJson("/api/v1/quotes/{$quote->id}/look", ['look' => $id])->assertOk()->assertExactJson(['look' => $id]);
    // Nothing sent is no choice.
    $this->putJson("/api/v1/invoices/{$draft->id}/look", [])->assertUnprocessable();
    $this->putJson($customer, ['look' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('look');
    $this->deleteJson("/api/v1/invoices/design/looks/{$id}")->assertOk()->assertExactJson(['looks' => []]);
    // What is left of it on the drafts paints nothing and is not offered.
    expect(dlDesign($draft)['layout'])->toBe('classic')
        ->and($this->getJson('/api/v1/invoices/design')->json('looks'))->toBe([]);
});

it('says that a name is taken also when only the database finds it out (review of 0.29, L3)', function () {
    $save = fn (string $name) => $this->from('/invoices/design')->post('/invoices/design/looks', ['name' => $name, 'layout' => 'modern']);
    $save('Cafe')->assertSessionHasNoErrors();
    // Two names in some databases, one in others: never an error page.
    $save('Café')->assertRedirect('/invoices/design');
    app(TenantContext::class)->set($this->tenant);
    $count = DocumentLook::query()->count();
    // Somebody else saves the same name between the check and the save.
    DocumentLook::creating(fn (DocumentLook $look) => $look->newQuery()->toBase()->insert(['id' => strtolower((string) Str::ulid()), 'tenant_id' => $this->tenant->id, 'name' => $look->name, 'options' => '{}']));
    $save('Studio')->assertRedirect('/invoices/design')->assertSessionHasErrors(['name' => __('invoices:looks.taken', [], 'en')]);
    app(TenantContext::class)->set($this->tenant);
    expect(DocumentLook::query()->count())->toBe($count);
});
