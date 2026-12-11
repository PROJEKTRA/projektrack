<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\AutomationPro\Http;

use App\Api\ApiOperation;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\AutomationPro\Domain\Approval;
use Modules\AutomationPro\Domain\Approvals;
use Modules\AutomationPro\Domain\Vote;

/**
 * Approvals asked of the signed-in person. Who was not asked sees nothing.
 */
class ApprovalController extends Controller
{
    private const int DONE = 30;

    public function index(Request $request, Approvals $approvals): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('AutomationPro::Approvals', ['open' => self::rows($approvals, $user, true), 'done' => self::rows($approvals, $user, false)]);
    }

    public function decide(Request $request, string $approval, Approvals $approvals): RedirectResponse
    {
        $this->answer($request, $approval, $approvals);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('automation_pro:toast.decided')]);

        return to_route('automation_pro.approvals.index');
    }

    #[ApiOperation(summary: 'Approvals asked of the owner of the token; state=done for those answered or over', scope: 'automation_pro:read', permission: null, response: ['data' => [['id' => 'string', 'subject' => 'string', 'detail' => 'string|null', 'link' => 'string|null', 'status' => 'string', 'asked_by' => 'string', 'due_at' => 'string', 'votes' => [['name' => 'string', 'approved' => 'boolean|null', 'comment' => 'string|null']]]]], tag: 'Automation')]
    public function list(Request $request, Approvals $approvals): JsonResponse
    {
        return response()->json(['data' => self::rows($approvals, $this->currentUser($request), $request->string('state')->toString() !== 'done')]);
    }

    #[ApiOperation(summary: 'Approve or refuse; a refusal needs a comment', scope: 'automation_pro:write', permission: null, response: ['decided' => 'boolean'], request: ['approved' => 'boolean', 'comment' => 'string|null'], tag: 'Automation')]
    public function vote(Request $request, string $approval, Approvals $approvals): JsonResponse
    {
        $this->answer($request, $approval, $approvals);

        return response()->json(['decided' => true]);
    }

    private function answer(Request $request, string $id, Approvals $approvals): void
    {
        $request->validate(['approved' => ['required', 'boolean'], 'comment' => ['nullable', 'string', 'max:2000']]);
        $approvals->decide($id, $request->boolean('approved'), $request->string('comment')->trim()->toString() ?: null, $this->currentUser($request));
    }

    /** @return list<array{id: string, subject: string, detail: string|null, link: string|null, status: string, asked_by: string, due_at: string, votes: list<array{name: string, approved: bool|null, comment: string|null}>}> */
    private static function rows(Approvals $approvals, User $user, bool $open): array
    {
        $found = $approvals->of($user, $open)->limit($open ? 200 : self::DONE)->get();
        $ids = $found->flatMap(fn (Approval $a): array => [$a->asked_by, ...$a->votes->pluck('user_id')->all()])->unique()->values();
        /** @var array<string, string> $names */
        $names = User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();

        return array_values($found->map(fn (Approval $a): array => [
            'id' => $a->id, 'subject' => $a->subject, 'detail' => $a->detail, 'link' => $a->link, 'status' => $a->status === 'open' && $a->due_at->isPast() ? 'expired' : $a->status, 'asked_by' => $names[$a->asked_by] ?? '', 'due_at' => $a->due_at->toIso8601String(),
            'votes' => array_values($a->votes->map(fn (Vote $v): array => ['name' => $names[$v->user_id] ?? '', 'approved' => $v->approved, 'comment' => $v->comment])->all()),
        ])->all());
    }
}
