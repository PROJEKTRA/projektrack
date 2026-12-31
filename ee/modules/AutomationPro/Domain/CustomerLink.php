<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Domain;

use App\Authorization\Permissions;
use App\I18n\Strings;
use App\Models\SharedLink;
use App\Models\User;
use App\SharedLinks\SharedLinkRecipients;
use App\SharedLinks\SharedLinks;
use App\SharedLinks\SharedLinkTarget;
use App\Support\Lists;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a contact sees and says through the link of a question (S-2000): the text written for them and nothing else of
 * the approval. Opening it decides nothing. Guests get no texts of modules, so every word comes with the page.
 */
final class CustomerLink implements SharedLinkRecipients, SharedLinkTarget
{
    public const string TYPE = 'automation_question';

    /** Answers per link and hour. */
    private const int ANSWERS = 20;

    public function __construct(private readonly Questions $questions, private readonly Approvals $approvals, private readonly Permissions $permissions, private readonly Strings $strings) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function module(): string
    {
        return 'automation_pro';
    }

    public function actions(): array
    {
        return ['view' => false, 'approve' => true, 'refuse' => true];
    }

    /** An answer stays to be read; a question ends with its contact. */
    public function find(string $id): ?Model
    {
        $question = Question::query()->whereNull('ended_at')->find($id);

        return $question !== null && ($question->approved !== null || $this->questions->stands($question)) ? $question : null;
    }

    public function recipients(array $linkIds): array
    {
        $links = SharedLink::query()->whereIn('id', $linkIds)->where('target_type', self::TYPE)->pluck('target_id', 'id');
        $addresses = Question::query()->whereIn('id', Lists::strings($links))->pluck('recipient', 'id');
        /** @var array<string, string> $found */
        $found = $links->map(fn (mixed $id): mixed => $addresses->get(is_string($id) ? $id : ''))->filter()->all();

        return $found;
    }

    public function canShare(User $user, Model $object): bool
    {
        return $object instanceof Question && $user->id === $object->approval->asked_by && $this->permissions->allows($user, 'automation_pro.send', $object->approval->project_id);
    }

    public function respond(SharedLink $link, Model $object, string $action, Request $request): Response
    {
        abort_unless($object instanceof Question, 404);
        $here = SharedLinks::here($request);
        if ($action === 'view') {
            return Inertia::render('AutomationPro::Shared', $this->props($object, $here))->toResponse($request);
        }
        $back = substr($here, 0, (int) strrpos($here, '/'));
        try {
            // Whoever is signed in works for the company; the answer is for the customer. A contact with an account has the portal.
            if ($request->user() !== null) {
                throw ValidationException::withMessages(['question' => $this->say($object, 'signed_in')]);
            }
            /** @var array{name: string, comment?: string|null, seen: string} $data */
            $data = Validator::make($request->all(), ['name' => ['required', 'string', 'max:191'], 'comment' => ['nullable', 'string', 'max:2000'], 'seen' => ['required', 'string', 'size:64']])->validate();
            abort_if(RateLimiter::tooManyAttempts("automation-question:{$link->id}", self::ANSWERS), 429);
            RateLimiter::hit("automation-question:{$link->id}", 3600);
            $this->approvals->answer($object->id, $action === 'approve', $data['comment'] ?? null, $data['seen'], [
                'name' => $data['name'], 'via' => 'link', 'shared_link_id' => $link->id, 'ip_prefix' => SharedLinks::shortenIp($request->ip()), 'browser' => SharedLinks::browserFamily($request->userAgent()),
            ]);
        } catch (ValidationException $e) {
            return redirect()->to($back)->withErrors($e->errors());
        }

        return redirect()->to($back);
    }

    /** @return array<string, mixed> */
    private function props(Question $question, string $here): array
    {
        $words = [];
        foreach (['title', 'your_name', 'comment', 'yes', 'no'] as $word) {
            $words[$word] = $this->say($question, $word);
        }

        return [
            'locale' => $question->locale, 'dir' => $this->strings->direction($question->locale), 'here' => $here, 'words' => $words,
            'seller' => $question->shown['seller'], 'text' => $question->shown['text'], 'until' => $question->shown['until'], 'note' => $question->shown['note'],
            'seen' => $question->shown_hash, 'open' => $this->questions->open($question, $question->approval), 'state' => $this->questions->state($question, $question->approval), 'comment' => $question->comment,
        ];
    }

    private function say(Question $question, string $key): string
    {
        return $this->strings->get("automation_pro:customer.{$key}", [], $question->locale);
    }
}
