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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\Approvals;
use Modules\AutomationPro\Domain\Vote;

/**
 * Approvals asked of the signed-in person, and those they ask for. For everybody else they are not there.
 *
 * @phpstan-type Person array{name: string, by: string|null, approved: bool|null, comment: string|null, at: string|null}
 * @phpstan-type Way array{name: string, state: string, everybody: bool, people: list<Person>}
 * @phpstan-type Row array{id: string, subject: string, detail: string|null, link: string|null, status: string, asked_by: string, due_at: string, step: int, attempt: int, seen: string|null, for: string|null, steps: list<Way>, votes: list<Person>}
 */
class ApprovalController extends Controller
{
    private const int OPEN = 200;

    private const int DONE = 30;

    private const array PERSON = ['name' => 'string', 'by' => 'string|null', 'approved' => 'boolean|null', 'comment' => 'string|null', 'at' => 'string|null'];

    private const array ROW = [
        'id' => 'string', 'subject' => 'string', 'detail' => 'string|null', 'link' => 'string|null', 'status' => 'string', 'asked_by' => 'string', 'due_at' => 'string', 'step' => 'integer', 'attempt' => 'integer', 'seen' => 'string|null', 'for' => 'string|null',
        'steps' => [['name' => 'string', 'state' => 'string', 'everybody' => 'boolean', 'people' => [self::PERSON]]], 'votes' => [self::PERSON],
    ];

    public function index(Request $request, Approvals $approvals): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('AutomationPro::Approvals', [
            'open' => self::rows($approvals->of($user, true)->limit(self::OPEN), $approvals, $user), 'done' => self::rows($approvals->of($user, false)->limit(self::DONE)), 'asked' => self::rows($approvals->askedBy($user)->limit(self::DONE)),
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
            'done' => self::rows($approvals->of($user, false)->limit(self::DONE)),
            'asked' => self::rows($approvals->askedBy($user)->limit(self::DONE)),
            default => self::rows($approvals->of($user, true)->limit(self::OPEN), $approvals, $user),
        }]);
    }

    #[ApiOperation(summary: 'One approval with all its steps, for who was asked and for who asks. "seen" is null when there is nothing to answer now; "for" names who is away when a deputy reads it.', scope: 'automation_pro:read', permission: null, response: self::ROW, tag: 'Automation')]
    public function one(Request $request, string $approval, Approvals $approvals): JsonResponse
    {
        return response()->json(self::row($approvals, $approval, $this->currentUser($request)));
    }

    #[ApiOperation(summary: 'Approve or refuse the step that waits; a refusal needs a comment. Send "seen" as it was read, so that an answer never counts for another step or a changed text. Closed to connected apps: a person decides.', scope: 'automation_pro:write', permission: null, response: ['decided' => 'boolean'], request: ['approved' => 'boolean', 'comment' => 'string|null', 'seen' => 'string|null'], tag: 'Automation')]
    public function vote(Request $request, string $approval, Approvals $approvals): JsonResponse
    {
        $token = $this->currentUser($request)->currentAccessToken();
        abort_if($token instanceof ApiToken && is_string($token->app_id), 403);
        $this->answer($request, $approval, $approvals);

        return response()->json(['decided' => true]);
    }

    private function answer(Request $request, string $id, Approvals $approvals): void
    {
        $request->validate(['approved' => ['required', 'boolean'], 'comment' => ['nullable', 'string', 'max:2000'], 'seen' => ['nullable', 'string', 'max:100']]);
        $approvals->decide($id, $request->boolean('approved'), $request->string('comment')->trim()->toString() ?: null, $this->currentUser($request), $request->string('seen')->toString() ?: null);
    }

    /** @return Row */
    private static function row(Approvals $approvals, string $id, User $user): array
    {
        return self::rows(Approval::query()->with('votes')->whereKey($approvals->find($id, $user)->id), $approvals, $user)[0];
    }

    /**
     * @param  Builder<Approval>  $query
     * @param  User|null  $reader  who may have something to answer
     * @return list<Row>
     */
    private static function rows(Builder $query, ?Approvals $approvals = null, ?User $reader = null): array
    {
        $found = $query->get();
        $ids = $found->flatMap(fn (Approval $a): array => [$a->asked_by, ...$a->votes->pluck('user_id')->all(), ...$a->votes->pluck('decided_by')->filter()->all(), ...array_merge(...array_column($a->plan ?? [], 'who'))])->unique()->values();
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();

        $away = $reader === null ? [] : $approvals?->away($reader);

        return array_values($found->map(function (Approval $a) use ($names, $approvals, $reader, $away): array {
            $status = $a->status === 'open' && $a->due_at->isPast() ? 'expired' : $a->status;
            $person = fn (Vote $v): array => ['name' => $names[$v->user_id] ?? '', 'by' => $v->decided_by === null ? null : $names[$v->decided_by] ?? '', 'approved' => $v->approved, 'comment' => $v->comment, 'at' => $v->decided_at?->toIso8601String()];

            return [
                'id' => $a->id, 'subject' => $a->subject, 'detail' => $a->detail, 'link' => $a->link, 'status' => $status, 'asked_by' => $names[$a->asked_by] ?? '', 'due_at' => $a->due_at->toIso8601String(),
                'step' => $a->position, 'attempt' => $a->attempt, ...($reader === null || $approvals === null ? ['seen' => null, 'for' => null] : $approvals->answers($a, $reader, $away)), 'steps' => self::way($a, $status, $names, $person),
                // When the time was over, nobody is named as slow.
                'votes' => array_values($a->votes->filter(fn (Vote $v): bool => $v->attempt === $a->attempt && ($v->approved !== null || $status === 'open'))->map($person)->all()),
            ];
        })->all());
    }

    /**
     * @param  array<string, string>  $names
     * @param  callable(Vote): Person  $person
     * @return list<Way> what every step said or will ask
     */
    private static function way(Approval $a, string $status, array $names, callable $person): array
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
                'name' => $step['name'], 'everybody' => $step['everybody'], 'state' => $state,
                'people' => $at > $a->position ? array_map(fn (string $id): array => ['name' => $names[$id] ?? '', 'by' => null, 'approved' => null, 'comment' => null, 'at' => null], $step['who'])
                    : array_values($votes->filter(fn (Vote $v): bool => $waits || $v->approved !== null)->map($person)->all()),
            ];
        }

        return $way;
    }
}
