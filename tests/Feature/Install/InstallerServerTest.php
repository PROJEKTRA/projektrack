<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Installation\Installation;
use App\Installation\InstallerState;
use App\Installation\InstallerText;
use App\Installation\ServerTrial;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Tests\Support\InstallerPages;

/*
 * S-1874: the server is set up on a page. Before .env exists there is no key,
 * no session and no database, and who cannot read the files gets no further
 * than the code.
 */

uses(InstallerPages::class);

beforeEach(fn () => $this->unpack());

afterEach(fn () => $this->tidy());

describe('the code', function () {
    it('asks for a code at every address, on a page that names nothing (S-1874)', function () {
        $this->get(self::AT.'/')->assertRedirect('/install');
        $this->get(self::AT.'/login')->assertRedirect('/install');
        $this->post(self::AT.'/login')->assertNotFound();
        expect((string) $this->get(self::AT.'/install/steps.js')->assertOk()->getContent())->toContain('/install')->not->toMatch('/Projektrack|PROJEKTRA/i');

        $response = $this->get(self::AT.'/install')->assertOk()->assertSee('name="code"', false)->assertSee('storage/app/install-code.txt');

        expect((string) $response->getContent())
            ->not->toMatch('/Projektrack|PROJEKTRA|Laravel|Symfony|\b\d+\.\d+\.\d+\b/i')
            ->not->toContain($this->code())
            ->not->toContain($this->dir)
            ->and($this->code())->toMatch('/^([A-HJ-NP-Z2-9]{5}-){3}[A-HJ-NP-Z2-9]{5}$/')
            ->and($response->headers->getCookies())->toBe([]);
    });

    it('has the headers of every other page, runs no script of its own in it and is not kept by the browser (S-1874)', function () {
        $response = $this->get(self::AT.'/install');

        expect($response->headers->get('X-Robots-Tag'))->toContain('noindex')
            ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
            ->and($response->headers->get('X-Frame-Options'))->toBe('DENY')
            ->and($response->headers->get('Strict-Transport-Security'))->toContain('max-age')
            ->and($response->headers->get('Content-Security-Policy'))->toContain("script-src 'self' 'nonce-")->not->toContain('unsafe')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and((string) $response->getContent())->toContain('noindex')->not->toMatch('/<script(?![^>]* src="\/install\/)/')->not->toMatch('/(src|href)="(https?:)?\/\//');
        // The style stands escaped in the page and has nothing in it that this would change.
        expect((string) $response->getContent())->toContain($style = InstallerText::asset('css/installer.css'))
            ->and(e($style))->toBe($style);
    });

    it('keeps the code where a browser cannot open it, for its owner only (S-1874)', function () {
        $this->get(self::AT.'/install');
        $file = storage_path('app/install-code.txt');

        expect($file)->toBeFile()->and(str_starts_with(realpath($file), (string) realpath(public_path())))->toBeFalse();
        // What a browser can open of storage is below app/public only.
        foreach (config('filesystems.links') as $target) {
            expect(str_replace('\\', '/', $target))->toEndWith('/app/public');
        }
        foreach (['/install-code.txt', '/storage/install-code.txt', '/storage/app/install-code.txt', '/install/install-code.txt', '/install?file=install-code.txt'] as $path) {
            expect((string) $this->get(self::AT.$path)->getContent())->not->toContain($this->code());
        }
        if (PHP_OS_FAMILY !== 'Windows') {
            expect(fileperms($file) & 0777)->toBe(0600)
                ->and(fileperms(storage_path('app/install-state.json')) & 0777)->toBe(0600);
        }
    });

    it('takes the right code, also typed in small letters and without lines (S-1874)', function () {
        $this->get(self::AT.'/install');
        $this->enter(' '.strtolower(str_replace('-', ' ', $this->code())))->assertRedirect('/install');

        $this->get(self::AT.'/install')->assertSee('name="db_host"', false);
        // The token in the browser is not in the file, so who reads a copy of the file has no access by it.
        $cookie = collect($this->unencryptedCookies)->first();
        expect((string) file_get_contents(storage_path('app/install-state.json')))->not->toContain($cookie)->toContain(hash('sha256', $cookie));
    });

    it('waits after five wrong codes, also for the right one and for every browser (S-1874)', function () {
        $this->get(self::AT.'/install');
        foreach (range(1, 4) as $try) {
            $this->enter('AAAAA-AAAAA-AAAAA-AAAA'.$try)->assertUnprocessable()->assertSee('To nije kod');
        }
        $this->enter('AAAAA-AAAAA-AAAAA-AAAAA')->assertTooManyRequests()->assertSee('15 minuta');

        // Another request, another address: the limit stands in the file.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->enter()->assertTooManyRequests();
        $this->get(self::AT.'/install')->assertTooManyRequests()->assertDontSee('name="code"', false);

        $this->travel(16)->minutes();
        $this->enter()->assertRedirect('/install');
    });

    it('makes a new code after a day, and one at once when the file is deleted (S-1874)', function () {
        $this->get(self::AT.'/install');
        $first = $this->code();
        $this->travel(23)->hours();
        $this->get(self::AT.'/install');
        expect($this->code())->toBe($first);

        $this->enter();
        $this->get(self::AT.'/install')->assertSee('name="db_host"', false);
        $this->travel(2)->hours();
        // The browser that had the old code is asked as well.
        $this->get(self::AT.'/install')->assertSee('name="code"', false);
        $second = $this->code();
        expect($second)->not->toBe($first);
        $this->enter($first)->assertUnprocessable();

        unlink(storage_path('app/install-code.txt'));
        $this->get(self::AT.'/install');
        expect($this->code())->not->toBe($second);
    });

    it('does nothing for who has not the code, whatever is sent (S-1874)', function () {
        $this->servers();
        $this->get(self::AT.'/install');

        $this->post(self::AT.'/install', $this->connections(['step' => 'connections']))->assertOk()->assertSee('name="code"', false);
        $this->withUnencryptedCookie('__Host-setup', 'guessed')->post(self::AT.'/install', $this->connections(['step' => 'connections']))->assertSee('name="code"', false);

        // With the cookie of the browser but from a page elsewhere: the hidden field is missing.
        $this->enter();
        $this->post(self::AT.'/install', $this->connections(['step' => 'connections']))->assertRedirect('/install');

        expect($this->dir.'/.env')->not->toBeFile()->and(app(ServerTrial::class)->asked)->toBe([]);
    });

    it('gives the browser a cookie that no script and no other site can use (S-1874)', function () {
        $cookie = $this->enter()->headers->getCookies()[0];

        expect($cookie->isHttpOnly())->toBeTrue()->and($cookie->isSecure())->toBeTrue()->and($cookie->getSameSite())->toBe('strict')
            ->and($cookie->getExpiresTime())->toBe(0)->and($cookie->getName())->toStartWith('__Host-');
    });
});

