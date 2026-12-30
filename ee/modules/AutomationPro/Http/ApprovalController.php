<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\ApiToken;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\Approvals;
use Modules\AutomationPro\Domain\Question;
use Modules\AutomationPro\Domain\Vote;

/**
 * Approvals asked of the signed-in person, and those they ask for. For everybody else they are not there.
 *
 * @phpstan-type Person array{name: string, by: string|null, approved: bool|null, comment: string|null, at: string|null, unsent: bool}
 * @phpstan-type Way array{name: string, customer: bool, state: string, everybody: bool, people: list<Person>}
 * @phpstan-type Row array{id: string, subject: string, detail: string|null, link: string|null, status: string, asked_by: string, due_at: string, step: int, attempt: int, seen: string|null, for: string|null, steps: list<Way>, votes: list<Person>}
 */
class ApprovalController extends Controller
{
    private const int OPEN = 200;

    private const int DONE = 30;

    private const array PERSON = ['name' => 'string', 'by' => 'string|null', 'approved' => 'boolean|null', 'comment' => 'string|null', 'at' => 'string|null', 'unsent' => 'boolean'];

    private const array ROW = [
        'id' => 'string', 'subject' => 'string', 'detail' => 'string|null', 'link' => 'string|null', 'status' => 'string', 'asked_by' => 'string', 'due_at' => 'string', 'step' => 'integer', 'attempt' => 'integer', 'seen' => 'string|null', 'for' => 'string|null',
        'steps' => [['name' => 'string', 'customer' => 'boolean', 'state' => 'string', 'everybody' => 'boolean', 'people' => [self::PERSON]]], 'votes' => [self::PERSON],
    ];

