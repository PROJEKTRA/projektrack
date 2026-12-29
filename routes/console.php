<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Api\ApiTokens;
use App\Api\OpenApiDocument;
use App\Audit\AuditAnchor;
use App\Audit\AuditLog;
use App\Audit\ChainVerifier;
use App\Audit\VerificationResult;
use App\Auth\LoginThrottle;
use App\Auth\PasswordTokens;
use App\Auth\TwoFactor\ResetTwoFactor;
use App\Authorization\PermissionCatalog;
use App\Backup\BackupFile;
use App\Backup\Backups;
use App\Doctor\Doctor;
use App\Doctor\DoctorAccess;
use App\Doctor\Finding;
use App\Files\MalwareScan;
use App\Files\OrphanBlobs;
use App\Files\Rescan;
use App\I18n\Locales;
use App\I18n\StringCatalog;
use App\Installation\InstallerState;
use App\Integrations\OauthGrant;
use App\Integrations\Webhooks;
use App\Licensing\InstanceId;
use App\Licensing\InstanceLicense;
use App\Licensing\InvalidLicense;
use App\Licensing\Trial;
use App\Models\SignUp;
use App\Models\StoredFile;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Modules\EditionNotLicensed;
use App\Modules\ModuleRegistry;
use App\Modules\TenantModules;
use App\Notifications\Digests;
use App\Release\ReleaseVerifier;
use App\SharedLinks\SharedLinks;
use App\Tenancy\Addresses;
use App\Tenancy\TenantContext;
use App\Tenancy\TenantResolver;
use App\Tenancy\TenantScope;
use App\Update\ReleaseCheck;
use App\Update\VersionList;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

Artisan::command('projektrack:permissions:sync', function (PermissionCatalog $catalog) {
    $count = $catalog->sync();
    $this->info("{$count} permissions registered.");
})->purpose('Write the permissions of the core and all installed modules to the permission catalog');

// Backups on plain hosting. The secret key is shown once and never stored here.
Artisan::command('projektrack:backup:key', function () {
    $keys = BackupFile::generateKeys();
    $this->line('In .env:');
    $this->line('BACKUP_PUBLIC_KEY='.$keys['public']);
    $this->line('BACKUP_SIGNING_KEY='.$keys['signing']);
    $this->newLine();
    $this->warn('Keep this secret key away from the server (password vault). Without it no backup can be read:');
    $this->line($keys['secret']);
    $this->newLine();
    $this->warn('Keep this verify key with it. A restore checks with it that the backup was made by this installation:');
    $this->line($keys['verify']);
})->purpose('Create the key pair for encrypted backups');

Artisan::command('projektrack:backup', function (Backups $backups) {
    $key = config('backup.public_key');
    if (! is_string($key) || $key === '') {
        $this->error('BACKUP_PUBLIC_KEY is empty. Run projektrack:backup:key first.');

        return 1;
    }
    $signing = config('backup.signing_key');
    $signing = is_string($signing) && $signing !== '' ? $signing : null;
    if ($signing === null) {
        $this->warn('BACKUP_SIGNING_KEY is empty, so this backup is not signed and a restore cannot check where it comes from. Run projektrack:backup:key for a new key set.');
    }
    try {
        $file = $backups->create($key, $signing);
    } catch (RuntimeException $e) {
        Log::error('Backup failed', ['reason' => $e->getMessage()]);
        $this->error($e->getMessage());

        return 1;
    }
    $backups->prune(config()->integer('backup.keep_days'));
    foreach (Tenant::query()->get() as $tenant) {
        app(TenantContext::class)->run($tenant, fn () => app(AuditLog::class)->record('backup.created', null, ['file' => basename($file)]));
    }
    $this->info('Written '.$file.'. Copy it off the server.');
    $this->line('SHA-256 '.hash_file('sha256', $file).' (note it elsewhere: restore only a file with this value)');

    return 0;
})->purpose('Back up database and files into one encrypted file');

