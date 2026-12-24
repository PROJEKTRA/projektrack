<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\SharedLinks;

use App\Audit\AuditLog;
use App\Models\SharedLink;
use App\Models\User;
use App\Modules\TenantModules;
use App\Settings\Settings;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Tenant policy for external sharing (BL-061): when the setting
 * core.external_share_domains lists domains, a shared link or any other mail
 * to a person outside the company goes only to an address of those domains
 * (the domain after the @ must match exactly, subdomains are listed on their
 * own). Empty means no restriction. A refusal and every revocation are
 * audited, with domains and counts, never addresses.
 */
final class ExternalSharing
{
    public const string SETTING = 'core.external_share_domains';

    /** Links named in the list; more are revoked all the same by "revoke all". */
    public const int LIST_LIMIT = 200;

    public function __construct(
        private readonly Settings $settings,
        private readonly AuditLog $audit,
        private readonly SharedLinkTargets $targets,
        private readonly SharedLinks $links,
        private readonly TenantModules $modules,
    ) {}

    /** @return list<string> allowed domains in lower case; empty when the policy is off */
    public function domains(): array
    {
        $value = $this->settings->get(self::SETTING);
        $parts = is_string($value) ? preg_split('/[\s,;]+/', mb_strtolower($value), -1, PREG_SPLIT_NO_EMPTY) : [];

        return array_values(array_unique(array_filter(array_map(fn (string $d): string => ltrim($d, '@'), $parts ?: []), fn (string $d): bool => $d !== '')));
    }

    public function active(): bool
    {
        return $this->domains() !== [];
    }

    public function allows(string $email): bool
    {
        return ! $this->active() || in_array(self::domainOf($email), $this->domains(), true);
    }

    /**
     * Refuses addresses outside the policy, audited, before anything is made or
     * mailed. Call it before a transaction starts: an entry written inside one
     * is rolled back with it.
     *
     * @param  list<string>  $emails
     * @param  string  $context  what was meant, for example "quote"
     *
     * @throws ValidationException
     */
    public function ensure(array $emails, string $context, ?User $actor = null, string $field = 'recipients'): void
    {
        $outside = array_values(array_filter($emails, fn (string $email): bool => ! $this->allows($email)));
        if ($outside === []) {
            return;
        }

        $this->audit->record('external_sharing.refused', null, [
            'context' => $context,
            'count' => count($outside),
            'domains' => array_slice(array_values(array_unique(array_map(fn (string $e): string => self::domainOf($e) ?? '', $outside))), 0, 10),
        ], $actor);

        throw ValidationException::withMessages([$field => __('core:external_sharing.refused', ['domains' => implode(', ', $this->domains())])]);
    }

    /**
     * The address a link copied by hand is meant for (BL-127): asked for while
     * the policy is on and judged by it. Call it before anything is made.
     *
     * @throws ValidationException
     */
    public function recipientOfCopy(Request $request, string $context, User $actor): ?string
    {
        // Judged in the form it is kept in: lower case can be longer than what was typed.
        if (is_string($given = $request->input('recipient'))) {
            $request->merge(['recipient' => mb_strtolower(trim($given))]);
        }
        $request->validate(['recipient' => [$this->active() ? 'required' : 'nullable', 'string', 'email:rfc', 'max:191']]);
        if (! $request->filled('recipient')) {
            return null;
        }
        $recipient = $request->string('recipient')->toString();
        $this->ensure([$recipient], $context, $actor, 'recipient');

        return $recipient;
    }

    /**
     * Open links of the tenant mailed or copied for an address outside the
     * policy, newest first. Links without a known address are not judged. Empty
     * while the policy is off.
     *
     * @return list<array{link: SharedLink, recipient: string}>
     */
    public function outside(): array
    {
        if (! $this->active()) {
            return [];
        }

        $found = [];
        foreach ($this->targets->all() as $target) {
            if (! $target instanceof SharedLinkRecipients || ! $this->modules->isEnabled($target->module())) {
                continue;
            }
            SharedLink::query()->where('target_type', $target->type())->whereNull('revoked_at')->where('expires_at', '>', now())
                ->chunkById(500, function (Collection $chunk) use ($target, &$found): void {
                    $recipients = $target->recipients(array_values(array_map(fn (SharedLink $link): string => $link->id, $chunk->all())));
                    foreach ($chunk as $link) {
                        $recipient = $link->recipient ?? $recipients[$link->id] ?? null;
                        if ($recipient !== null && ! $this->allows($recipient)) {
                            $found[] = ['link' => $link, 'recipient' => $recipient];
                        }
                    }
                });
        }
        usort($found, fn (array $a, array $b): int => [$b['link']->created_at?->getTimestamp() ?? 0, $b['link']->id] <=> [$a['link']->created_at?->getTimestamp() ?? 0, $a['link']->id]);

        return $found;
    }

    /**
     * For the screen and the API: the allowed domains and the links outside
     * them, at most LIST_LIMIT of them.
     *
     * @return array{domains: list<string>, total: int, links: list<array{id: string, type: string, recipient: string, created_by: string|null, created_at: string|null, expires_at: string, last_accessed_at: string|null}>}
     */
    public function report(): array
    {
        $outside = $this->outside();
        $shown = array_slice($outside, 0, self::LIST_LIMIT);
        $names = [];
        foreach (User::query()->whereIn('id', array_filter(array_map(fn (array $row): ?string => $row['link']->created_by, $shown)))->get(['id', 'name']) as $creator) {
            $names[$creator->id] = $creator->name;
        }

        return [
            'domains' => $this->domains(),
            'total' => count($outside),
            'links' => array_map(fn (array $row): array => [
                'id' => $row['link']->id,
                'type' => $row['link']->target_type,
                'recipient' => $row['recipient'],
                'created_by' => $row['link']->created_by !== null ? ($names[$row['link']->created_by] ?? null) : null,
                'created_at' => $row['link']->created_at?->toIso8601String(),
                'expires_at' => $row['link']->expires_at->toIso8601String(),
                'last_accessed_at' => $row['link']->last_accessed_at?->toIso8601String(),
            ], $shown),
        ];
    }

    /**
     * Revokes the links outside the policy, or only the one named; each is
     * audited as a revocation, and revoking all adds one entry with the count.
     *
     * @return int how many links were revoked; 0 for a link that is not outside the policy
     */
    public function revoke(User $actor, ?string $id = null): int
    {
        $rows = array_values(array_filter($this->outside(), fn (array $row): bool => $id === null || $row['link']->id === $id));

        return DB::transaction(function () use ($rows, $actor, $id): int {
            foreach ($rows as $row) {
                $this->links->revoke($row['link'], $actor);
            }
            if ($id === null && $rows !== []) {
                $this->audit->record('external_sharing.revoked_outside', null, ['count' => count($rows)], $actor);
            }

            return count($rows);
        });
    }

    /** The domain of an address in lower case, or null when it has none. */
    public static function domainOf(string $email): ?string
    {
        // Only a plain address is judged: comments, quotes or a second @ are read differently by mail systems, so they never pass.
        if (preg_match('/^[^\s@()"\\\\<>,;]+@[^\s@()"\\\\<>,;]+$/u', trim($email)) !== 1) {
            return null;
        }
        $at = strrpos($email, '@');
        $domain = $at === false ? '' : mb_strtolower(trim(substr($email, $at + 1)));

        return $domain === '' ? null : $domain;
    }
}
