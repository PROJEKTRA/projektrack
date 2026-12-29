<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Audit;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes a tenant's audit chain and finds the first broken entry: a
 * changed field, a removed or reordered entry, a forged hash or a cut-off tail
 * (compared with the chain head). The result is kept on the chain head for
 * the integrity warning in the admin UI.
 */
final class ChainVerifier
{
    private const int BATCH = 500;

    public function __construct(
        private readonly ChainKeys $keys,
        private readonly AuditAnchor $anchor,
    ) {}

    public function verify(string $tenantId): VerificationResult
    {
        $expectedSeq = 1;
        $prevHash = AuditLog::GENESIS;
        $broken = null;
        $latest = '';
        /** @var array<string, string|null> $keys the keys seen so far, each with the last moment it may write; null while it counts */
        $keys = [];

        // The head as it stands now (SEC-32): entries written while the scan
        // runs lie beyond it and are checked next time, not taken as a break.
        $head = DB::table('audit_chain_heads')->where('tenant_id', $tenantId)->first(['last_seq', 'last_hash']);
        $upTo = $head !== null && is_numeric($head->last_seq) ? (int) $head->last_seq : null;
        $query = DB::table('audit_log')->where('tenant_id', $tenantId)
            ->when($upTo !== null, fn ($q) => $q->where('seq', '<=', $upTo))
            ->orderBy('seq');

        foreach ($query->lazy(self::BATCH) as $row) {
            /** @var array<string, mixed> $entry */
            $entry = (array) $row;
            $seq = is_numeric($entry['seq'] ?? null) ? (int) $entry['seq'] : -1;
            $keyId = is_string($entry['key_id'] ?? null) ? $entry['key_id'] : '';
            $hash = is_string($entry['hash'] ?? null) ? $entry['hash'] : '';

            $latest = max($latest, is_string($entry['occurred_at'] ?? null) ? $entry['occurred_at'] : '');

            $problem = match (true) {
                $seq !== $expectedSeq => VerificationResult::GAP,
                ($entry['prev_hash'] ?? null) !== $prevHash => VerificationResult::LINK,
                ! $this->keys->has($keyId) => VerificationResult::UNKNOWN_KEY,
                ! hash_equals($this->keys->hash($keyId, $prevHash, AuditLog::canonical($entry)), $hash) => VerificationResult::CHANGED,
                // A key that was changed only checks what it wrote: whoever knows it adds nothing with it (S-1881).
                isset($keys[$keyId]) && $latest > $keys[$keyId] => VerificationResult::CHANGED,
                default => null,
            };

            if ($problem !== null) {
                $broken = new VerificationResult(false, $expectedSeq - 1, $expectedSeq, $problem);
                break;
            }

            $keys[$keyId] ??= null;
            if (($entry['action'] ?? null) === 'core.key_changed') {
                // A day, for a page or a worker that was still running with the earlier key.
                $end = CarbonImmutable::parse($latest, 'UTC')->addDay()->format('Y-m-d H:i:s.u');
                foreach ($keys as $id => $until) {
                    $keys[$id] = $until ?? ($id === $keyId ? null : $end);
                }
            }

            $prevHash = $hash;
            $expectedSeq++;
        }

        $checked = $expectedSeq - 1;
        $result = $broken ?? $this->compareWithHead($head, $checked, $prevHash);
        if ($result->intact) {
            $result = $this->compareWithAnchor($tenantId, $checked);
        }

        DB::table('audit_chain_heads')->where('tenant_id', $tenantId)->update([
            'verified_at' => now(),
            'verified_seq' => $result->checked,
            'broken_at_seq' => $result->brokenAtSeq,
            'updated_at' => now(),
        ]);

        return $result;
    }

    /**
     * @return list<string> tenant ids that have an audit chain, or an anchor of one that is gone
     */
    public function tenants(): array
    {
        $ids = [];
        foreach (DB::table('audit_chain_heads')->orderBy('tenant_id')->pluck('tenant_id') as $id) {
            if (is_string($id)) {
                $ids[] = $id;
            }
        }
        // A chain deleted with its head leaves only the anchor.
        $known = array_map(strtolower(...), $ids);
        foreach ($this->anchor->tenants() as $id) {
            if (! in_array(strtolower($id), $known, true)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /** The entry the anchor names must still be there, unchanged. */
    private function compareWithAnchor(string $tenantId, int $checked): VerificationResult
    {
        $anchor = $this->anchor->read($tenantId);
        if ($anchor === null) {
            return new VerificationResult(true, $checked, null, null, $checked === 0);
        }
        $hash = $anchor === false ? null : DB::table('audit_log')->where('tenant_id', $tenantId)->where('seq', $anchor['seq'])->value('hash');
        if ($anchor === false || $hash !== $anchor['hash']) {
            return new VerificationResult(false, $checked, $anchor === false ? $checked : min($anchor['seq'], $checked + 1), VerificationResult::ANCHOR);
        }

        return new VerificationResult(true, $checked, null, null, $anchor['seq'] >= $checked);
    }

    private function compareWithHead(?object $head, int $checked, string $lastHash): VerificationResult
    {
        if ($head === null) {
            return $checked === 0
                ? new VerificationResult(true, 0, null, null)
                : new VerificationResult(false, $checked, $checked, VerificationResult::HEAD);
        }

        /** @var object{last_seq: int|string, last_hash: string} $head */
        if ((int) $head->last_seq !== $checked || $head->last_hash !== $lastHash) {
            return new VerificationResult(false, $checked, min((int) $head->last_seq, $checked + 1), VerificationResult::HEAD);
        }

        return new VerificationResult(true, $checked, null, null);
    }
}