Artisan::command('projektrack:restore {file : Backup file} {--key-file= : File with the secret key; delete it afterwards} {--verify-key= : Verify key of the installation that made the backup} {--unsigned : Restore a backup without a signature (made before signing keys)} {--accept-unsigned : Confirms --unsigned although this installation signs its backups}', function (Backups $backups) {
    $file = $this->argument('file');
    $keyFile = $this->option('key-file');
    if (! is_string($file) || ! is_string($keyFile) || ! is_file($keyFile)) {
        $this->error('Give the backup file and --key-file.');

        return 1;
    }
    $verify = $this->option('verify-key');
    $verify = is_string($verify) && $verify !== '' ? $verify : null;
    if ($verify === null && $this->option('unsigned') !== true) {
        $this->error('Give --verify-key, so the restore checks that the backup was made by your installation. Only for a backup made without a signing key: --unsigned.');

        return 1;
    }
    if ($verify === null) {
        // This installation signs its backups: an unsigned one may come from anyone with the public key.
        $signing = config('backup.signing_key');
        if (is_string($signing) && $signing !== '' && $this->option('accept-unsigned') !== true) {
            $this->error('This installation signs its backups (BACKUP_SIGNING_KEY is set), so an unsigned backup is not its own or is older than the signing key. Restore it only if you know where it comes from, with --unsigned --accept-unsigned.');

            return 1;
        }
        $this->warn('Restoring without a signature check: nothing proves that this backup was made by your installation.');
    }
    try {
        $leftover = $backups->restore($file, (string) file_get_contents($keyFile), $verify);
    } catch (RuntimeException $e) {
        $this->error($e->getMessage());

        return 1;
    }
    foreach (Tenant::query()->get() as $tenant) {
        app(TenantContext::class)->run($tenant, fn () => app(AuditLog::class)->record('backup.restored', null, ['file' => basename($file), 'signed' => $verify !== null]));
    }
    $this->call('projektrack:audit:verify');
    if ($leftover !== null) {
        $this->warn($leftover);
    }
    if ($backups->failedMails > 0) {
        $this->warn("{$backups->failedMails} mail(s) were queued when the backup was made and are marked as failed. Send them again from the invoice.");
    }
    $this->info('Restored. API tokens and shared links are expired. Use the .env of the old installation (APP_KEY), then delete the key file.');

    return 0;
})->purpose('Restore a backup into an empty installation of the same version');

Schedule::command('projektrack:backup')->dailyAt('02:30')->withoutOverlapping(120)->when(fn (): bool => config('backup.public_key') !== '');

