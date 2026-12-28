<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Tests\Support;

use App\Update\Place;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * A very small installation in a folder of its own, with releases signed by
 * a key made here, for the tests of the updates (S-1876 to S-1880).
 */
final class SmallSite
{
    public string $secret = '';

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

    public function remove(): void
    {
        File::deleteDirectory($this->base);
    }

    /** @return array<string, string> */
    private static function files(string $version): array
    {
        return [
            'VERSION' => $version."\n",
            'artisan' => "<?php // {$version}\n",
            'composer.json' => '{"require":{"php":">=8.4.1","ext-sodium":"*"}}',
            'app/Code.php' => "<?php // {$version}\n",
            'bootstrap/cache/.gitignore' => '*',
            'public/index.php' => "<?php // {$version}\n",
            'public/.htaccess' => "# {$version}\n",
            'storage/framework/.gitignore' => '*',
        ];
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