describe('the server', function () {
    it('says what is missing and looks again on demand (S-1874)', function () {
        $installation = Mockery::mock(Installation::class, [$this->app, app(InstallerState::class)])->makePartial();
        $ready = false;
        $this->app->instance(Installation::class, $installation);
        $installation->shouldReceive('missingExtensions')->andReturnUsing(function () use (&$ready): array {
            return $ready ? [] : ['intl'];
        });
        $installation->shouldReceive('unusableFolders')->andReturnUsing(function () use (&$ready): array {
            return $ready ? [] : [storage_path('logs')];
        });
        $this->enter();

        $this->get(self::AT.'/install')->assertOk()
            ->assertSee('PHP ekstenzija intl nedostaje')
            ->assertSee('storage/logs')
            ->assertSee('Provjeri ponovo')
            ->assertDontSee('name="db_host"', false);

        $ready = true;
        $this->get(self::AT.'/install')->assertSee('name="db_host"', false);
    });

    it('says before the code that it cannot write the file with it (S-1874)', function () {
        File::deleteDirectory(storage_path('app'));

        $this->get(self::AT.'/install')->assertStatus(503)->assertSee('storage/app')->assertDontSee('name="code"', false);
    });

    it('writes a sentence without the extension for languages as well (S-1874)', function () {
        expect(InstallerText::plain('Wait {count, plural, one {# minute} other {# minutes}} for {name}.', ['count' => 5, 'name' => 'x']))->toBe('Wait 5 minutes for x.');
    });

    it('asks for nothing over http and says how to get a certificate (S-1874)', function () {
        foreach (['get', 'post'] as $method) {
            $this->{$method}('http://app.example.com/install', ['step' => 'code', 'code' => 'x'])->assertOk()
                ->assertSee('certifikat')->assertSee('href="https://app.example.com/install"', false)
                ->assertDontSee('<input', false);
        }
        expect(storage_path('app/install-code.txt'))->not->toBeFile();

        // A server in front that ends TLS: the browser is at https.
        $this->get('http://app.example.com/install', ['X-Forwarded-Proto' => 'https'])->assertSee('name="code"', false);
        // An address that leads to no server on the internet.
        $this->get('http://app.example.test/install')->assertSee('name="code"', false);
    });

    it('names an address that cannot be used (S-1874)', function () {
        $this->get('https://localhost/install')->assertOk()->assertSee('app.example.com')->assertDontSee('<input', false);
        $this->get('https://192.0.2.7/install')->assertDontSee('<input', false);
    });

    it('speaks the language of the browser, else Bosnian, and offers all seven (S-1874)', function () {
        $this->get(self::AT.'/install', ['Accept-Language' => 'nl'])->assertSee('lang="bs" dir="ltr"', false)->assertSee('Deutsch')->assertSee('فارسی');
        $this->get(self::AT.'/install', ['Accept-Language' => 'de-AT,de;q=0.9'])->assertSee('lang="de"', false)->assertSee('Geben Sie den Code ein');

        $chosen = $this->get(self::AT.'/install?language=ar')->assertSee('lang="ar" dir="rtl"', false)->assertSee('أدخل الرمز');
        $this->withUnencryptedCookie($chosen->headers->getCookies()[0]->getName(), 'ar')->get(self::AT.'/install', ['Accept-Language' => 'de'])->assertSee('dir="rtl"', false);
        $this->get(self::AT.'/install?language=he')->assertSee('lang="ar"', false);
    });
});