// A module that arrived with an update, for one existing company (S-0939). New companies start with all of them.
Artisan::command('projektrack:modules:enable {tenant : Slug of the tenant} {module : Key of the module, for example crm}', function (TenantContext $context, ModuleRegistry $registry) {
    $tenant = Tenant::query()->where('slug', $this->argument('tenant'))->first();
    $key = $this->argument('module');
    if ($tenant === null || ! is_string($key) || ! $registry->has($key)) {
        $this->error('Unknown tenant or module.');

        return 1;
    }

    try {
        $plan = $context->run($tenant, fn (): array => app(TenantModules::class)->enable($key));
    } catch (EditionNotLicensed $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $this->info($plan === [] ? 'Already on.' : 'Switched on: '.implode(', ', $plan));

    return 0;
})->purpose('Switch on a module for a tenant, with everything it requires');

Artisan::command('projektrack:audit:verify {--tenant= : Verify only this tenant id}', function (ChainVerifier $verifier, AuditAnchor $anchor) {
    $only = $this->option('tenant');
    // Tenant ids are lower case; typed otherwise, the entries or the anchor would not be found.
    $tenants = is_string($only) && $only !== '' ? [strtolower($only)] : $verifier->tenants();
    $failures = 0;

    foreach ($tenants as $tenantId) {
        $result = $verifier->verify($tenantId);

        if ($result->intact) {
            $this->line("{$tenantId}: intact, {$result->checked} entries.");
            if (! $result->anchored) {
                $this->warn("{$tenantId}: the anchor is missing or behind the newest entry, so a cut of the newest entries would pass. The next entry writes it; if this stays, check that ".dirname($anchor->path($tenantId)).' can be written.');
                Log::warning('Audit anchor missing or behind', ['tenant_id' => $tenantId]);
            }

            continue;
        }

        $failures++;
        $this->error("{$tenantId}: BROKEN at entry {$result->brokenAtSeq} ({$result->problem}), {$result->checked} entries intact before it.");
        if ($result->problem === VerificationResult::ANCHOR) {
            $this->line('The anchor outside the database names an entry that is gone or changed, or was not written with the key of this installation. Only if the database was replaced on purpose (new installation, import) or the file is damaged: remove '.$anchor->path($tenantId).' and run this again.');
        }
        Log::critical('Audit chain broken', ['tenant_id' => $tenantId, 'seq' => $result->brokenAtSeq, 'problem' => $result->problem]);
    }

    return $failures === 0 ? 0 : 1;
})->purpose('Recompute the audit hash chains and report the first broken entry');

Artisan::command('projektrack:strings:cache', function (StringCatalog $catalog, Locales $locales) {
    foreach ($catalog->compile($locales->known()) as $locale => $count) {
        $this->line("{$locale}: {$count} strings compiled.");
    }
})->purpose('Compile the shipped strings of every locale for fast loading');

Artisan::command('projektrack:strings:clear', function (StringCatalog $catalog) {
    $catalog->clear();
    $this->info('Compiled strings removed.');
})->purpose('Remove the compiled strings; they are read from the language files again');

Artisan::command('projektrack:auth:unlock {tenant : Slug of the tenant} {email : Address of the locked account}', function (TenantContext $context) {
    $tenant = Tenant::query()->where('slug', $this->argument('tenant'))->first();

    if (! $tenant instanceof Tenant) {
        $this->error('No tenant with this slug.');

        return 1;
    }

    // S-0903: an operator lifts a sign-in lock; the step is audited, the address is not.
    $context->run($tenant, function () {
        $email = $this->argument('email');
        app(LoginThrottle::class)->clear(is_string($email) ? $email : '');
        app(AuditLog::class)->record('auth.unlocked');
    });
    $this->info('Sign-in lock lifted.');

    return 0;
})->purpose('Lift the sign-in lock of an account after failed attempts');

// BL-077: the way back in when the only administrator lost the phone and the recovery codes.
Artisan::command('projektrack:auth:reset-two-factor {tenant : Slug of the tenant} {email : Address of the account}', function (TenantContext $context) {
    $tenant = Tenant::query()->where('slug', $this->argument('tenant'))->first();

    if (! $tenant instanceof Tenant) {
        $this->error('No tenant with this slug.');

        return 1;
    }

    return $context->run($tenant, function (): int {
        $email = $this->argument('email');
        $user = User::query()->where('email', is_string($email) ? Str::lower(trim($email)) : '')->first();

        if (! $user instanceof User) {
            $this->error('No account with this address in this tenant.');

            return 1;
        }

        app(ResetTwoFactor::class)($user, null);
        $this->info('Two-factor authentication removed. The user is signed out everywhere and was told by e-mail.');

        return 0;
    });
})->purpose('Remove the two-factor setup of an account after a lost phone; the user sets it up again at the next sign-in');

// BL-011: a file without a record is only listed unless --delete is given.
Artisan::command('projektrack:files:orphans {--delete : Delete them; without it they are only listed} {--force : Delete although most files have no record}', function (OrphanBlobs $orphans) {
    $keys = $orphans->find();
    $this->line(count($keys).' file(s) without a record.');

    foreach ($keys as $key) {
        $this->line($key);
    }

    if (! $this->option('delete')) {
        return 0;
    }

    if ($orphans->suspicious($keys) && ! $this->option('force')) {
        $this->error('Most files have no record: the database may be old, empty or the wrong one. Nothing deleted; check it, then use --force.');

        return 1;
    }

    $orphans->delete($keys);
    Log::info('Files without a record deleted', ['count' => count($keys)]);
    $this->line(count($keys).' file(s) deleted.');

    return 0;
})->purpose('List, or with --delete remove, uploaded files that no record knows of (older than a day)');

// BL-012: expired tokens are deleted inside each tenant; the count is logged, not audited.
Artisan::command('projektrack:files:rescan {--limit=200 : Files per company in one run}', function (TenantContext $context, MalwareScan $scanner) {
    if (! $scanner->enabled()) {
        $this->error('No virus scanner: set UPLOAD_CLAMD first.');

        return 1;
    }

    foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
        try {
            $result = $context->run($tenant, fn (): array => app(Rescan::class)->run(max(1, (int) $this->option('limit'))));
        } catch (RuntimeException $e) {
            $this->error("{$tenant->slug}: ".$e->getMessage().' Stopped; run it again when the scanner works.');

            return 1;
        }

        Log::info('Stored files scanned afterwards', ['tenant_id' => $tenant->id, ...$result]);
        $this->line("{$tenant->slug}: {$result['clean']} clean, {$result['infected']} infected, {$result['missing']} missing, {$result['unscanned']} not judged by the scanner.");
        // They stay downloadable and are not taken again by the next run.
        $this->line("{$tenant->slug}: ".$context->run($tenant, fn (): int => StoredFile::query()->where('scan_status', 'unscanned')->count()).' file(s) stay unscanned.');
    }

    return 0;
})->purpose('Scan the files stored before the virus scan was on; an infected file is locked, never deleted. Run it again while it reports files.');

