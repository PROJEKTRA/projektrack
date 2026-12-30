<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests\Support;

use App\Models\User;
use App\Update\Place;
use App\Update\Updates;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * A very small installation in a folder of its own, with releases signed by
 * a key made here, for the tests of the updates (S-1876 to S-1880).
 */
final class SmallSite
{
    public string $secret = '';

    public string $url = '';

    public string $said = '';

    /** @var resource|null */
    private $server = null;

    private function __construct(private readonly Application $app, public readonly string $base) {}

    public static function make(Application $app, string $version = '0.31.0'): self
    {
        $site = new self($app, str_replace('\\', '/', sys_get_temp_dir()).'/site-'.bin2hex(random_bytes(6)));
        foreach (['app', 'framework/views', 'logs', 'releases'] as $folder) {
            mkdir($site->path('storage/'.$folder), 0700, true);
        }
        foreach (self::files($version) as $path => $content) {
            $site->write($path, $content);
        }
        $site->write('files.sha256', self::hashes(self::files($version)));
        $site->write('.env', 'APP_KEY=synthetic');
        $pair = sodium_crypto_sign_keypair();
        $site->secret = sodium_crypto_sign_secretkey($pair);
        $app->useStoragePath($site->path('storage'));
        config(['app.version' => $version, 'release.public_keys' => [base64_encode(sodium_crypto_sign_publickey($pair))]]);
        $site->place();

        return $site;
    }

    /** What the server can do; the disk and the rights of a real one are not asked here. */
    public function place(int $free = PHP_INT_MAX, bool $process = true, bool $movable = true): void
    {
        $this->app->instance(Place::class, new class($this->base, $free, $process, $movable) extends Place
        {
            public function __construct(string $base, private readonly int $free, private readonly bool $process, private readonly bool $movable)
            {
                parent::__construct($base);
            }

            public function freeSpace(): int
            {
                return $this->free;
            }

            public function startsProcess(): bool
            {
                return $this->process && parent::startsProcess();
            }

            public function movable(): ?string
            {
                return $this->movable ? parent::movable() : $this->base;
            }
        });
    }

    public function path(string $path = ''): string
    {
        return rtrim($this->base.'/'.$path, '/');
    }

    public function write(string $path, string $content): void
    {
        File::ensureDirectoryExists(dirname($this->path($path)));
        file_put_contents($this->path($path), $content);
    }

