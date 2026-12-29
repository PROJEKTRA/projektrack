<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Authorization;

use App\Audit\AuditLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * An administrator looks at the program as a role or a person sees it (S-1786). Kept in the
 * session; App\Http\Middleware\LookAsPreview applies it to every page and refuses every change.
 */
final class Preview
{
    public const string PERMISSION = 'core.roles.manage';

    private const string KEY = 'authorization.preview';

    public function __construct(private readonly Permissions $permissions, private readonly AuditLog $audit) {}

    public function start(Session $session, User $actor, Role|User $subject): void
    {
        $session->put(self::KEY, ['kind' => $subject instanceof Role ? 'role' : 'person', 'id' => $subject->id]);
        $this->audit->record('roles.preview.started', $subject, [], $actor);
    }

    public function end(Session $session, User $actor): Role|User|null
    {
        $subject = $this->subject($session);
        $kept = $session->pull(self::KEY);
        if (is_array($kept)) {
            // A role or person that is gone is still named by its id.
            $this->audit->record('roles.preview.ended', $subject ?? [$kept['kind'] === 'role' ? 'roles' : 'users', is_string($kept['id'] ?? null) ? $kept['id'] : null], [], $actor);
        }

        return $subject;
    }

    /**
     * From here on the rights of this request are those of the role or person. A preview ends by itself
     * when its role or person is gone, or the administrator may not manage roles any more.
     */
    public function apply(Session $session, User $viewer): bool
    {
        $this->permissions->lookAs($viewer, null);
        if (! $session->has(self::KEY)) {
            return false;
        }
        $subject = $this->permissions->allows($viewer, self::PERMISSION) ? $this->subject($session) : null;
        if ($subject === null) {
            $this->end($session, $viewer);

            return false;
        }
        $this->permissions->lookAs($viewer, $subject);

        return true;
    }

    /** @return array{kind: string, name: string}|null for the bar at the top of the page */
    public function shown(Session $session): ?array
    {
        $subject = $this->subject($session);

        return $subject === null ? null : ['kind' => $subject instanceof Role ? 'role' : 'person', 'name' => $subject instanceof Role ? $subject->label() : $subject->name];
    }

    /** The person somebody looks as in this session, if it is one. */
    public function seenPerson(Session $session): ?User
    {
        $subject = $session->has(self::KEY) ? $this->subject($session) : null;

        return $subject instanceof User ? $subject : null;
    }

    private function subject(Session $session): Role|User|null
    {
        $kept = $session->get(self::KEY);
        $id = is_array($kept) && is_string($kept['id'] ?? null) ? $kept['id'] : '';

        return is_array($kept) && $kept['kind'] === 'role' ? Role::query()->find($id) : self::person($id);
    }

    /** Whom somebody can look as: people who can sign in. */
    public static function person(string $id): ?User
    {
        return User::query()->whereNull('deactivated_at')->where('user_type', '!=', UserType::Service)->find($id);
    }
}