// VS-04: the locked files of every company, and the way back for a false alarm.
Artisan::command('projektrack:files:locked {--release= : Id of a locked file; unlocked only when the scanner now finds it clean}', function (TenantContext $context, MalwareScan $scanner) {
    $option = $this->option('release');
    $release = is_string($option) ? strtolower($option) : null;

    if ($release !== null && ! $scanner->enabled()) {
        $this->error('No virus scanner: set UPLOAD_CLAMD first. Nothing is unlocked without a clean verdict.');

        return 1;
    }

    foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
        // Id, place and type only; a file name can be personal.
        $locked = $context->run($tenant, fn () => StoredFile::query()->where('scan_status', 'infected')->orderBy('id')->get());

        if ($release === null) {
            foreach ($locked as $file) {
                $this->line("{$tenant->slug}: {$file->id} {$file->context} {$file->mime_type} {$file->size_bytes} bytes, stored {$file->created_at?->toDateString()}");
            }

            continue;
        }

        $file = $locked->firstWhere('id', $release);

        if ($file !== null) {
            if (! $context->run($tenant, fn (): bool => app(Rescan::class)->release($file))) {
                $this->error("{$file->id} stays locked: the scanner does not find it clean or fails its own test, or the stored content is gone or changed.");

                return 1;
            }
            Log::info('Locked file unlocked after a clean scan', ['tenant_id' => $tenant->id, 'file_id' => $file->id]);
            $this->info("{$file->id} is unlocked.");

            return 0;
        }
    }

    if ($release !== null) {
        $this->error('No locked file has this id.');

        return 1;
    }

    return 0;
})->purpose('List the files the virus scan locked, or with --release unlock one that is now found clean.');

Artisan::command('projektrack:api-tokens:prune', function (TenantContext $context) {
    $days = config()->integer('sanctum.prune_expired_after_days', 30);

    foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
        $count = $context->run($tenant, fn (): int => app(ApiTokens::class)->pruneExpired($days));
        Log::info('Expired API tokens pruned', ['tenant_id' => $tenant->id, 'count' => $count]);
        $this->line("{$tenant->slug}: {$count} expired token(s) deleted.");
    }

    return 0;
})->purpose('Delete API tokens that expired more than API_TOKENS_PRUNE_AFTER_DAYS days ago');

Schedule::command('projektrack:api-tokens:prune')->dailyAt('03:30')->withoutOverlapping(30);

// SEC-44: invitation and reset links past their time are deleted in every tenant, so addresses are not kept.
Artisan::command('projektrack:auth:prune-tokens', function (PasswordTokens $tokens) {
    foreach ($tokens->pruneExpired() as $table => $count) {
        Log::info('Expired password links pruned', ['table' => $table, 'count' => $count]);
        $this->line("{$table}: {$count} expired link(s) deleted.");
    }

    return 0;
})->purpose('Delete expired invitation and password reset links');

Schedule::command('projektrack:auth:prune-tokens')->dailyAt('03:40')->withoutOverlapping(30);

// S-1776: who did not confirm within 24 hours is forgotten.
Artisan::command('projektrack:sign-ups:prune', function () {
    $count = SignUp::query()->where('created_at', '<', now()->subHours(SignUp::HOURS))->delete();
    $this->line((is_int($count) ? $count : 0).' request(s) deleted.');

    return 0;
})->purpose('Delete requests for a workspace nobody confirmed');

Schedule::command('projektrack:sign-ups:prune')->hourly()->withoutOverlapping(30);

// A process that is stopped for its time or memory leaves its working copy of a file behind (S-1850).
Artisan::command('projektrack:working-files:prune', function () {
    $files = array_filter(File::isDirectory(storage_path('framework/sheets')) ? File::files(storage_path('framework/sheets')) : [], fn (SplFileInfo $f): bool => $f->getMTime() < now()->subHour()->getTimestamp());
    File::delete(array_map(fn (SplFileInfo $f): string => $f->getPathname(), $files));
    $this->line(count($files).' file(s) deleted.');

    return 0;
})->purpose('Delete working copies of files that a stopped process left behind');