    public function index(Request $request, Approvals $approvals): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('AutomationPro::Approvals', [
            'open' => self::rows($approvals->of($user, true)->limit(self::OPEN), $approvals, $user), 'done' => self::rows($approvals->of($user, false)->limit(self::DONE), $approvals, $user, false), 'asked' => self::rows($approvals->askedBy($user)->limit(self::DONE), $approvals, $user, false),
            'secondFactor' => $approvals->needSecondFactor($user),
        ]);
    }

    public function show(Request $request, string $approval, Approvals $approvals): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('AutomationPro::Approval', ['approval' => self::row($approvals, $approval, $user)]);
    }

    public function decide(Request $request, string $approval, Approvals $approvals): RedirectResponse
    {
        $this->answer($request, $approval, $approvals);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('automation_pro:toast.decided')]);

        return to_route('automation_pro.approvals.index');
    }

    #[ApiOperation(summary: 'Approvals asked of the owner of the token; state=done for those answered or over, state=asked for those a rule of theirs asks for. "steps" is the whole way, "votes" the answers so far.', scope: 'automation_pro:read', permission: null, response: ['data' => [self::ROW]], tag: 'Automation')]
    public function list(Request $request, Approvals $approvals): JsonResponse
    {
        $user = $this->currentUser($request);

        return response()->json(['data' => match ($request->string('state')->toString()) {
            'done' => self::rows($approvals->of($user, false)->limit(self::DONE), $approvals, $user, false),
            'asked' => self::rows($approvals->askedBy($user)->limit(self::DONE), $approvals, $user, false),
            default => self::rows($approvals->of($user, true)->limit(self::OPEN), $approvals, $user),
        }]);
    }

    #[ApiOperation(summary: 'One approval with all its steps, for who was asked and for who asks. "seen" is null when there is nothing to answer now; "detail" is null for who only set the rule off; "for" names who is away when a deputy reads it.', scope: 'automation_pro:read', permission: null, response: self::ROW, tag: 'Automation')]
    public function one(Request $request, string $approval, Approvals $approvals): JsonResponse
    {
        return response()->json(self::row($approvals, $approval, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Approve or refuse the step that waits; a refusal needs a comment. Send "seen" as it was read, so that an answer never counts for another step or a changed text. Closed to connected apps: a person decides.', scope: 'automation_pro:write', permission: null, response: ['decided' => 'boolean'], request: ['approved' => 'boolean', 'comment' => 'string|null', 'seen' => 'string'], tag: 'Automation')]
    public function vote(Request $request, string $approval, Approvals $approvals): JsonResponse
    {
        $token = $this->currentUser($request)->currentAccessToken();
        abort_if($token instanceof ApiToken && is_string($token->app_id), 403);
        $this->answer($request, $approval, $approvals);

        return response()->json(['decided' => true]);
    }

    private function answer(Request $request, string $id, Approvals $approvals): void
    {
        $request->validate(['approved' => ['required', 'boolean'], 'comment' => ['nullable', 'string', 'max:2000'], 'seen' => ['required', 'string', 'max:100']]);
        $approvals->decide($id, $request->boolean('approved'), $request->string('comment')->trim()->toString() ?: null, $this->currentUser($request), $request->string('seen')->toString());
    }

    /** @return Row */
    private static function row(Approvals $approvals, string $id, User $user): array
    {
        return self::rows(Approval::query()->with('votes')->whereKey($approvals->find($id, $user)->id), $approvals, $user)[0];
    }

    /**
     * @param  Builder<Approval>  $query
     * @param  bool  $asks  whether the reader may have something to answer
     * @return list<Row>
     */
    private static function rows(Builder $query, Approvals $approvals, User $reader, bool $asks = true): array
    {
        $found = $query->get();
        $ids = $found->flatMap(fn (Approval $a): array => [$a->asked_by, ...$a->votes->pluck('user_id')->all(), ...$a->votes->pluck('decided_by')->filter()->all(), ...array_merge(...array_column($a->plan ?? [], 'who'))])->unique()->values();
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();

        $questions = Question::query()->whereIn('approval_id', $found->modelKeys())->orderBy('id')->get();
        $away = $approvals->away($reader);

        return array_values($found->map(function (Approval $a) use ($names, $approvals, $reader, $asks, $away, $questions): array {
            $status = $a->status === 'open' && $a->due_at->isPast() ? 'expired' : $a->status;
            $person = fn (Vote $v): array => ['name' => $names[$v->user_id] ?? '', 'by' => $v->decided_by === null ? null : $names[$v->decided_by] ?? '', 'approved' => $v->approved, 'comment' => $v->comment, 'at' => $v->decided_at?->toIso8601String(), 'unsent' => false];

            return [
                'id' => $a->id, 'subject' => $a->subject, 'detail' => $approvals->reads($a, $reader, $away) ? $a->detail : null, 'link' => $a->link, 'status' => $status, 'asked_by' => $names[$a->asked_by] ?? '', 'due_at' => $a->due_at->toIso8601String(),
                'step' => $a->position, 'attempt' => $a->attempt, ...($asks ? $approvals->answers($a, $reader, $away) : ['seen' => null, 'for' => null]), 'steps' => self::way($a, $status, $names, $person, $questions->where('approval_id', $a->id)),
                // When the time was over, nobody is named as slow.
                'votes' => array_values($a->votes->filter(fn (Vote $v): bool => $v->attempt === $a->attempt && ($v->approved !== null || $status === 'open'))->map($person)->all()),
            ];
        })->all());
    }

    /**
     * @param  array<string, string>  $names
     * @param  callable(Vote): Person  $person
     * @param  Collection<int, Question>  $questions
     * @return list<Way> what every step said or will ask
     */
    private static function way(Approval $a, string $status, array $names, callable $person, Collection $questions): array
    {
        $way = [];
        foreach ($a->plan ?? [['name' => '', 'who' => [], 'everybody' => $a->everybody]] as $i => $step) {
            $at = $i + 1;
            $votes = $a->votes->filter(fn (Vote $v): bool => $v->attempt === $a->attempt && $v->position === $at);
            $waits = $at === $a->position && $status === 'open';
            $state = match (true) {
                $at > $a->position => 'later',
                $waits => 'now',
                $at < $a->position || $status === 'approved' => 'done',
                $status === 'refused' => 'refused',
                default => 'over',
            };
            $way[] = [
                'name' => $step['name'], 'customer' => ($step['ask'] ?? 'team') === 'customer', 'everybody' => $step['everybody'], 'state' => $state,
                'people' => $at > $a->position ? array_map(fn (string $id): array => ['name' => $names[$id] ?? '', 'by' => null, 'approved' => null, 'comment' => null, 'at' => null, 'unsent' => false], $step['who'])
                    : [...array_values($votes->filter(fn (Vote $v): bool => $waits || $v->approved !== null)->map($person)->all()), ...self::customers($questions->where('attempt', $a->attempt)->where('position', $at), $waits)],
            ];
        }

        return $way;
    }

    /**
     * Contacts of the customer: "name" is the contact, "by" what was typed behind the link, which proves nobody.
     *
     * @param  Collection<int, Question>  $questions
     * @return list<Person>
     */
    private static function customers(Collection $questions, bool $waits): array
    {
        return array_values($questions->filter(fn (Question $q): bool => $q->approved !== null || ($waits && $q->ended_at === null))->map(fn (Question $q): array => [
            'name' => $q->contact_name, 'by' => $q->name, 'approved' => $q->approved, 'comment' => $q->comment, 'at' => $q->decided_at?->toIso8601String(), 'unsent' => $q->approved === null && $q->mail_status === 'failed',
        ])->all());
    }
}