describe('database and mail server', function () {
    it('tries both before anything is kept and says a wrong one without the answer of the server (S-1874)', function (?string $database, bool $mail, string $said) {
        $this->servers($database, $mail);
        $this->enter();

        $response = $this->send($this->connections())->assertUnprocessable()->assertSee($said);

        expect($this->dir.'/.env')->not->toBeFile()
            ->and(app(ServerTrial::class)->asked)->toHaveCount(2)
            // What was typed stays, only the passwords do not.
            ->and((string) $response->getContent())->toContain('value="site_user"')->not->toContain('Synthetic-');
    })->with([
        'database' => ['unreachable', true, 'Baza podataka ne odgovara'],
        'mail server' => [null, false, 'Mail server ne prihvata'],
        'a database in use' => ['filled', true, 'nije prazna'],
    ]);

    it('writes the values with a new key, for its owner only (S-1874)', function () {
        $this->servers();
        $this->enter();
        $nasty = 'a"b\'c\\d$e#f ${APP_NAME} =g';
        $this->send($this->connections(['db_password' => $nasty, 'mail_password' => 'null', 'mail_security' => 'starttls', 'mail_port' => '587']))->assertRedirect('/install');

        expect($this->environment())->toMatchArray([
            'APP_URL' => 'https://app.example.com', 'APP_ENV' => 'production', 'APP_DEBUG' => 'false',
            'DB_CONNECTION' => 'mariadb', 'DB_HOST' => 'db.example.com', 'DB_PORT' => '3306', 'DB_DATABASE' => 'site', 'DB_USERNAME' => 'site_user', 'DB_PASSWORD' => $nasty,
            // "null" alone would be read as nothing.
            'MAIL_SCHEME' => 'smtp', 'MAIL_PORT' => '587', 'MAIL_REQUIRE_TLS' => 'true', 'MAIL_PASSWORD' => '"null"', 'MAIL_FROM_ADDRESS' => 'noreply@example.com',
        ])->and($this->environment()['APP_KEY'])->toMatch('#^base64:[A-Za-z0-9+/]{43}=$#')
            ->and((string) file_get_contents($this->dir.'/.env'))->not->toMatch('/^[A-Z_]+=.*CHANGE-ME/m');
        if (PHP_OS_FAMILY !== 'Windows') {
            expect(fileperms($this->dir.'/.env') & 0777)->toBe(0600);
        }
    });

    it('never writes over an existing file (S-1874)', function () {
        file_put_contents($this->dir.'/.env', "APP_KEY=kept\n");

        expect(app(Installation::class)->writeEnvironment(['APP_URL' => self::AT]))->toBeFalse()
            ->and(file_get_contents($this->dir.'/.env'))->toBe("APP_KEY=kept\n");
        // A file somebody else wrote is not continued by the page either.
        config(['database.default' => $this->usual['database.default'], 'session.driver' => 'array', 'app.key' => $this->usual['app.key']]);
        $this->get(self::AT.'/install')->assertNotFound();
    });

    it('refuses what would write lines of its own or change where it connects to (S-1874)', function (string $field, string $value) {
        $this->servers();
        $this->enter();

        $this->send($this->connections([$field => $value]))->assertUnprocessable()->assertSee('id="'.$field.'-error"', false)->assertSee('aria-describedby="'.$field.'-error"', false);

        expect(app(ServerTrial::class)->asked)->toBe([])->and($this->dir.'/.env')->not->toBeFile();
    })->with([
        'a line in a password' => ['db_password', "x\nAPP_DEBUG=true"],
        'a second value in the server' => ['db_host', 'db.example.com;port=1'],
        'a second value in the name' => ['db_name', 'site;host=other'],
        'no port' => ['db_port', '70000'],
        'no server' => ['mail_host', ''],
        'no address' => ['mail_from', 'nobody'],
        'no encryption' => ['mail_security', 'none'],
        'no text' => ['mail_password', "\xff\xfe"],
    ]);

    it('refuses while the command runs (S-1874)', function () {
        $this->servers();
        $this->enter();
        $lock = app(Installation::class)->lock();

        try {
            $this->send($this->connections())->assertConflict()->assertSee('je u toku');
        } finally {
            app(Installation::class)->unlock($lock);
        }
        expect($this->dir.'/.env')->not->toBeFile();
    });

    it('changes nothing when the database holds a company, and says that the old file has to be put back (S-1874)', function () {
        // The database of these tests holds a company.
        $default = $this->usual['database.default'];
        $this->app->instance(ServerTrial::class, new class($default) extends ServerTrial
        {
            public function __construct(private readonly string $default) {}

            protected function connect(array $with): Connection
            {
                return DB::connection($this->default);
            }

            public function mail(array $with): bool
            {
                return true;
            }
        });
        $before = DB::connection($default)->table('migrations')->count();
        $this->enter();

        $this->send($this->connections())->assertUnprocessable()->assertSee('staru datoteku .env', false);

        expect($this->dir.'/.env')->not->toBeFile()
            ->and(DB::connection($default)->table('migrations')->count())->toBe($before)
            ->and(DB::connection($default)->table('tenants')->count())->toBe(1);
    });

    it('goes on with the next open step for the same code in another browser, and shows no password again (S-1874)', function () {
        $this->emptyDatabase();
        $this->servers();
        $this->enter();
        $this->send($this->connections())->assertRedirect('/install');
        $this->restart();
        $code = $this->code();

        $this->unencryptedCookies = [];
        $this->get(self::AT.'/install')->assertSee('name="code"', false);
        $this->enter($code)->assertRedirect('/install');
        $page = $this->get(self::AT.'/install')->assertSee('<progress', false)->assertDontSee('name="db_password"', false);
        expect((string) $page->getContent())->not->toContain('Synthetic-');
    });

    it('says when the database is gone later, without its answer (S-1874)', function () {
        $this->servers();
        $this->enter();
        $this->send($this->connections());
        $this->restart('nowhere');

        $this->get(self::AT.'/install')->assertStatus(503)->assertSee('.env')->assertDontSee('nowhere')->assertDontSee('site_user');
    });

    it('writes no password into the log (S-1874)', function () {
        Log::spy();
        $this->enter();
        // Nothing listens there.
        $this->send($this->connections(['db_host' => '127.0.0.1', 'db_port' => '1', 'mail_host' => '127.0.0.1', 'mail_port' => '1']))
            ->assertUnprocessable()->assertSee('Baza podataka ne odgovara')->assertSee('Mail server ne prihvata');

        foreach (['error', 'warning', 'info', 'critical', 'debug', 'log'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    });
});

describe('a real server', function () {
    beforeEach(function () {
        $this->real = config('database.connections.'.$this->usual['database.default']);
        $this->with = ['host' => $this->real['host'] ?? '', 'port' => (string) ($this->real['port'] ?? ''), 'name' => $this->real['database'] ?? '', 'user' => $this->real['username'] ?? '', 'password' => (string) ($this->real['password'] ?? '')];
    });

    it('sees that it is in use and tells MySQL from MariaDB (S-1874)', function () {
        $trial = app(ServerTrial::class);

        // The company of this test is not committed, so another connection sees the tables only.
        expect($trial->database($this->with))->toBe(['driver' => $this->usual['database.default'], 'problem' => 'filled'])
            ->and($trial->database(['password' => 'wrong-one'] + $this->with)['problem'])->toBe('unreachable')
            ->and(config('database.connections.installer'))->toBeNull();
    });
})->skip(fn (): bool => ! in_array(env('DB_CONNECTION'), ['mysql', 'mariadb'], true), 'MySQL and MariaDB only');

describe('installations that are there already', function () {
    it('opens nothing where the settings come without a file, or the file came by the command (S-1874)', function (bool $file) {
        config(['database.default' => $this->usual['database.default'], 'cache.default' => 'array', 'session.driver' => 'array', 'app.key' => $this->usual['app.key']]);
        if ($file) {
            file_put_contents($this->dir.'/.env', "APP_URL=http://localhost\n");
        }

        $this->get('/install')->assertNotFound()->assertDontSee('name="code"', false);
        $this->get('/login')->assertOk();
        expect(storage_path('app/install-code.txt'))->not->toBeFile();
    })->with(['without a file' => [false], 'with a file' => [true]]);
});
