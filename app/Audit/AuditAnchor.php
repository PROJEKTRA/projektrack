<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Audit;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * The newest entry of each audit chain, kept outside the database and signed
 * with the chain key (security baseline 8.2). Someone with the database
 * account alone can delete the last entries and set the chain head back, and
 * the rest still verifies; the anchor then names an entry that is gone.
 *
 * It lives in storage/framework, which no backup contains. A restore removes
 * the anchors; the next entry writes new ones. The way back of an update puts
 * back those of the moment of its snapshot.
 */
final class AuditAnchor
{
    public function __construct(private readonly ChainKeys $keys) {}

    public function path(string $tenantId): string
    {
        $dir = config()->string('audit.anchors', storage_path('framework/audit'));

        return $dir.DIRECTORY_SEPARATOR.preg_replace('/[^0-9A-Za-z]/', '', $tenantId).'.json';
    }

    /** Move the anchor forward; never back, whatever order commits come in. */
    public function advance(string $tenantId, int $seq, string $hash): void
    {
        $file = $this->path($tenantId);

        try {
            File::ensureDirectoryExists(dirname($file), 0o700);
            $handle = fopen($file.'.lock', 'c');
            if ($handle === false || ! flock($handle, LOCK_EX)) {
                throw new RuntimeException("Cannot lock {$file}.");
            }
            try {
                $old = $this->readUnlocked($tenantId);
                // Not written with the key: keep it, so the check finds it. Not reported here, or every entry would.
                if ($old === false) {
                    return;
                }
                if (($old['seq'] ?? 0) >= $seq) {
                    return;
                }
                // The entry the anchor names is gone or changed: keep the anchor, so the check finds it.
                if (is_array($old) && DB::table('audit_log')->where('tenant_id', $tenantId)->where('seq', $old['seq'])->value('hash') !== $old['hash']) {
                    throw new RuntimeException("Audit chain of tenant {$tenantId} no longer holds entry {$old['seq']}.");
                }
                $keyId = $this->keys->currentId();
                $temp = $file.'.'.bin2hex(random_bytes(4));
                $json = (string) json_encode(['seq' => $seq, 'hash' => $hash, 'key_id' => $keyId, 'mac' => $this->mac($keyId, $tenantId, $seq, $hash)]);
                // Silenced: a warning would become an exception and skip the cleanup.
                if (@file_put_contents($temp, $json) !== strlen($json)) {
                    @unlink($temp);
                    throw new RuntimeException("Cannot write {$file}.");
                }
                if (! @rename($temp, $file)) {
                    @unlink($temp);
                    throw new RuntimeException("Cannot write {$file}.");
                }
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        } catch (Throwable $e) {
            // The change is committed already; a missing anchor weakens only the check.
            report($e);
        }
    }

    /**
     * @return array{seq: int, hash: string}|false|null the anchor, false when
     *                                                  it was not written with the key, null when there is none
     */
    public function read(string $tenantId): array|false|null
    {
        $file = $this->path($tenantId);
        $handle = is_file($file) ? @fopen($file.'.lock', 'c') : false;
        if ($handle !== false) {
            flock($handle, LOCK_SH);
        }
        try {
            return $this->readUnlocked($tenantId);
        } finally {
            if ($handle !== false) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    /** Every anchor goes, as after a restore: the restored log is older than they are. */
    public function forgetAll(): void
    {
        $dir = dirname($this->path('x'));
        // Reports success also when a file stayed, so look.
        File::deleteDirectory($dir);
        if ($this->tenants() !== []) {
            throw new RuntimeException("Remove {$dir} by hand, or the audit check reports the restored log as cut.");
        }
    }

    /** @return array<string, string> the anchors as they lie there, signed: tenant id => content */
    public function all(): array
    {
        $all = [];
        foreach ($this->tenants() as $tenantId) {
            $all[$tenantId] = (string) file_get_contents($this->path($tenantId));
        }

        return $all;
    }

    /** @param array<string, string> $anchors of all(): these, and no others */
    public function putBack(array $anchors): void
    {
        $this->forgetAll();
        foreach ($anchors as $tenantId => $content) {
            File::ensureDirectoryExists(dirname($this->path($tenantId)), 0o700);
            if (@file_put_contents($this->path($tenantId), $content) !== strlen($content)) {
                throw new RuntimeException('The anchors of the audit log could not be written.');
            }
        }
    }

    /** @return list<string> tenant ids that have an anchor */
    public function tenants(): array
    {
        $dir = dirname($this->path('x'));
        $ids = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $name) {
            if (str_ends_with($name, '.json')) {
                $ids[] = substr($name, 0, -5);
            }
        }

        return $ids;
    }

    /** @return array{seq: int, hash: string}|false|null */
    private function readUnlocked(string $tenantId): array|false|null
    {
        $file = $this->path($tenantId);
        if (! is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        if (! is_array($data) || ! is_int($data['seq'] ?? null) || ! is_string($data['hash'] ?? null) || ! is_string($data['key_id'] ?? null) || ! is_string($data['mac'] ?? null)
            || ! $this->keys->has($data['key_id']) || ! hash_equals($this->mac($data['key_id'], $tenantId, $data['seq'], $data['hash']), $data['mac'])) {
            return false;
        }

        return ['seq' => $data['seq'], 'hash' => $data['hash']];
    }

    private function mac(string $keyId, string $tenantId, int $seq, string $hash): string
    {
        return $this->keys->hash($keyId, 'anchor', "{$tenantId}|{$seq}|{$hash}");
    }
}