    /**
     * A signed release in the folder for releases.
     *
     * @param  array<string, string>  $files  beside or instead of the usual ones
     * @param  bool  $raw  the names of $files are used as they are, without the folder of the release
     * @param  string|null  $link  name of an entry that is a symbolic link
     */
    public function release(string $version, array $files = [], string $prefix = 'projektrack-', bool $raw = false, ?string $link = null): string
    {
        $root = $prefix.$version;
        $all = [...self::files($version), ...($raw ? [] : $files)];
        $all['files.sha256'] = self::hashes($all);
        $path = $this->path("storage/releases/{$root}.zip");
        @unlink($path);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($all as $name => $content) {
            $zip->addFromString("{$root}/{$name}", $content);
        }
        foreach ($raw ? $files : [] as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if ($link !== null) {
            $zip->addFromString($link, '/etc');
            $zip->setExternalAttributesName($link, ZipArchive::OPSYS_UNIX, 0120777 << 16);
        }
        $zip->close();
        $sums = hash_file('sha256', $path).'  '.basename($path)."\n";
        file_put_contents(dirname($path).'/SHA256SUMS', $sums);
        file_put_contents(dirname($path).'/SHA256SUMS.sig', sodium_crypto_sign_detached($sums, $this->secret));
        clearstatcache();

        return $path;
    }

    /**
     * Makes the installation one that runs: a web server, and an "artisan"
     * with the real start of the real one, which writes down what it was
     * asked for. "Data" is one file that a change of the database changes.
     */
    public function start(): void
    {
        $this->write('storage/data', 'as before');
        $this->write('public/.well-known/acme', 'of the host');
        $this->write('public/build/old.js', 'old');
        $this->write('app/OnlyOld.php', '<?php');
        // A port that is free, chosen by the system.
        $free = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('There is no free port.');
        $this->url = 'http://'.stream_socket_get_name($free, false);
        fclose($free);
        $this->serve();
    }

    /** Starts the web server, also again when it ended by itself: this is about the update, not about that server. */
    private function serve(): void
    {
        for ($i = 0; $i < 150; $i++) {
            if ($this->server === null || ! proc_get_status($this->server)['running']) {
                $this->server = proc_open([PHP_BINARY, '-S', substr($this->url, 7), '-t', $this->path('public'), $this->path('public/index.php')], [['pipe', 'r'], ['file', $this->path('storage/logs/web'), 'a'], ['file', $this->path('storage/logs/web'), 'a']], $pipes, $this->base) ?: null;
            }
            $answer = @file_get_contents($this->url.'/login', false, stream_context_create(['http' => ['ignore_errors' => true]]));
            if ($answer !== false) {
                return;
            }
            usleep(100_000);
        }
        throw new RuntimeException('The web server of the test does not answer: '.$this->read('storage/logs/web'));
    }

    /** What the web server says to everybody. */
    public function page(string $header = ''): string
    {
        $this->serve();

        return (string) file_get_contents($this->url.'/login', false, stream_context_create(['http' => ['ignore_errors' => true, 'header' => $header]]));
    }

    /** Asks for the update as the page does; the steps that need the program were done here already. */
    public function ask(User $by): void
    {
        app(Updates::class)->request($by, '0.31.1');
        app(Updates::class)->prepare();
        $this->state(['url' => $this->url]);
        $this->patch();
    }

    /** Short waits, and places where a file "kill-..." ends the process. */
    public function patch(): void
    {
        $file = $this->path('storage/update/run.php');
        $code = (string) file_get_contents($file);
        foreach ([
            "'to'), 180)" => "'to'), 12)",
            "'from'), 120)" => "'from'), 30)",
            '        if (! update_step($base, $step, $state, $talk)) {' => "        kill_here(\$base, 'before-'.\$step);\n        \$well = update_step(\$base, \$step, \$state, \$talk);\n        kill_here(\$base, 'after-'.\$step);\n        if (! \$well) {",
            "        \$here = \$base.'/'.\$path;\n        if (\$had) {" => "        \$here = \$base.'/'.\$path;\n        kill_here(\$base, 'exchange-'.\$path);\n        if (is_file(\$base.'/storage/fail-exchange-'.str_replace('/', '_', \$path))) {\n            return false;\n        }\n        if (\$had) {",
            "        if (file_exists(\$new.'/'.\$path) ?" => "        kill_here(\$base, 'half-'.\$path);\n        if (file_exists(\$new.'/'.\$path) ?",
            '        if (! $had && file_exists($here)' => "        kill_here(\$base, 'undo-'.\$path);\n        if (! \$had && file_exists(\$here)",
            "    @unlink(\$base.'/storage/framework/maintenance.php');\n    \$state['opened'] ??=" => "    kill_here(\$base, 'finish');\n    @unlink(\$base.'/storage/framework/maintenance.php');\n    \$state['opened'] ??=",
        ] as $from => $to) {
            if (! str_contains($code, $from)) {
                throw new RuntimeException("Not found in run.php: {$from}");
            }
            $code = str_replace($from, $to, $code);
        }
        file_put_contents($file, str_replace('const UPDATE_STEPS', "function kill_here(string \$base, string \$place): void\n{\n    if (is_file(\$base.'/storage/kill-'.str_replace('/', '_', \$place))) {\n        unlink(\$base.'/storage/kill-'.str_replace('/', '_', \$place));\n        exit(137);\n    }\n}\n\nconst UPDATE_STEPS", $code));
    }

    /** One run of the scheduler, or another command. */
    public function cron(string ...$command): int
    {
        if ($this->server !== null && ! proc_get_status($this->server)['running']) {
            $this->serve();
        }
        $process = new Process([PHP_BINARY, ...($command === [] ? ['artisan', 'schedule:run'] : $command)], $this->base, timeout: 120);
        $process->run();
        $this->said = $process->getOutput().$process->getErrorOutput();
        clearstatcache();

        return $process->getExitCode() ?? -1;
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    public function state(array $change = []): array
    {
        $file = $this->path('storage/update/state.json');
        $state = [...(array) json_decode((string) file_get_contents($file), true), ...$change];
        if ($change !== []) {
            file_put_contents($file, json_encode($state));
        }

        return $state;
    }

    public function read(string $path): ?string
    {
        clearstatcache();
        $content = @file_get_contents($this->path($path));

        return $content === false ? null : $content;
    }

    /** @return list<string> what "artisan" was asked for, and by which version it was answered */
    public function calls(): array
    {
        return array_values(array_filter(explode("\n", $this->read('storage/calls') ?? '')));
    }

    /** @return array<string, string> every file of the program with its hash */
    public function program(): array
    {
        $files = [];
        foreach (File::allFiles($this->base, true) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());
            if (! str_starts_with($path, 'storage/') && $path !== 'bootstrap/cache/update-version.php') {
                $files[$path] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    public function remove(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        File::deleteDirectory($this->base);
    }

    /** @return array<string, string> */
    private static function files(string $version): array
    {
        return [
            'VERSION' => $version."\n",
            'artisan' => self::artisan($version),
            'composer.json' => '{"require":{"php":">=8.4.1","ext-sodium":"*"}}',
            'app/Code.php' => "<?php // {$version}\n",
            'bootstrap/cache/.gitignore' => '*',
            'public/index.php' => self::index($version),
            'public/build/'.$version.'.js' => $version,
            'app/Update/run.php' => '<?php',
            'public/.htaccess' => "# {$version}\n",
            'storage/framework/.gitignore' => '*',
        ];
    }

    private static function artisan(string $version): string
    {
        $start = strstr((string) file_get_contents(base_path('artisan')), '// Register the Composer autoloader', true);

        return $start.<<<PHP
            // {$version}
            \$step = \$argv[1] === 'projektrack:update:step' ? \$argv[2] : \$argv[1];
            \$storage = __DIR__.'/storage';
            file_put_contents(\$storage.'/calls', "{$version} \$step\n", FILE_APPEND);
            if (\$step === 'put-back') {
                @file_get_contents(json_decode(file_get_contents(\$storage.'/update/state.json'), true)['url'].'/login');
                file_put_contents(\$storage.'/seen-back', http_get_last_response_headers()[0] ?? '');
            }
            if (\$step === 'migrate') {
                file_put_contents(\$storage.'/data', 'half');
                \$lock = fopen(\$storage.'/framework/install.lock', 'c');
                file_put_contents(\$storage.'/seen.json', json_encode([
                    'page' => file_get_contents(json_decode(file_get_contents(\$storage.'/update/state.json'), true)['url'].'/login', false, stream_context_create(['http' => ['ignore_errors' => true]])),
                    'headers' => http_get_last_response_headers(),
                    'installer' => flock(\$lock, LOCK_EX | LOCK_NB),
                    'cron' => proc_close(proc_open([PHP_BINARY, 'artisan', 'schedule:run'], [], \$pipes, __DIR__)),
                ]));
            }
            if (is_file(\$storage.'/fail-'.str_replace(':', '_', \$step))) {
                echo "It failed.\n";
                exit(1);
            }
            match (\$step) {
                'snapshot' => copy(\$storage.'/data', \$storage.'/kept'),
                'migrate' => file_put_contents(\$storage.'/data', 'changed'),
                'put-back' => copy(\$storage.'/kept', \$storage.'/data'),
                default => null,
            };

            PHP;
    }

    private static function index(string $version): string
    {
        return strstr((string) file_get_contents(public_path('index.php')), '// Register the Composer autoloader', true).<<<PHP
            \$storage = __DIR__.'/../storage';
            // The web server goes on with the old files for some requests.
            if (is_file(\$storage.'/stale') && (int) file_get_contents(\$storage.'/stale') > 0) {
                file_put_contents(\$storage.'/stale', (int) file_get_contents(\$storage.'/stale') - 1);
                header('X-Update-Version: 0.31.0');
            }
            if ('{$version}' === '0.31.1' && is_file(\$storage.'/fail-web')) {
                http_response_code(500);
            }
            echo '{$version}';

            PHP;
    }

    /** @param array<string, string> $files */
    private static function hashes(array $files): string
    {
        $lines = '';
        foreach ($files as $name => $content) {
            if (! str_starts_with($name, 'storage/') && ! str_starts_with($name, 'bootstrap/cache/')) {
                $lines .= hash('sha256', $content).'  '.$name."\n";
            }
        }

        return $lines;
    }
}
