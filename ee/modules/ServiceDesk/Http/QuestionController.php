<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Modules\ServiceDesk\Contracts\PortalQuestions;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\Visitor;

/** A customer answers a question on the first page of the portal (S-2000). */
class QuestionController extends Controller
{
    public function store(Request $request, string $question, Visitor $visitor, PortalQuestions $questions): RedirectResponse
    {
        $user = $visitor->user();
        // Whoever looks as a contact never speaks for them.
        abort_unless($request->user()?->getAuthIdentifier() === $user->id, 403);
        $request->validate(['approved' => ['required', 'boolean'], 'comment' => ['nullable', 'string', 'max:2000'], 'seen' => ['required', 'string', 'size:64']]);
        $questions->answer($question, self::contacts($visitor), $user->email, $request->boolean('approved'), $request->string('comment')->trim()->toString() ?: null, $request->string('seen')->toString(), $user->name, $request->ip(), $request->userAgent());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:portal.questions.answered')]);

        return to_route('portal.home');
    }

    /** @return array<string, string> customer => contact */
    public static function contacts(Visitor $visitor): array
    {
        return array_map(fn (PortalAccount $tie): string => $tie->contact_id, $visitor->ties());
    }
}
