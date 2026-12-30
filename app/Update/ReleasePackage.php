<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Update;

use App\Release\ReleaseVerifier;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

/**
 * The ZIP of a release with its list of hashes and signature beside it
 * (S-1877). Nothing in it is read before genuine() said yes.
 */
final readonly class ReleasePackage
{
    /** The list of hashes of all files inside, written by deploy/release/build-zip.sh. */
    public const string FILES = 'files.sha256';

    private function __construct(public string $zip, public string $version) {}

    /** The one with the highest version in a folder. */
    public static function newest(string $folder): ?self
    {
        $found = null;
        foreach (glob($folder.'/projektrack-*.zip') ?: [] as $file) {
            if (preg_match('/\Aprojektrack-(?:vendor-)?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?)\.zip\z/', basename($file), $name) === 1 && ($found === null || version_compare($name[1], $found->version, '>'))) {
                $found = new self($file, $name[1]);
            }
        }

        return $found;
    }

    /** Signed by the maker, unchanged, and inside the version its name says. */
    public function genuine(): bool
    {
        $keys = config('release.public_keys');
        $verifier = new ReleaseVerifier(is_array($keys) ? array_values(array_filter($keys, is_string(...))) : []);

        return $verifier->verify($this->zip, dirname($this->zip).'/SHA256SUMS', dirname($this->zip).'/SHA256SUMS.sig') === null
            && trim($this->read('VERSION') ?? '') === $this->version;
    }

    /** @param int $most bytes of it at most; 0 for all */
    public function read(string $path, int $most = 0): ?string
    {
        return $this->with(function (ZipArchive $zip) use ($path, $most): ?string {
            $content = $zip->getFromName($this->root().$path, $most);

            return $content === false ? null : $content;
        });
    }

    /** @return array<string, int> size of each file by its path, also of names that lead elsewhere */
    public function files(): array
    {
        return $this->with(function (ZipArchive $zip): array {
            $files = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                if (is_array($entry)) {
                    $files[str_starts_with($entry['name'], $this->root()) ? substr($entry['name'], strlen($this->root())) : $entry['name']] = $entry['size'];
                }
            }

            return $files;
        });
    }

    /**
     * What the release that lies in a folder was made of.
     *
     * @return array<string, string> hash of each file by its path; empty for a version without the list
     */
    public static function hashes(string $base): array
    {
        $hashes = [];
        foreach (is_file($base.'/'.self::FILES) ? (file($base.'/'.self::FILES, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
            if (preg_match('/^([0-9a-f]{64}) [ *](.+)$/', $line, $entry) === 1) {
                $hashes[$entry[2]] = $entry[1];
            }
        }

        return $hashes;
    }

    /** The same three files where only the owner of the installation can change them. */
    public function copyTo(string $folder): self
    {
        File::deleteDirectory($folder);
        File::makeDirectory($folder, 0700, true);
        foreach ([basename($this->zip), 'SHA256SUMS', 'SHA256SUMS.sig'] as $name) {
            if (! @copy(dirname($this->zip).'/'.$name, $folder.'/'.$name)) {
                throw new RuntimeException('copy');
            }
            @chmod($folder.'/'.$name, 0600);
        }

        return new self($folder.'/'.basename($this->zip), $this->version);
    }

    /** All names are looked at before the first file is written. */
    public function unpackTo(string $folder): void
    {
        $this->with(function (ZipArchive $zip) use ($folder): void {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $zip->getExternalAttributesIndex($i, $system, $attributes);
                $link = $system === ZipArchive::OPSYS_UNIX && is_int($attributes) && (($attributes >> 16) & 0170000) === 0120000;
                if ($link || ! str_starts_with($name, $this->root()) || preg_match('#[\\\\:\x00]|//|(^|/)\.\.?(/|$)#', $name) === 1) {
                    throw new RuntimeException('The release holds a wrong file name.');
                }
            }
            File::deleteDirectory($folder);
            File::makeDirectory($folder, 0700, true);
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $path = $folder.'/'.substr((string) $zip->getNameIndex($i), strlen($this->root()));
                if (str_ends_with($path, '/')) {
                    is_dir($path) || File::makeDirectory($path, 0755, true);

                    continue;
                }
                is_dir(dirname($path)) || File::makeDirectory(dirname($path), 0755, true);
                $in = $zip->getStreamIndex($i);
                $out = @fopen($path, 'xb');
                $size = $zip->statIndex($i)['size'] ?? null;
                if ($in === false || $out === false || stream_copy_to_stream($in, $out) !== $size || ! fclose($out)) {
                    throw new RuntimeException('The release could not be unpacked. Is the disk full?');
                }
                fclose($in);
                $zip->getExternalAttributesIndex($i, $system, $attributes);
                if ($system === ZipArchive::OPSYS_UNIX && is_int($attributes) && (($attributes >> 16) & 0100) !== 0) {
                    @chmod($path, 0755);
                }
            }
        });
    }

    private function root(): string
    {
        return basename($this->zip, '.zip').'/';
    }

    /**
     * @template T
     *
     * @param  callable(ZipArchive): T  $do
     * @return T
     */
    private function with(callable $do): mixed
    {
        $zip = new ZipArchive;
        if ($zip->open($this->zip, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('The release cannot be opened.');
        }
        try {
            return $do($zip);
        } finally {
            $zip->close();
        }
    }
}