Schedule::command('projektrack:working-files:prune')->hourly()->withoutOverlapping(30);

// S-1780: own addresses whose domain leads elsewhere now.
Artisan::command('projektrack:addresses:look', function (TenantContext $tenants, Addresses $addresses) {
    foreach (Tenant::query()->whereIn('id', TenantDomain::query()->withoutGlobalScope(TenantScope::class)->where('kind', 'custom')->select('tenant_id'))->orderBy('id')->get() as $tenant) {
        try {
            $tenants->run($tenant, fn () => $addresses->look());
        } catch (Throwable $e) {
            // One company does not hold up the others.
            report($e);
        }
    }

    return 0;
})->purpose('Tell administrators when an own address no longer leads to this server');

Schedule::command('projektrack:addresses:look')->weekly()->mondays()->at('05:10')->withoutOverlapping(60);

// S-1776: the free plan of a workspace a company opened itself.
Artisan::command('projektrack:tenant:people {host : An address of the workspace} {count : How many people it holds, or "all" for no limit and with it the modules of the license}', function (TenantResolver $tenants) {
    $host = $this->argument('host');
    $count = $this->argument('count');
    $tenant = is_string($host) ? $tenants->forHost($host) : null;
    if ($tenant === null || ! is_string($count) || ($count !== 'all' && preg_match('/^[1-9]\d{0,5}$/D', $count) !== 1)) {
        $this->error('No active workspace at this address, or the number is neither 1 or more nor "all".');

        return 1;
    }
    $tenant->update(['max_users' => $count === 'all' ? null : (int) $count]);
    app(TenantContext::class)->run($tenant, fn () => app(AuditLog::class)->record('tenant.people_changed', null, ['count' => $count]));
    $this->info("Holds {$count}.");

    return 0;
})->purpose('Change how many people a workspace holds');

// S-1777: a domain that changed hands. Its new owner cannot enter it while another workspace has it.
Artisan::command('projektrack:tenant:release-address {host : An own address of a workspace}', function () {
    $host = $this->argument('host');
    $address = is_string($host) ? TenantDomain::withoutGlobalScope(TenantScope::class)->where('host', strtolower($host))->first() : null;
    $tenant = $address === null ? null : Tenant::query()->findOrFail($address->tenant_id);
    $released = $tenant !== null && app(TenantContext::class)->run($tenant, fn (): bool => DB::transaction(function () use ($address): bool {
        $others = TenantDomain::query()->lockForUpdate()->whereKeyNot($address->id)->orderBy('created_at')->get();
        if ($others->isEmpty()) {
            return false;
        }
        $address->delete();
        if ($address->is_primary) {
            $others->first()->update(['is_primary' => true]);
        }
        app(AuditLog::class)->record('tenant.address_removed', null, ['host' => $address->host]);

        return true;
    }));
    if (! $released) {
        $this->error('No workspace has this address, or it is the only one of the workspace.');

        return 1;
    }
    $this->info("{$address->host} is free.");

    return 0;
})->purpose('Free an own address of a workspace whose domain changed hands');

// BL-015: uses of shared links hold shortened addresses, so they are kept only as long as the tenant chose.
Artisan::command('projektrack:shared-links:prune', function (TenantContext $context) {
    foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
        $count = $context->run($tenant, fn (): array => app(SharedLinks::class)->prune());
        $this->line("{$tenant->slug}: {$count['links']} ended link(s) and {$count['uses']} use(s) deleted.");
    }

    return 0;
})->purpose('Delete old uses of shared links and links that ended long ago');

// Calls of webhooks and unused permissions of apps (PRD-INT-02).
Artisan::command('projektrack:connections:prune', function (TenantContext $context) {
    foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
        $context->run($tenant, function () use ($tenant): void {
            $calls = app(Webhooks::class)->prune();
            $grants = OauthGrant::query()->where('expires_at', '<', now()->subDay())->delete();
            $this->line("{$tenant->slug}: {$calls} call(s) and ".(is_int($grants) ? $grants : 0).' permission(s) deleted.');
        });
    }

    return 0;
})->purpose('Delete webhook calls after 30 days and what apps no longer use');

Schedule::command('projektrack:connections:prune')->dailyAt('03:55')->withoutOverlapping(30);

Schedule::command('projektrack:shared-links:prune')->dailyAt('03:50')->withoutOverlapping(30);

