<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers;

use App\Backup\BackupFile;
use App\Domain\Money\Currencies;
use App\I18n\Countries;
use App\I18n\Locales;
use App\Installation\Installation;
use App\Installation\InstallerState;
use App\Installation\InstallerText;
use App\Installation\ServerTrial;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantUrls;
use App\Tenancy\Workspaces;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as Page;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

/**
 * The pages of the installer (S-1874, S-1875), asked by OfferInstaller while
 * nothing is installed. No session and no key: a file of the state says how
 * far the installation is, and the code that only the owner of the files can
 * read stands before everything. The company comes last, because from then on
 * these pages do not exist. Answers are made without response(), which builds
 * the session, and that needs the key.
 */
final class InstallerController extends Controller
{
    private const string PATH = '/install';

    /** Seconds in which one request makes tables; most hosting ends a page after 30. */
    private const int SECONDS = 10;

    /** The steps with a number, in their order. */
    private const array STEPS = ['server', 'connections', 'tables', 'backup', 'scheduler', 'company'];

    /** What goes into .env, by the field. */
    private const array NAMES = [
        'db_host' => 'DB_HOST', 'db_port' => 'DB_PORT', 'db_name' => 'DB_DATABASE', 'db_user' => 'DB_USERNAME', 'db_password' => 'DB_PASSWORD',
        'mail_host' => 'MAIL_HOST', 'mail_port' => 'MAIL_PORT', 'mail_user' => 'MAIL_USERNAME', 'mail_password' => 'MAIL_PASSWORD', 'mail_from' => 'MAIL_FROM_ADDRESS',
    ];

    public function __construct(
        private readonly Installation $installation,
        private readonly InstallerState $state,
        private readonly InstallerText $text,
        private readonly ServerTrial $trial,
    ) {}

