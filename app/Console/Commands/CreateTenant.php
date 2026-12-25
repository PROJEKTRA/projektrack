<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Console\Commands;

use App\I18n\Locales;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantScope;
use App\Tenancy\Workspaces;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;

/**
 * Creates a tenant with its address and first administrator on a running
 * instance (S-0923, delivery runbook). The administrator gets a one-time
 * setup link by mail and sets their own password and second factor: the
 * operator never knows the password and the link is never printed.
 */
class CreateTenant extends Command
{
    protected $signature = 'projektrack:tenant:create
        {--slug= : Short technical name, for example "acme"}
        {--name= : Company name shown to users}
        {--domain= : Host name the tenant is served at, for example app.example.com}
        {--admin-email= : Address of the first administrator; the setup link goes there}
        {--admin-name= : Name of the first administrator}
        {--locale=bs : Default language}
        {--country=BA : Country code (ISO 3166-1 alpha-2)}
        {--currency=BAM : Base currency (ISO 4217)}
        {--timezone=Europe/Sarajevo : Time zone}';

    protected $description = 'Create a tenant with its address and first administrator, who gets a setup link by mail';

    public function handle(TenantContext $context, Locales $locales, Workspaces $workspaces): int
    {
        $input = [
            'slug' => $this->option('slug'),
            'name' => $this->option('name'),
            'domain' => is_string($this->option('domain')) ? strtolower(rtrim($this->option('domain'), '.')) : null,
            'admin_email' => is_string($email = $this->option('admin-email')) ? mb_strtolower(trim($email)) : $email,
            'admin_name' => $this->option('admin-name'),
            'locale' => $this->option('locale'),
            'country' => $this->option('country'),
            'currency' => $this->option('currency'),
            'timezone' => $this->option('timezone'),
        ];

        $validator = Validator::make($input, [
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'name' => ['required', 'string', 'max:200'],
            'domain' => ['required', 'string', 'max:253', 'regex:/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/'],
            'admin_email' => ['required', 'string', 'max:254', 'email:rfc'],
            'admin_name' => ['required', 'string', 'max:200'],
            'locale' => ['required', 'string', fn (string $attribute, mixed $value, \Closure $fail) => (is_string($value) && in_array(Locales::normalize($value), $locales->reviewed(), true)) || $fail('Unknown or unavailable locale.')],
            'country' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'timezone' => ['required', 'string', 'timezone:all'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        /** @var array{slug: string, name: string, domain: string, admin_email: string, admin_name: string, locale: string, country: string, currency: string, timezone: string} $data */
        $data = $validator->validated();

        // The setup link must leave by mail, never into a log or nowhere.
        if (app()->environment('production') && ! $this->mailDelivers()) {
            $this->error('Mail delivery is not configured (MAIL_MAILER and MAIL_HOST). Configure it first: the setup link goes by mail.');

            return self::FAILURE;
        }

        if (Tenant::query()->where('slug', $data['slug'])->exists()) {
            $this->error('A tenant with this slug exists already.');

            return self::FAILURE;
        }

        if (TenantDomain::withoutGlobalScope(TenantScope::class)->where('host', $data['domain'])->exists()) {
            $this->error('This host name is in use already.');

            return self::FAILURE;
        }

        $tenant = $workspaces->open($data, ['by' => 'console']);

        $status = $context->run($tenant, fn (): string => Password::broker()->sendResetLink(['email' => $data['admin_email']]));

        $this->info("Tenant {$tenant->slug} created at {$data['domain']}.");

        if ($status !== Password::RESET_LINK_SENT) {
            $this->warn('The setup link could not be sent. The administrator can use "Forgot password" on the sign-in page.');

            return self::FAILURE;
        }

        $this->line('A setup link was sent to the administrator. It is valid for '.config()->integer('auth.passwords.users.expire', 60).' minutes.');

        return self::SUCCESS;
    }

    private function mailDelivers(): bool
    {
        $mailer = config('mail.default');

        return match ($mailer) {
            'smtp' => is_string(config('mail.mailers.smtp.host')) && config('mail.mailers.smtp.host') !== '',
            'log', 'array', null => false,
            default => true,
        };
    }
}