Artisan::command('projektrack:api:openapi {--check : Fail if the committed document is out of date or a route is undocumented}', function (OpenApiDocument $document) {
    $missing = $document->undocumented();

    if ($missing !== []) {
        $this->error('API routes without #[ApiOperation]: '.implode(', ', $missing));

        return 1;
    }

    $path = base_path(OpenApiDocument::PATH);
    $json = $document->json();

    if ($this->option('check')) {
        if (! is_file($path) || file_get_contents($path) !== $json) {
            $this->error(OpenApiDocument::PATH.' is out of date: run php artisan projektrack:api:openapi and commit it.');

            return 1;
        }

        $this->info(OpenApiDocument::PATH.' is current.');

        return 0;
    }

    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, $json);
    $this->info('Written '.OpenApiDocument::PATH.'.');

    return 0;
})->purpose('Write the OpenAPI 3.1 document of /api/v1 (S-0913)');

Artisan::command('projektrack:doctor {--external= : Public URL to check; the report of the admin page stays as it is} {--requested : Run only when an administrator asked for a check}', function (Doctor $doctor) {
    // The request is taken only by a run that really starts (S-0988).
    if ($this->option('requested') && Cache::pull(Doctor::REQUESTED_KEY) !== true) {
        return 0;
    }
    $external = $this->option('external');
    $findings = is_string($external) && $external !== '' ? $doctor->run($external, store: false) : $doctor->run();
    $critical = 0;

    foreach ($findings as $finding) {
        $status = $finding->ok ? 'OK  ' : strtoupper($finding->severity);
        $this->line(sprintf('%-9s %s%s', $status, __($finding->title()), $finding->detail !== null ? " ($finding->detail)" : ''));

        if (! $finding->ok) {
            $this->line('          '.__($finding->fix()));
            $critical += $finding->severity === Finding::CRITICAL ? 1 : 0;
        }
    }

    // Non-zero on critical findings, so operators can run it from their monitoring.
    return $critical === 0 ? 0 : 1;
})->purpose('Check this installation from outside: headers, robots.txt, error pages, web root (S-0988)');

Artisan::command('projektrack:release:verify {file : Release file, for example projektrack-0.9.0.zip} {--sums= : Checksum list (default: SHA256SUMS next to the file)} {--signature= : Signature of the list (default: SHA256SUMS.sig next to it)} {--release= : Expected version: the file must be exactly that release}', function () {
    $file = $this->argument('file');
    if (! is_string($file) || $file === '') {
        $this->error('Give the release file.');

        return 1;
    }
    $dir = dirname($file);
    $sums = $this->option('sums');
    $signature = $this->option('signature');
    $keys = config('release.public_keys');

    $verifier = new ReleaseVerifier(is_array($keys) ? array_values(array_filter($keys, 'is_string')) : []);
    $problem = $verifier->verify(
        $file,
        is_string($sums) && $sums !== '' ? $sums : $dir.'/SHA256SUMS',
        is_string($signature) && $signature !== '' ? $signature : $dir.'/SHA256SUMS.sig',
        is_string($this->option('release')) && $this->option('release') !== '' ? $this->option('release') : null,
    );

    if ($problem !== null) {
        $this->error('Refused: '.$problem);

        return 1;
    }

    $this->info(basename($file).' is a genuine release.');

    return 0;
})->purpose('Check the signature and checksum of a release file before installing it (S-0924)');

Artisan::command('projektrack:license:install {file : License file}', function (InstanceLicense $licenses, DoctorAccess $operator, TenantContext $context) {
    $file = $this->argument('file');
    $token = is_string($file) && is_file($file) && filesize($file) <= 65536 ? file_get_contents($file) : false;

    if (! is_string($token)) {
        $this->error('The license file is not readable.');

        return 1;
    }

    try {
        $license = $licenses->install($token);
    } catch (InvalidLicense $e) {
        $this->error('Not installed: '.$e->getMessage());

        return 1;
    }

    $tenant = $operator->operatorTenant();
    Log::notice('License installed', ['license_id' => $license->id, 'serial' => $license->serial]);
    if ($tenant === null) {
        $this->warn('Not recorded in an audit log: set DOCTOR_OPERATOR_TENANT to the tenant that operates this installation.');
    } else {
        $context->run($tenant, fn () => app(AuditLog::class)->record('license.installed', ['instance_licenses', $license->id], ['serial' => $license->serial, 'edition' => $license->edition->value]));
    }
    $this->info("License {$license->id} (issue {$license->serial}) installed for {$license->customer}.");

    return 0;
})->purpose('Validate a license file offline and install it (S-0974)');