    public function __invoke(Request $request): Response
    {
        // Texts and messages about fields are built with parts that need a key. Without .env they get one
        // for this answer only: nothing made with it is kept.
        $key = config('app.key');
        if (blank($key)) {
            config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        }
        $response = $this->answer($request);
        config(['app.key' => $key]);
        // Codes, keys and the link for the password stay in no cache.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function answer(Request $request): Response
    {
        $reads = in_array($request->getMethod(), ['GET', 'HEAD'], true);
        if ($reads && $request->is('install/steps.js')) {
            return new Page(InstallerText::asset('js/installer.js'), 200, ['Content-Type' => 'text/javascript; charset=UTF-8']);
        }
        if (! $request->is('install')) {
            return $reads ? new RedirectResponse(self::PATH) : $this->unknown();
        }

        $this->text->speak($request);
        $response = $this->page($request, $reads);
        if ($request->query('language') === $this->text->locale()) {
            $response->headers->setCookie(new Cookie(InstallerText::COOKIE, $this->text->locale(), 0, '/', null, $this->isSecure($request), true, false, Cookie::SAMESITE_STRICT));
        }

        return $response;
    }

    private function page(Request $request, bool $reads): Response
    {
        // Before the code: over http even that would travel readable.
        $problem = $this->installation->addressProblem($this->address($request));
        if ($problem !== null) {
            return $this->show('address', ['problem' => $problem, 'secure' => 'https://'.$request->getHost().self::PATH]);
        }
        if (! $this->state->ready()) {
            return new Page(view('installer.blocked', ['text' => $this->text]), 503);
        }

        $cookie = $this->isSecure($request) ? '__Host-setup' : 'setup';
        $browser = $request->cookies->all()[$cookie] ?? null;
        if (! is_string($browser) || ! $this->state->knows($browser)) {
            return $this->code($request, $cookie);
        }

        $step = $this->step();
        if ($step === null) {
            return $this->unknown();
        }
        $form = hash_hmac('sha256', 'form', $browser);
        view()->share('form', $form);
        if ($reads) {
            return $this->show($step);
        }
        // Another tab was faster, or the request comes from a page elsewhere.
        if ($this->typed($request, 'step') !== $step || ! hash_equals($form, $this->typed($request, 'form'))) {
            return new RedirectResponse(self::PATH, 303);
        }

        return match ($step) {
            'connections' => $this->connect($request),
            'tables' => $this->tables(),
            'backup' => $this->backup($request),
            'scheduler' => $this->next(['went_on' => true]),
            'company' => $this->company($request, $cookie),
            default => new RedirectResponse(self::PATH, 303),
        };
    }

    /** The first step that is not done, null when a company exists. */
    private function step(): ?string
    {
        $written = is_file(app()->environmentFilePath());
        if ($this->installation->missingExtensions($written ? config()->string('database.default') : 'mysql') !== [] || $this->installation->unusableFolders() !== []) {
            return 'server';
        }
        if (! $written) {
            return 'connections';
        }
        try {
            DB::connection()->getPdo();
            if (DB::connection()->getSchemaBuilder()->hasTable('tenants') && Tenant::query()->exists()) {
                // Made by the command in the meantime, or the last answer did not come to its end.
                $this->installation->close();

                return null;
            }
        } catch (Throwable) {
            return 'down';
        }

        return match (true) {
            $this->state->get('prepared') !== true => 'tables',
            $this->state->get('backup') !== 'done' => 'backup',
            $this->state->get('went_on') !== true => 'scheduler',
            default => 'company',
        };
    }

    private function code(Request $request, string $cookie): Response
    {
        $wrong = false;
        if ($this->typed($request, 'step') === 'code') {
            $token = $this->state->enter($this->typed($request, 'code'));
            if ($token !== null) {
                $response = new RedirectResponse(self::PATH, 303);
                $response->headers->setCookie(new Cookie($cookie, $token, 0, '/', null, $this->isSecure($request), true, false, Cookie::SAMESITE_STRICT));

                return $response;
            }
            $wrong = true;
        }
        $minutes = (int) ceil($this->state->waits() / 60);

        return $this->show('code', ['wrong' => $wrong, 'minutes' => $minutes], $minutes > 0 ? 429 : ($wrong ? 422 : 200));
    }

    private function connect(Request $request): Response
    {
        $data = $this->fields($request, [...array_keys(self::NAMES), 'mail_security'], ['db_password', 'mail_password']);
        $line = ['string', 'max:255', $this->oneLine()];
        $host = ['required', ...$line, 'regex:/^[A-Za-z0-9._:\[\]-]+$/'];
        $validator = Validator::make($data, [
            'db_host' => $host,
            'db_port' => ['required', 'integer', 'between:1,65535'],
            // A semicolon would begin another value of the connection.
            'db_name' => ['required', ...$line, 'not_regex:/;/'],
            'db_user' => ['required', ...$line],
            'db_password' => ['nullable', ...$line],
            'mail_host' => $host,
            'mail_port' => ['required', 'integer', 'between:1,65535'],
            'mail_security' => ['required', Rule::in(['smtps', 'starttls'])],
            'mail_user' => ['required', ...$line],
            'mail_password' => ['required', ...$line],
            'mail_from' => ['required', ...$line, 'email:rfc'],
        ], [], [
            'db_host' => __('core:installer.host'), 'db_port' => __('core:installer.port'), 'db_name' => __('core:installer.db_name'), 'db_user' => __('core:installer.user'), 'db_password' => __('core:installer.password'),
            'mail_host' => __('core:installer.host'), 'mail_port' => __('core:installer.port'), 'mail_security' => __('core:installer.mail_security'), 'mail_user' => __('core:installer.user'), 'mail_password' => __('core:installer.password'), 'mail_from' => __('core:installer.mail_from'),
        ]);
        $values = array_diff_key($data, ['db_password' => 0, 'mail_password' => 0]);
        if ($validator->fails()) {
            return $this->show('connections', ['values' => $values, 'errors' => $this->first($validator->errors()->toArray())], 422);
        }

        return $this->alone('connections', ['values' => $values], function () use ($request, $data, $values): Response {
            $scheme = $data['mail_security'] === 'smtps' ? 'smtps' : 'smtp';
            $database = $this->trial->database(['host' => $data['db_host'], 'port' => $data['db_port'], 'name' => $data['db_name'], 'user' => $data['db_user'], 'password' => $data['db_password']]);
            $mail = $this->trial->mail(['scheme' => $scheme, 'host' => $data['mail_host'], 'port' => $data['mail_port'], 'user' => $data['mail_user'], 'password' => $data['mail_password']]);
            if ($database['problem'] !== null || ! $mail) {
                return $this->show('connections', ['values' => $values, 'database' => $database['problem'], 'mail' => ! $mail], 422);
            }

            $settings = ['APP_URL' => $this->address($request), 'DB_CONNECTION' => $database['driver'], 'MAIL_SCHEME' => $scheme];
            foreach (self::NAMES as $field => $name) {
                $settings[$name] = $data[$field];
            }
            // The state first: without it nobody could go on once the file is there.
            $kept = $this->state->set(['environment' => true, 'rights' => null, 'prepared' => null, 'backup' => null, 'scheduler' => null, 'went_on' => null])
                && $this->installation->writeEnvironment($settings);

            return $kept ? new RedirectResponse(self::PATH, 303) : $this->show('connections', ['values' => $values, 'unwritten' => true], 503);
        });
    }

    private function tables(): Response
    {
        return $this->alone('tables', [], function (): Response {
            try {
                $tables = $this->installation->tables();
                if ($tables['done'] < $tables['total']) {
                    $this->installation->makeTables(self::SECONDS);
                } elseif ($this->state->get('rights') !== true) {
                    Artisan::call('projektrack:permissions:sync');
                    $this->state->set(['rights' => true]);
                } else {
                    Artisan::call('projektrack:strings:cache');
                    $this->state->set(['prepared' => true]);
                }
            } catch (Throwable $e) {
                Log::error('A step of the installation failed', ['reason' => $e->getMessage()]);

                return $this->show('tables', ['failed' => true], 500);
            }

            return new RedirectResponse(self::PATH, 303);
        });
    }

    private function backup(Request $request): Response
    {
        if ($this->typed($request, 'choice') !== 'make') {
            return $this->next(['backup' => 'done']);
        }

        return $this->alone('backup', [], function (): Response {
            $keys = BackupFile::generateKeys();
            if (! $this->installation->keepBackupKeys($keys)) {
                return $this->show('backup', ['unwritten' => true], 503);
            }
            $this->state->set(['backup' => 'made']);
            $text = implode("\r\n", [$this->text->get('core:installer.backup_file_secret'), $keys['secret'], '', $this->text->get('core:installer.backup_file_verify'), $keys['verify'], '']);

            return new Page($text, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="backup-secret-key.txt"']);
        });
    }

    private function company(Request $request, string $cookie): Response
    {
        $data = $this->fields($request, ['company', 'country', 'locale', 'currency', 'admin_name', 'admin_email']);
        $data['admin_email'] = Str::lower($data['admin_email']);
        $validator = Validator::make($data, [
            'company' => ['required', 'string', 'max:200', $this->oneLine()],
            'country' => ['required', Rule::in(Countries::CODES)],
            'locale' => ['required', Rule::in(app(Locales::class)->reviewed())],
            'currency' => ['required', Rule::in(Currencies::OFFERED)],
            'admin_name' => ['required', 'string', 'max:200', $this->oneLine()],
            'admin_email' => ['required', 'string', 'max:254', $this->oneLine(), 'email:rfc'],
        ], [], [
            'company' => __('core:installer.company_name'), 'country' => __('core:installer.country'), 'locale' => __('core:installer.language'),
            'currency' => __('core:installer.currency'), 'admin_name' => __('core:installer.admin_name'), 'admin_email' => __('core:installer.admin_email'),
        ]);
        if ($validator->fails()) {
            return $this->show('company', ['values' => $data, 'errors' => $this->first($validator->errors()->toArray())], 422);
        }

        return $this->alone('company', ['values' => $data], function () use ($data, $cookie): Response {
            // The command could have been faster before this request had the lock.
            if (Tenant::query()->exists()) {
                $this->installation->close();

                return $this->unknown();
            }
            try {
                $tenant = app(Workspaces::class)->open([
                    'slug' => trim(substr(Str::slug($data['company']), 0, 60), '-') ?: 'company',
                    'name' => $data['company'],
                    'domain' => strtolower((string) parse_url(config()->string('app.url'), PHP_URL_HOST)),
                    'admin_email' => $data['admin_email'],
                    'admin_name' => $data['admin_name'],
                    'locale' => $data['locale'],
                    'country' => $data['country'],
                    'currency' => $data['currency'],
                    'timezone' => Countries::timezone($data['country']),
                ], ['by' => 'installer']);
            } catch (Throwable $e) {
                Log::error('The company could not be created', ['reason' => $e->getMessage()]);

                return $this->show('company', ['values' => $data, 'failed' => true], 500);
            }
            // From here on the pages do not exist any more; this answer is the last one.
            $this->installation->close();
            [$link, $mailed] = $this->link($tenant, $data['admin_email']);

            $response = $this->show('done', ['company' => $data['company'], 'email' => $data['admin_email'], 'link' => $link, 'mailed' => $mailed, 'minutes' => config()->integer('auth.passwords.users.expire', 60)]);
            $response->headers->clearCookie($cookie, '/', null, str_starts_with($cookie, '__Host-'), true, Cookie::SAMESITE_STRICT);

            return $response;
        });
    }

    /**
     * The link to set the password, the same on the page and in the mail.
     *
     * @return array{string, bool}
     */
    private function link(Tenant $tenant, string $email): array
    {
        $root = (string) app(TenantUrls::class)->root($tenant);
        $token = null;
        $send = function (User $user, #[\SensitiveParameter] string $made) use (&$token): void {
            $token = $made;
            $user->sendPasswordResetNotification($made);
        };
        try {
            $mailed = app(TenantContext::class)->run($tenant, fn (): string => Password::broker()->sendResetLink(['email' => $email], $send)) === Password::RESET_LINK_SENT;
        } catch (Throwable $e) {
            // The company is there and the link on the page is valid.
            Log::error('The mail with the link for the password could not be handed over', ['reason' => $e::class]);
            $mailed = false;
        }

        // Without a link there is still the way of everybody who forgot the password.
        return [$root.($token === null ? route('password.request', [], false) : route('password.reset', ['token' => $token, 'email' => $email], false)), $mailed];
    }

    /**
     * One installation at a time, by this page or by the command.
     *
     * @param  array<string, mixed>  $page  what the page shows when another one runs
     * @param  Closure(): Response  $do
     */
    private function alone(string $step, array $page, Closure $do): Response
    {
        $lock = $this->installation->lock();
        if (! is_resource($lock)) {
            return $this->show($step, ['busy' => true] + $page, 409);
        }
        try {
            return $do();
        } finally {
            $this->installation->unlock($lock);
        }
    }

    /** @param  array<string, mixed>  $steps */
    private function next(array $steps): RedirectResponse
    {
        $this->state->set($steps);

        return new RedirectResponse(self::PATH, 303);
    }

    /** @param  array<string, mixed>  $with */
    private function show(string $step, array $with = [], int $status = 200): Response
    {
        $number = array_search($step, self::STEPS, true);

        return new Page(view()->file(resource_path("views/installer/{$step}.blade.php"), [
            ...match ($step) {
                'server' => [
                    'extensions' => $this->installation->missingExtensions('mysql'),
                    'folders' => array_map(fn (string $folder): string => ltrim(str_replace([base_path(), '\\'], ['', '/'], str_replace(storage_path(), base_path('storage'), $folder)), '/'), $this->installation->unusableFolders()),
                ],
                'tables' => $this->progress(),
                'backup' => ['made' => $this->state->get('backup') === 'made'],
                'scheduler' => ['line' => $this->line(), 'scheduler' => $this->state->get('scheduler')],
                'company' => ['countries' => $this->countries(), 'locales' => array_intersect_key($this->text->languages(), array_flip(app(Locales::class)->reviewed())), 'currencies' => Currencies::OFFERED],
                'down' => [],
                default => [],
            },
            'text' => $this->text,
            't' => $this->text->get(...),
            'step' => $step,
            'number' => $number === false ? null : $number + 1,
            'steps' => count(self::STEPS),
            'values' => [],
            'errors' => [],
            ...$with,
        ]), $step === 'down' ? 503 : $status);
    }

    /** @return array{done: int, total: int} the migrations, then the rights and the texts */
    private function progress(): array
    {
        try {
            $tables = $this->installation->tables();
        } catch (Throwable) {
            $tables = ['done' => 0, 'total' => 1];
        }

        return ['done' => $tables['done'] + ($this->state->get('rights') === true ? 1 : 0), 'total' => $tables['total'] + 2];
    }

    /** The line for cron, with the PHP of this installation as far as it can be found. */
    private function line(): string
    {
        $php = PHP_BINDIR.'/php'.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;
        $php = @is_executable($php) ? $php : ((new PhpExecutableFinder)->find(false) ?: 'php');
        $quote = fn (string $path): string => preg_match('#^[A-Za-z0-9_./:\\\\-]+$#', $path) === 1 ? $path : "'".str_replace("'", "'\\''", $path)."'";

        return '* * * * * '.$quote($php).' '.$quote(base_path('artisan')).' schedule:run >/dev/null 2>&1';
    }

    /** @return array<string, string> */
    private function countries(): array
    {
        $names = [];
        foreach (Countries::CODES as $code) {
            $names[$code] = Countries::name($code, $this->text->locale());
        }
        (new \Collator($this->text->locale()))->asort($names);

        return $names;
    }

    /** The address the browser is at. */
    private function address(Request $request): string
    {
        return ($this->isSecure($request) ? 'https' : 'http').'://'.strtolower($request->getHttpHost());
    }

    /** A server in front that ends TLS says so; it is not in the settings yet. Who claims it falsely only fools himself. */
    private function isSecure(Request $request): bool
    {
        return $request->isSecure() || strtolower((string) $request->headers->get('X-Forwarded-Proto')) === 'https';
    }

    /** The bare answer of an unknown address; the usual page for it could not be built yet. */
    private function unknown(): Response
    {
        return new Page('Not Found', 404, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }

    private function typed(Request $request, string $field): string
    {
        $value = $request->request->all()[$field] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * @param  list<string>  $names
     * @param  list<string>  $exact  passwords: a space at the end belongs to them
     * @return array<string, string>
     */
    private function fields(Request $request, array $names, array $exact = []): array
    {
        $data = [];
        foreach ($names as $name) {
            $data[$name] = in_array($name, $exact, true) ? $this->typed($request, $name) : trim($this->typed($request, $name));
        }

        return $data;
    }

    /** Text of one line: a second one would be a setting of its own in .env. */
    private function oneLine(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match('/^[^\x00-\x1f\x7f]*\z/u', $value) !== 1) {
                $fail(__('validation.regex'));
            }
        };
    }

    /**
     * @param  array<string, array<array-key, string>>  $errors
     * @return array<string, string>
     */
    private function first(array $errors): array
    {
        return array_map(fn (array $messages): string => (string) reset($messages), $errors);
    }
}
