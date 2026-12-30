<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Privacy;

use App\Auth\Oidc\UserIdentity;
use App\Auth\Passkeys\UserPasskey;
use App\Auth\Sessions;
use App\Authorization\RoleManager;
use App\Models\ApiToken;
use App\Models\AppNotification;
use App\Models\AuditEntry;
use App\Models\NotificationPreference;
use App\Models\Role;
use App\Models\SharedLink;
use App\Models\StoredFile;
use App\Models\User;
use App\SavedViews\SavedView;
use App\SavedViews\SavedViewTile;
use App\SecondLook\SecondLook;
use App\Users\Department;
use App\Users\DepartmentStay;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** The account itself: who the person is, how they sign in and what they were told. */
final readonly class AccountRecords implements PersonalRecords
{
    public function __construct(private Sessions $sessions, private RoleManager $roles) {}

    public function area(): string
    {
        return 'account';
    }

    public function export(User $person): array
    {
        return [
            'account' => [[
                'name' => $person->name, 'email' => $person->email, 'kind' => $person->user_type->value, 'language' => $person->locale, 'formats' => $person->format_locale, 'time_zone' => $person->timezone, 'compact_display' => $person->compact,
                'skills' => $person->skills, 'languages' => $person->languages, 'department' => Department::query()->find($person->department_id)?->name,
                'leads_departments' => array_values(array_filter(Department::query()->where('lead_id', $person->id)->orderBy('name')->pluck('name')->all(), is_string(...))),
                'roles' => array_values($person->roles()->get()->map(fn (Role $r): string => $r->label())->all()),
                'two_factor_since' => $person->two_factor_confirmed_at?->toIso8601ZuluString(), 'created' => $person->created_at?->toIso8601ZuluString(), 'deactivated' => $person->deactivated_at?->toIso8601ZuluString(),
                'first_day' => $person->first_day?->toDateString(), 'last_day' => $person->last_day?->toDateString(),
            ]],
            'departments' => array_values(DepartmentStay::query()->where('user_id', $person->id)->orderBy('valid_from')->get()->map(fn (DepartmentStay $s): array => ['department' => Department::query()->find($s->department_id)?->name, 'from' => $s->valid_from->toDateString()])->all()),
            'sessions' => array_values(DB::table('sessions')->where('user_id', $person->id)->get(['ip_address', 'user_agent', 'last_activity'])
                ->map(fn (object $s): array => ['address' => $s->ip_address ?? null, 'browser' => $s->user_agent ?? null, 'last_used' => is_numeric($s->last_activity ?? null) ? gmdate('Y-m-d\TH:i:s\Z', (int) $s->last_activity) : null])->all()),
            'api_tokens' => array_values(ApiToken::query()->where('tokenable_id', $person->id)->get()
                ->map(fn (ApiToken $t): array => ['name' => $t->name, 'may' => $t->abilities, 'created' => $t->created_at?->toIso8601ZuluString(), 'last_used' => $t->last_used_at?->toIso8601ZuluString(), 'expires' => $t->expires_at->toIso8601ZuluString()])->all()),
            'other_sign_ins' => array_values(UserIdentity::query()->where('user_id', $person->id)->get()->map(fn (UserIdentity $i): array => ['last_used' => $i->used_at?->toIso8601ZuluString()])->all()),
            'passkeys' => array_values(UserPasskey::query()->where('user_id', $person->id)->get()->map(fn (UserPasskey $p): array => ['name' => $p->name, 'address' => $p->address, 'created' => $p->created_at?->toIso8601ZuluString(), 'last_used' => $p->last_used_at?->toIso8601ZuluString()])->all()),
            'shared_links' => array_values(SharedLink::query()->where('created_by', $person->id)->get()->map(fn (SharedLink $l): array => ['created' => $l->created_at?->toIso8601ZuluString(), 'expires' => $l->expires_at->toIso8601ZuluString()])->all()),
            'files' => array_values(StoredFile::query()->where('uploaded_by', $person->id)->orderBy('id')->get()->map(fn (StoredFile $f): array => ['name' => $f->original_name, 'bytes' => $f->size_bytes, 'uploaded' => $f->created_at?->toIso8601ZuluString()])->all()),
            'notices' => array_values(AppNotification::query()->where('user_id', $person->id)->orderBy('id')->get()->map(fn (AppNotification $n): array => ['kind' => $n->type, 'sent' => $n->created_at?->toIso8601ZuluString(), 'read' => $n->read_at?->toIso8601ZuluString()])->all()),
            // What the person asked for or answered as the second person (S-1890, S-1891), with the own reasons only.
            'second_looks' => array_values(SecondLook::query()->where('asked_by', $person->id)->orWhere('decided_by', $person->id)->orderBy('id')->get()->map(fn (SecondLook $l): array => [
                'of' => $l->record_type, 'action' => $l->action, 'status' => $l->status, 'asked' => $l->asked_by === $person->id ? $l->created_at->toIso8601ZuluString() : null, ...($l->decided_by === $person->id ? ['answered' => $l->decided_at?->toIso8601ZuluString(), 'reason' => $l->reason] : []),
            ])->all()),
            'choice_of_notices' => array_values(NotificationPreference::query()->where('user_id', $person->id)->get()->map(fn (NotificationPreference $n): array => ['kind' => $n->type, 'by' => $n->channel, 'how_often' => $n->frequency])->all()),
            'saved_views' => array_values(SavedView::query()->where('owner_id', $person->id)->orderBy('id')->get()->map(fn (SavedView $v): array => ['list' => $v->list, 'name' => $v->name, 'shared' => $v->shared, 'filters' => $v->address])->all()),
            'dashboard_views' => array_values(SavedView::query()->whereIn('id', SavedViewTile::query()->where('user_id', $person->id)->select('view_id'))->orderBy('id')->get()->map(fn (SavedView $v): array => ['list' => $v->list, 'name' => $v->name])->all()),
            // What the person did, and what was done to the account. The address of the network only for the own actions.
            'log' => array_values(AuditEntry::query()->where(fn ($q) => $q->where('actor_id', $person->id)->orWhere(fn ($q) => $q->where('subject_type', 'users')->where('subject_id', $person->id)))->orderBy('seq')->toBase()->get(['occurred_at', 'action', 'actor_id', 'ip_address'])
                ->map(fn (object $e): array => ['at' => is_string($e->occurred_at ?? null) ? CarbonImmutable::parse($e->occurred_at, 'UTC')->toIso8601ZuluString() : null, 'what' => $e->action ?? null, 'address' => ($e->actor_id ?? null) === $person->id ? ($e->ip_address ?? null) : null])->all()),
        ];
    }

    public function open(User $person): array
    {
        return [];
    }

    public function forget(User $person, string $former): void
    {
        $this->sessions->endAll($person);
        foreach ($person->roles()->get() as $role) {
            $this->roles->revoke($person, $role);
        }
        Department::query()->where('lead_id', $person->id)->update(['lead_id' => null]);
        DB::table('sessions')->where('user_id', $person->id)->delete();
        DB::table('oauth_grants')->where('user_id', $person->id)->delete();
        ApiToken::query()->where('tokenable_id', $person->id)->delete();
        UserIdentity::query()->where('user_id', $person->id)->delete();
        UserPasskey::query()->where('user_id', $person->id)->delete();
        SavedViewTile::query()->where('user_id', $person->id)->delete();
        SavedView::query()->where('owner_id', $person->id)->where('shared', false)->delete();
        NotificationPreference::query()->where('user_id', $person->id)->delete();
        AppNotification::query()->where('user_id', $person->id)->delete();
        // What others were told about the person holds the name as text.
        AppNotification::query()->select(['id', 'tenant_id', 'data'])->lazyById(500)
            ->filter(fn (AppNotification $n): bool => Mentions::in(implode("\n", array_map(strval(...), $n->data['args'] ?? [])), $person))
            ->each(fn (AppNotification $n) => $n->delete());
    }
}