Artisan::command('projektrack:license:show', function (InstanceLicense $licenses, InstanceId $instance) {
    try {
        $this->line('Instance: '.$instance->get());
    } catch (InvalidLicense $e) {
        $this->error($e->getMessage());

        return 1;
    }
    $license = $licenses->current();
    if ($licenses->problem() !== null) {
        $this->error('The installed license is not valid: '.$licenses->problem());
        $this->line('Status:   invalid');
    }
    $this->line('Edition:  '.($license->edition->value ?? 'community'));
    $ends = app(Trial::class)->endsAt();
    if ($ends !== null) {
        $this->line('Trial:    Business until '.$ends->toIso8601ZuluString());
    }

    if ($license !== null) {
        $this->line('Customer: '.$license->customer);
        $this->line('License:  '.$license->id.', issue '.$license->serial);
        $this->line('Seats:    '.$license->fullSeats.' full, '.$license->lightSeats.' light');
        $this->line('Expires:  '.$license->expiresAt->toIso8601ZuluString());
        $this->line('Status:   '.($licenses->status()->value ?? ''));
    }
    if ($licenses->clockProblem()) {
        $this->warn('The system clock is far behind a time seen earlier. Check it.');
    }

    return 0;
})->purpose('Show the instance id and the installed license (S-0974)');

// S-0988: daily, so the admin page and banner are current, and within a minute
// of "Check now" (no queue worker needed on plain hosting).
Schedule::command('projektrack:doctor')->dailyAt('04:30')->withoutOverlapping(10);
Schedule::command('projektrack:doctor --requested')->everyMinute()->withoutOverlapping(10);

// S-1878: the snapshot of an update and the version before are deleted after a day.
Schedule::command('projektrack:update:confirm --old')->hourly()->withoutOverlapping(10);

// S-1876: the list of versions; asked for outside only where that is switched on, read from the folder in any case.
Schedule::command('projektrack:update:look')->dailyAt('04:20')->withoutOverlapping(10);
Schedule::command('projektrack:update:check --requested')->everyMinute()->withoutOverlapping(20)->when(fn (): bool => Cache::has(ReleaseCheck::REQUESTED_KEY));
Schedule::command('projektrack:update:look --requested')->everyMinute()->withoutOverlapping(10)->when(fn (): bool => Cache::has(VersionList::REQUESTED_KEY));

// S-0974: the license is validated anew and the clock watched; problems are logged as critical.
Schedule::call(function (InstanceLicense $licenses): void {
    try {
        if ($licenses->problem() !== null) {
            Log::critical('The installed license is not valid', ['reason' => $licenses->problem()]);
        }
        if ($licenses->clockProblem()) {
            Log::critical('The system clock is far behind a time seen earlier');
        }
    } catch (InvalidLicense $e) {
        Log::critical($e->getMessage());
    }
})->name('license-check')->hourly();

// Plain hosting (S-0925): no worker runs, so the one cron entry drains the queue.
Schedule::command('queue:work database --stop-when-empty --max-time=50 --tries=3')
    ->everyMinute()->withoutOverlapping(5)->when(fn (): bool => config('queue.default') === 'database');

// S-1875: the installer says when the line for cron has run. Each job is a process of its own, so it says too when PHP may start none.
Schedule::call(fn (InstallerState $state): bool => $state->set(['scheduler' => function_exists('proc_open') ? 'ran' : 'blocked']))
    ->name('installer')->everyMinute()->when(fn (InstallerState $state): bool => $state->exists() && $state->get('scheduler') !== 'ran');

// Security baseline 8.2: weekly verification; failures are logged as critical.
Schedule::command('projektrack:audit:verify')->weekly()->sundays()->at('03:00');

// PRD-CORE-07: hourly, because the digest is due at 07:00 in each person's time zone; each run queues
// the people whose local hour it is (the queue is drained by the schedule on plain hosting, see above).
Artisan::command('projektrack:notifications:digest', function (Digests $digests) {
    $this->line($digests->dispatchDue(CarbonImmutable::now()).' digest(s) queued.');

    return 0;
})->purpose('Queue the daily digest e-mail of everyone whose local time is 07:00 and who has unsent notices (PRD-CORE-07)');

Schedule::command('projektrack:notifications:digest')->hourly()->withoutOverlapping(10);
