<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Branding\Brand;
use App\I18n\Strings;
use App\Models\AuditEntry;
use App\Models\BrandProfile;
use App\Models\Role;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\User;
use App\Notifications\ResetPasswordLink;
use App\Notifications\TwoFactorWasReset;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/*
 * S-0911: one brand per tenant, the instance brand as fallback, and the
 * licensor stored once.
 */

function brandAdmin(): User
{
    $admin = User::factory()->withTwoFactor()->create(['locale' => 'en']);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());

    return $admin;
}

function acme(): void
{
    BrandProfile::query()->create(['product_name' => 'Acme Projects', 'primary_color' => '#1d4ed8', 'email_sender_name' => 'Acme Team']);
    app()->forgetScopedInstances();
}

function onePixelPng(): string
{
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

it('names the tenant brand as the issuer in the authenticator app, not APP_NAME (QA-30)', function () {
    config(['app.name' => 'Laravel']);
    acme();
    $user = User::factory()->create();
    // While the app is being set up; afterwards the code is not shown again (SEC-52).
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
        ->post('/user/two-factor-authentication', ['current_password' => 'password'])->assertSessionHasNoErrors();

    $url = $user->refresh()->twoFactorQrCodeUrl();

    expect($url)->toStartWith('otpauth://totp/Acme%20Projects:')
        ->toContain('issuer=Acme%20Projects')
        ->not->toContain('Laravel');
    $this->getJson('/user/two-factor-qr-code')->assertOk()->assertJsonPath('url', $url);
});

it('never names the framework in mails without their own salutation, nor as the application name (QA-31)', function () {
    config(['app.name' => 'Laravel']);
    acme();
    $user = User::factory()->create(['locale' => 'en']);

    $reset = (string) (new ResetPasswordLink('token'))->toMail($user)->render();
    $verify = (string) (new VerifyEmail)->toMail($user)->render();

    foreach ([$reset, $verify] as $html) {
        expect($html)->toContain('Acme Projects')->not->toContain('Laravel');
    }

    // Without APP_NAME the application name is the instance brand.
    $saved = [getenv('APP_NAME'), $_ENV['APP_NAME'] ?? null, $_SERVER['APP_NAME'] ?? null];
    putenv('APP_NAME');
    unset($_ENV['APP_NAME'], $_SERVER['APP_NAME']);
    try {
        expect((require base_path('config/app.php'))['name'])->toBe(config('brand.name'));
    } finally {
        if (is_string($saved[0])) {
            putenv('APP_NAME='.$saved[0]);
        }
        if ($saved[1] !== null) {
            $_ENV['APP_NAME'] = $saved[1];
        }
        if ($saved[2] !== null) {
            $_SERVER['APP_NAME'] = $saved[2];
        }
    }
});

it('fills {brand} with the tenant brand and other tenants keep theirs', function () {
    acme();

    expect(app(Strings::class)->get('core:two_factor.reset_mail.salutation', [], 'en'))->toBe('Your Acme Projects team')
        ->and(app(Strings::class)->bundle(['en'])['reserved']['brand'])->toBe('Acme Projects');

    app(TenantContext::class)->run(Tenant::factory()->create(), function () {
        app()->forgetScopedInstances();
        expect(app(Strings::class)->get('core:two_factor.reset_mail.salutation', [], 'en'))
            ->toBe('Your '.config('brand.name').' team');
    });
});

it('changes the string bundle version when the brand changes', function () {
    $before = app(Strings::class)->bundleVersion(['en']);
    acme();

    expect(app(Strings::class)->bundleVersion(['en']))->not->toBe($before);
});

it('shows the brand in the page title, shared props and theme color', function () {
    acme();

    $response = $this->actingAs(User::factory()->create())->get('/dashboard');

    expect($response->getContent())
        ->toMatch('/<title[^>]*>Acme Projects<\/title>/')
        ->toMatch('/<style nonce="[^"]+">:root\{--primary:#1d4ed8;--primary-foreground:#ffffff;/');
    $response->assertInertia(fn (AssertableInertia $page) => $page
        ->where('name', 'Acme Projects')
        ->where('brand.name', 'Acme Projects'));
});

it('shows the licensor mark only after sign-in and only without an own brand', function () {
    config(['brand.name' => config('brand.shipped_name')]);
    $mark = fn (string $url, bool $shown) => $this->get($url)->assertInertia(fn (AssertableInertia $page) => $page->where('brand.licensorMark', $shown));

    $mark('/login', false);
    $this->actingAs(User::factory()->create());
    $mark('/dashboard', true);

    config(['brand.name' => 'Partner']);
    app()->forgetScopedInstances();
    $mark('/dashboard', false);

    config(['brand.name' => config('brand.shipped_name')]);
    acme();
    $mark('/dashboard', false);
});

it('keeps buttons in any brand color visible in light and dark mode (BL-024)', function (string $color, ?string $light, ?string $dark) {
    BrandProfile::query()->create(['primary_color' => $color]);
    $css = (string) app(Brand::class)->themeCss();

    expect(preg_match('/^:root\{--primary:(#[0-9a-f]{6});--primary-foreground:(#[0-9a-f]{6});.*\}html\.dark\{--primary:(#[0-9a-f]{6});--primary-foreground:(#[0-9a-f]{6});/', $css, $m))->toBe(1)
        ->and(Brand::contrast($m[1], Brand::LIGHT_SURFACE))->toBeGreaterThanOrEqual(3.0)
        ->and(Brand::contrast($m[3], Brand::DARK_SURFACE))->toBeGreaterThanOrEqual(3.0)
        ->and(Brand::contrast($m[2], $m[1]))->toBeGreaterThanOrEqual(4.5)
        ->and(Brand::contrast($m[4], $m[3]))->toBeGreaterThanOrEqual(4.5)
        // A link is text: more contrast than a button (S-1767).
        ->and(preg_match_all('/--link:(#[0-9a-f]{6})/', $css, $links))->toBe(2)
        ->and(Brand::contrast($links[1][0], Brand::LIGHT_SURFACE))->toBeGreaterThanOrEqual(4.5)
        ->and(Brand::contrast($links[1][1], Brand::DARK_SURFACE))->toBeGreaterThanOrEqual(4.5);
    // A color that can be seen stays exactly as the tenant chose it.
    if ($light !== null) {
        expect($m[1])->toBe($light);
    }
    if ($dark !== null) {
        expect($m[3])->toBe($dark);
    }
})->with([
    'navy disappears on dark' => ['#0e285c', '#0e285c', null],
    'yellow disappears on light' => ['#ffeb3b', null, '#ffeb3b'],
    'white' => ['#ffffff', null, '#ffffff'],
    'black' => ['#000000', '#000000', null],
    'blue works in both' => ['#3b82f6', '#3b82f6', '#3b82f6'],
]);

it('measures against the surfaces of the theme (BL-024)', function () {
    $tokens = (string) file_get_contents(resource_path('css/tokens.css'));

    expect($tokens)->toContain('--pt-bg: '.Brand::LIGHT_SURFACE.';')->toContain('--pt-color-surface-raised: '.Brand::DARK_SURFACE.';');
});

it('lets an admin set name, color and sender, validated and audited', function () {
    $admin = brandAdmin();

    $this->actingAs($admin)->post('/admin/brand', ['product_name' => '<b>Acme</b>', 'primary_color' => 'red;}body{x'])
        ->assertSessionHasErrors(['product_name', 'primary_color']);

    $this->actingAs($admin)->post('/admin/brand', ['product_name' => 'Acme Projects', 'primary_color' => '#fde047', 'email_sender_name' => ''])
        ->assertSessionHasNoErrors();

    app()->forgetScopedInstances();
    $brand = app(Brand::class);
    expect($brand->name())->toBe('Acme Projects')
        // Light color: black text on it.
        ->and($brand->themeCss())->toContain('--primary-foreground:#000000')
        ->and($brand->current()['senderName'])->toBe('Acme Projects')
        ->and(AuditEntry::query()->where('action', 'branding.changed')->latest('seq')->first()?->contextData()['fields'])
        ->toEqualCanonicalizing(['product_name', 'primary_color']);

    // Emptied values fall back to the instance brand.
    $this->actingAs($admin)->post('/admin/brand', ['product_name' => '', 'primary_color' => '']);
    app()->forgetScopedInstances();
    expect(app(Brand::class)->name())->toBe(config('brand.name'))
        ->and(app(Brand::class)->themeCss())->toBeNull();
});

it('serves the logo publicly, only the current one, and refuses SVG', function () {
    Storage::fake('local');
    $admin = brandAdmin();

    $this->actingAs($admin)->post('/admin/brand', ['logo' => UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])
        ->assertSessionHasErrors('logo');

    $this->actingAs($admin)->post('/admin/brand', ['logo' => UploadedFile::fake()->createWithContent('logo.png', onePixelPng())])
        ->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $url = app(Brand::class)->logoUrl();
    expect($url)->not->toBeNull();

    auth()->logout();
    $logo = $this->get($url)->assertOk();
    expect($logo->headers->get('Content-Type'))->toBe('image/png')
        ->and($logo->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($logo->headers->get('Content-Security-Policy'))->toContain('sandbox');

    // Any other file id, even an existing one, is not served here.
    $this->get('/brand/logo/'.Str::ulid())->assertNotFound();
});

it('is only for users allowed to manage the brand', function () {
    $employee = User::factory()->create();
    app(RoleManager::class)->assign($employee, Role::query()->where('key', 'employee')->firstOrFail());

    $this->actingAs($employee)->get('/admin/brand')->assertForbidden();
    $this->actingAs($employee)->post('/admin/brand', ['product_name' => 'Mine'])->assertForbidden();
});

it('sends e-mail under the brand sender name with the brand in the header', function () {
    acme();
    $sent = null;
    Event::listen(MessageSending::class, function (MessageSending $event) use (&$sent) {
        $sent = $event->message;
    });

    User::factory()->create()->notify(new TwoFactorWasReset);

    expect($sent)->toBeInstanceOf(Email::class);
    /** @var Email $sent */
    $from = $sent->getFrom()[0];
    expect($from)->toBeInstanceOf(Address::class)
        ->and($from->getName())->toBe('Acme Team')
        ->and((string) $sent->getHtmlBody())->toContain('Acme Projects')
        ->not->toContain('>'.config('app.name').'<');
});

it('links the e-mail header to the host of the tenant, not the instance (BL-035)', function () {
    $foreign = Tenant::factory()->withDomain('acme.test')->create();
    $user = app(TenantContext::class)->run($foreign, fn () => User::factory()->create());
    $sent = null;
    Event::listen(MessageSending::class, function (MessageSending $event) use (&$sent) {
        $sent = $event->message;
    });

    app(TenantContext::class)->run($foreign, fn () => $user->notify(new TwoFactorWasReset));

    expect($sent)->toBeInstanceOf(Email::class);
    /** @var Email $sent */
    expect((string) $sent->getHtmlBody())->toMatch('#href="https?://acme\.test[:/"]#');
});

it('shows the licensor once, from one place, on the About screen', function () {
    config(['licensor.jib' => null]);
    $this->get('/about')->assertRedirect(route('login'));

    $this->actingAs(User::factory()->create())->get('/about')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('About')
            ->where('licensor.name', config('licensor.name'))
            ->missing('licensor.jib')
            ->where('poweredBy.licensor', config('licensor.short_name')));
});

describe('security review findings', function () {
    it('never shows the shipped product name before sign-in', function () {
        $response = $this->get('/login')->assertOk();
        $html = (string) $response->getContent();

        expect($html)->not->toContain((string) config('brand.name'));
        $response->assertInertia(fn (AssertableInertia $page) => $page->where('name', '')->where('brand.name', ''));

        $bundle = app(Strings::class)->bundle(['bs', 'en']);
        expect($bundle['reserved']['brand'])->toBe('');

        // A tenant's own name may be shown, and the signed-in user sees the full brand.
        acme();
        expect((string) $this->get('/login')->getContent())->toContain('Acme Projects');
    });

    it('refuses Markdown, markup and control characters in names that go into e-mails', function (array $input) {
        $this->actingAs(brandAdmin())->post('/admin/brand', $input)->assertSessionHasErrors(array_keys($input)[0]);
        expect(BrandProfile::query()->count())->toBe(0);
    })->with([
        'link in product name' => [['product_name' => '[Verify account](https://evil.example)']],
        'emphasis' => [['product_name' => 'Acme *urgent*']],
        'right-to-left override' => [['product_name' => "Acme\u{202E}lapyap"]],
        'newline in sender' => [['email_sender_name' => "Acme\r\nBcc: x@example.test"]],
        'address in sender' => [['email_sender_name' => 'security@bank.example']],
        // Input is trimmed, so a trailing newline is harmless; CSS after the color is not.
        'CSS after the color' => [['primary_color' => '#aabbcc;}body{display:none']],
    ]);

    it('accepts upper-case colors and stores them lower-case', function () {
        $this->actingAs(brandAdmin())->post('/admin/brand', ['primary_color' => '#AABBCC'])->assertSessionHasNoErrors();

        expect(BrandProfile::query()->value('primary_color'))->toBe('#aabbcc');
    });

    it('ignores a broken color that reached the database another way', function () {
        DB::table('brand_profiles')->insert(['id' => (string) Str::ulid(), 'tenant_id' => $this->tenant->id, 'primary_color' => '#zz}{x;', 'show_powered_by' => true]);
        app()->forgetScopedInstances();

        expect(app(Brand::class)->themeCss())->toBeNull();
    });

    it('deletes a replaced logo and serves no other file, with a generic name', function () {
        Storage::fake('local');
        $admin = brandAdmin();
        $this->actingAs($admin)->post('/admin/brand', ['logo' => UploadedFile::fake()->createWithContent('first-logo.png', onePixelPng())]);
        app()->forgetScopedInstances();
        $first = app(Brand::class)->current()['logoFileId'];
        $firstKey = StoredFile::query()->findOrFail($first)->storage_key;

        $this->actingAs($admin)->post('/admin/brand', ['logo' => UploadedFile::fake()->createWithContent('second.png', onePixelPng())]);
        app()->forgetScopedInstances();
        $second = app(Brand::class)->current()['logoFileId'];

        expect(StoredFile::query()->find($first))->toBeNull()
            ->and(Storage::disk('local')->exists($firstKey))->toBeFalse();

        auth()->logout();
        $this->get("/brand/logo/{$first}")->assertNotFound();
        $logo = $this->get("/brand/logo/{$second}")->assertOk();
        expect($logo->headers->get('Content-Disposition'))->not->toContain('second')
            ->and($logo->headers->get('Cache-Control'))->toContain('max-age=86400');

        // Another existing file of the tenant is never served as a logo.
        $other = StoredFile::query()->create([
            'disk' => 'local', 'storage_key' => 'tenants/'.$this->tenant->id.'/x/'.Str::ulid(), 'original_name' => 'secret.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => 1, 'sha256' => str_repeat('0', 64), 'scan_status' => 'skipped', 'context' => 'attachments',
        ]);
        $this->get("/brand/logo/{$other->id}")->assertNotFound();

        // Removing the logo deletes it too.
        $this->actingAs($admin)->post('/admin/brand', ['remove_logo' => true]);
        expect(StoredFile::query()->find($second))->toBeNull();
    });

    it('records no audit entry when nothing changed', function () {
        $admin = brandAdmin();
        $this->actingAs($admin)->post('/admin/brand', ['product_name' => 'Acme Projects']);
        $count = AuditEntry::query()->where('action', 'branding.changed')->count();

        $this->actingAs($admin)->post('/admin/brand', ['product_name' => 'Acme Projects']);

        expect(AuditEntry::query()->where('action', 'branding.changed')->count())->toBe($count);
    });
});

describe('links and icon of the tenant', function () {
    it('roots e-mail links at the recipient tenant host, also without a request', function () {
        $foreign = Tenant::factory()->withDomain('acme.test')->create();
        $user = app(TenantContext::class)->run($foreign, fn () => User::factory()->create());
        // As in a queue worker: no tenant context, no request host.
        app(TenantContext::class)->forget();

        $reset = (new ResetPasswordLink('token-1'))->toMail($user);

        expect(parse_url((string) $reset->actionUrl, PHP_URL_HOST))->toBe('acme.test')
            ->and(url('/'))->not->toContain('acme.test');
    });

    it('uses the tenant logo as page icon', function () {
        Storage::fake('local');
        $this->actingAs(brandAdmin())->post('/admin/brand', ['logo' => UploadedFile::fake()->createWithContent('logo.png', onePixelPng())]);
        app()->forgetScopedInstances();
        auth()->logout();

        expect((string) $this->get('/login')->getContent())->toContain('<link rel="icon" href="'.app(Brand::class)->logoUrl().'">');
    });
});

// S-1726: the icon of the tab, apart from the logo.
function widePng(): string
{
    $image = imagecreatetruecolor(8, 2);
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

it('keeps a wide logo for the documents and shows an icon of its own in the tab (S-1726)', function () {
    Storage::fake('local');
    $admin = brandAdmin();
    $this->actingAs($admin)->post('/admin/brand', ['logo' => UploadedFile::fake()->createWithContent('logo.png', widePng())])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    // Without an icon of its own the logo stays, as before.
    auth()->logout();
    expect((string) $this->get('/login')->getContent())->toContain('<link rel="icon" href="'.app(Brand::class)->logoUrl().'">');

    $this->actingAs($admin)->post('/admin/brand', ['favicon' => UploadedFile::fake()->createWithContent('icon.png', onePixelPng())])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $icon = app(Brand::class)->faviconUrl();
    expect($icon)->not->toBeNull()->and($icon)->not->toBe(app(Brand::class)->logoUrl());

    auth()->logout();
    $head = (string) $this->get('/login')->getContent();
    expect($head)->toContain('<link rel="icon" href="'.$icon.'">')->not->toContain('<link rel="icon" href="'.app(Brand::class)->logoUrl().'">');
    $served = $this->get($icon)->assertOk();
    expect($served->headers->get('Content-Type'))->toBe('image/png')
        ->and($served->headers->get('Content-Security-Policy'))->toContain('sandbox');
    $this->get('/brand/favicon/'.Str::ulid())->assertNotFound();
    // The logo's own address does not serve the icon, nor the other way round.
    $this->get(str_replace('/brand/favicon/', '/brand/logo/', $icon))->assertNotFound();
});

it('refuses an icon that is not a square image and deletes a replaced or removed one (S-1726)', function () {
    Storage::fake('local');
    $admin = brandAdmin();
    foreach ([UploadedFile::fake()->createWithContent('icon.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'), UploadedFile::fake()->createWithContent('icon.png', widePng()), UploadedFile::fake()->createWithContent('icon.png', 'not an image')] as $bad) {
        $this->actingAs($admin)->post('/admin/brand', ['favicon' => $bad])->assertSessionHasErrors('favicon');
    }
    expect(app(Brand::class)->faviconUrl())->toBeNull();

    $this->actingAs($admin)->post('/admin/brand', ['favicon' => UploadedFile::fake()->createWithContent('first.png', onePixelPng())]);
    app()->forgetScopedInstances();
    $first = app(Brand::class)->current()['faviconFileId'];
    $this->actingAs($admin)->post('/admin/brand', ['favicon' => UploadedFile::fake()->createWithContent('second.png', onePixelPng())]);
    app()->forgetScopedInstances();
    $second = app(Brand::class)->current()['faviconFileId'];
    expect(StoredFile::query()->find($first))->toBeNull()->and(StoredFile::query()->find($second))->not->toBeNull();

    // Saving the other fields keeps it; removing it deletes the file and the tab falls back to the shipped icon.
    $this->actingAs($admin)->post('/admin/brand', ['product_name' => 'Synthetic']);
    expect(StoredFile::query()->find($second))->not->toBeNull();
    $this->actingAs($admin)->post('/admin/brand', ['remove_favicon' => true]);
    app()->forgetScopedInstances();
    expect(StoredFile::query()->find($second))->toBeNull()->and(app(Brand::class)->faviconUrl())->toBeNull();
    auth()->logout();
    expect((string) $this->get('/login')->getContent())->toContain('<link rel="icon" href="/favicon.svg" type="image/svg+xml">');
});

it('stores no logo when the icon sent with it is refused (S-1726)', function () {
    Storage::fake('local');
    $admin = brandAdmin();
    $before = StoredFile::query()->count();

    $this->actingAs($admin)->post('/admin/brand', [
        'logo' => UploadedFile::fake()->createWithContent('logo.png', onePixelPng()),
        'favicon' => UploadedFile::fake()->createWithContent('icon.png', widePng()),
    ])->assertSessionHasErrors('favicon');

    app()->forgetScopedInstances();
    expect(StoredFile::query()->count())->toBe($before)->and(app(Brand::class)->logoUrl())->toBeNull();
});

it('falls back to the logo when the icon is removed (S-1726)', function () {
    Storage::fake('local');
    $admin = brandAdmin();
    $this->actingAs($admin)->post('/admin/brand', [
        'logo' => UploadedFile::fake()->createWithContent('logo.png', widePng()),
        'favicon' => UploadedFile::fake()->createWithContent('icon.png', onePixelPng()),
    ])->assertSessionHasNoErrors();
    $this->actingAs($admin)->post('/admin/brand', ['remove_favicon' => true]);
    app()->forgetScopedInstances();
    auth()->logout();

    expect((string) $this->get('/login')->getContent())->toContain('<link rel="icon" href="'.app(Brand::class)->logoUrl().'">');
});

it('stores no logo when the icon is too large in pixels and the other fields stay as they were (S-1726)', function () {
    Storage::fake('local');
    $admin = brandAdmin();
    $image = imagecreatetruecolor(600, 600);
    ob_start();
    imagepng($image);
    $big = (string) ob_get_clean();
    $before = StoredFile::query()->count();

    $this->actingAs($admin)->post('/admin/brand', [
        'product_name' => 'Synthetic name',
        'logo' => UploadedFile::fake()->createWithContent('logo.png', onePixelPng()),
        'favicon' => UploadedFile::fake()->createWithContent('icon.png', $big),
    ])->assertSessionHasErrors('favicon');

    app()->forgetScopedInstances();
    expect(StoredFile::query()->count())->toBe($before)
        ->and(app(Brand::class)->logoUrl())->toBeNull()
        ->and(app(Brand::class)->name())->toBe(config('brand.name'));
});

it('keeps the icon when the logo goes and the logo when the icon is replaced (S-1726)', function () {
    Storage::fake('local');
    $admin = brandAdmin();
    $this->actingAs($admin)->post('/admin/brand', [
        'logo' => UploadedFile::fake()->createWithContent('logo.png', widePng()),
        'favicon' => UploadedFile::fake()->createWithContent('icon.png', onePixelPng()),
    ])->assertSessionHasNoErrors();
    app()->forgetScopedInstances();
    $icon = app(Brand::class)->current()['faviconFileId'];
    $logo = app(Brand::class)->current()['logoFileId'];

    $this->actingAs($admin)->post('/admin/brand', ['remove_logo' => true]);
    app()->forgetScopedInstances();
    expect(app(Brand::class)->current()['faviconFileId'])->toBe($icon)->and(app(Brand::class)->current()['logoFileId'])->toBeNull()
        ->and(StoredFile::query()->find($logo))->toBeNull();

    $this->actingAs($admin)->post('/admin/brand', ['logo' => UploadedFile::fake()->createWithContent('logo.png', widePng())]);
    $this->actingAs($admin)->post('/admin/brand', ['favicon' => UploadedFile::fake()->createWithContent('icon2.png', onePixelPng())]);
    app()->forgetScopedInstances();
    expect(app(Brand::class)->current()['logoFileId'])->not->toBeNull()
        ->and(app(Brand::class)->current()['faviconFileId'])->not->toBe($icon)
        ->and(StoredFile::query()->find($icon))->toBeNull();
});

it('puts a light area behind the logo only when asked, and notes it (S-1820)', function () {
    $admin = brandAdmin();
    $shown = fn (bool $light) => $this->actingAs($admin)->get('/admin/brand')->assertInertia(fn (AssertableInertia $p) => $p->where('brand.logoLight', $light)->where('profile.logo_light', $light));
    $shown(false);

    $this->post('/admin/brand', ['logo_light' => 'perhaps'])->assertSessionHasErrors('logo_light');
    $this->post('/admin/brand', ['logo_light' => '1'])->assertSessionHasNoErrors()->assertRedirect();
    app()->forgetScopedInstances();
    $shown(true);
    expect(AuditEntry::query()->where('action', 'branding.changed')->latest('seq')->firstOrFail()->contextData())->toEqual(['fields' => ['logo_light']]);

    // Whoever sends the form without it changes nothing.
    $this->post('/admin/brand', ['product_name' => 'Acme'])->assertSessionHasNoErrors();
    expect(BrandProfile::query()->firstOrFail()->logo_light)->toBeTrue();
    $this->actingAs(User::factory()->create())->post('/admin/brand', ['logo_light' => '0'])->assertForbidden();
});
