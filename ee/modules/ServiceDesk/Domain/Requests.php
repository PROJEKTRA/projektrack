<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Automation\Happened;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\TaskGone;
use Modules\Work\Contracts\Tasks;

/**
 * Requests of customers and what is written in them (ADR-0012). Whoever calls this has checked who may.
 *
 * @phpstan-type Given array{company_id: string, contact_id: string|null, type: RequestType|null, subject: string, body: string|null, answers: list<array{label: string, value: string, field_id: string|null, raw: mixed}>, files: list<UploadedFile>, sent_key: string|null}
 */
final readonly class Requests
{
    /** Steps of a task that show in the history of the request. */
    private const array STEPS = ['work.moved', 'work.changed', 'work.commented'];

    public function __construct(private Desk $desk, private Placing $placing, private Tasks $tasks, private History $history, private MessageFiles $files, private Notices $notices, private AuditLog $audit) {}

    /**
     * A request a contact wrote in the portal.
     *
     * @param  Given  $given
     */
    public function arrive(array $given, User $requester): ServiceRequest
    {
        // The key of a form belongs to who sent it: nobody reaches the request of somebody else with it.
        $key = self::key($given['sent_key'], $requester);
        try {
            $request = $this->sent($key) ?? $this->files->saving($requester, function () use ($given, $requester, $key): ServiceRequest {
                $request = ServiceRequest::query()->create([
                    'number' => $this->desk->nextNumber(), 'company_id' => $given['company_id'], 'contact_id' => $given['contact_id'], 'requester_id' => $requester->id,
                    'request_type_id' => $given['type']?->id, 'only_requester' => $given['type']->only_requester ?? false, 'subject' => $given['subject'], 'answers' => $given['answers'] === [] ? null : $given['answers'],
                    'channel' => 'portal', 'public_status' => 'received', 'arrived_at' => now(), 'sent_key' => $key,
                ]);
                if ($given['body'] !== null || $given['files'] !== []) {
                    $this->write($request, 'customer', $requester, $given['body'], $given['files'], null);
                }
                $this->history->add($request, 'arrived', $requester, ['channel' => 'portal']);
                $this->audit->record('servicedesk.request_arrived', $request, ['channel' => 'portal'], $requester);

                return $request;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Sent twice at the same moment.
            return $this->sent($key) ?? throw $e;
        }
        if ($request->wasRecentlyCreated) {
            $this->placing->auto($request);
            $this->notices->received($request);
        }

        return $request;
    }

    /** @param list<UploadedFile> $files */
    public function answer(ServiceRequest $request, User $customer, ?string $body, array $files, ?string $sentKey): void
    {
        $key = self::key($sentKey, $customer);
        $again = $key !== null && ServiceMessage::query()->where('sent_key', $key)->exists();
        if ($again) {
            return;
        }
        $waited = false;
        try {
            $this->files->saving($customer, function () use ($request, $customer, $body, $files, $key, &$waited): void {
                $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
                $this->write($locked, 'customer', $customer, $body, $files, $key);
                $this->history->add($locked, 'answered', $customer);
                $waited = $locked->public_status === 'waiting';
                if ($waited) {
                    $locked->update(['public_status' => 'in_work']);
                    $this->history->add($locked, 'public_status', $customer, ['to' => 'in_work']);
                }
                $this->audit->record('servicedesk.message_arrived', $locked, [], $customer);
            });
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $this->notices->answered($request->refresh(), $customer);
    }

    /**
     * An answer of the company. "seen" is the last message its writer read: when somebody wrote meanwhile, it is
     * shown first.
     *
     * @param  list<UploadedFile>  $files
     *
     * @throws ValidationException
     */
    public function reply(ServiceRequest $request, User $actor, string $body, array $files, bool $wait, ?string $seen): ServiceMessage
    {
        $message = $this->files->saving($actor, function () use ($request, $actor, $body, $files, $wait, $seen): ServiceMessage {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            $last = ServiceMessage::query()->where('service_request_id', $locked->id)->orderByDesc('written_at')->orderByDesc('id')->value('id');
            if ($last !== null && $last !== $seen) {
                throw ValidationException::withMessages(['seen' => __('servicedesk:errors.written_meanwhile')]);
            }
            $message = $this->write($locked, 'staff', $actor, $body, $files, null);
            $this->history->add($locked, 'replied', $actor);
            if ($wait && $locked->public_status !== 'waiting') {
                $locked->update(['public_status' => 'waiting', 'solved_at' => null]);
                $this->history->add($locked, 'public_status', $actor, ['to' => 'waiting']);
            }
            $this->audit->record('servicedesk.message_sent', $locked, ['wait' => $wait], $actor);

            return $message;
        });
        $this->notices->replied($request->refresh(), $message);

        return $message;
    }

    /** What must not stand there goes, with its files; both sides read that it was removed (S-1896). */
    public function removeText(ServiceMessage $message, User $actor): void
    {
        DB::transaction(function () use ($message, $actor): void {
            $locked = ServiceMessage::query()->lockForUpdate()->findOrFail($message->id);
            if ($locked->removed_at !== null) {
                return;
            }
            $this->files->remove($locked, $actor);
            $locked->update(['body' => null, 'removed_at' => now(), 'removed_by' => $actor->id]);
            $request = ServiceRequest::query()->findOrFail($locked->service_request_id);
            $this->history->add($request, 'text_removed', $actor);
            $this->audit->record('servicedesk.text_removed', $locked, ['service_request_id' => $request->id], $actor);
        });
    }

    /** What happens to the task shows in the history, and its status in the portal. */
    public function onWork(Happened $event): void
    {
        if (! in_array($event->trigger, self::STEPS, true) || $event->itemId === null) {
            return;
        }
        $request = ServiceRequest::query()->where('issue_id', $event->itemId)->where('task_gone', false)->first();
        $facts = $request === null ? null : $this->tasks->facts([$event->itemId])[$event->itemId] ?? null;
        if ($request === null || $facts === null) {
            return;
        }
        $actor = $event->actorId === null ? null : User::query()->find($event->actorId);
        if ($event->trigger === 'work.commented') {
            $this->history->add($request, 'note', $actor);

            return;
        }
        $this->taken($request, $facts['assignee_id'], $actor);
        if ($event->trigger === 'work.moved') {
            $this->moved($request, $facts['status_name'], $this->desk->publicOf($facts['workflow_id'], $facts['status'], $facts['category']), $actor);
        }
    }

    /** The task was deleted: the conversation stays and waits for a new place. When the task comes back, so does the tie. */
    public function onGone(TaskGone $event): void
    {
        $request = ServiceRequest::query()->where('issue_id', $event->id)->where('task_gone', $event->back)->first();
        if ($request !== null) {
            $request->update(['task_gone' => ! $event->back]);
            $this->history->add($request, $event->back ? 'task_back' : 'task_gone', auth()->user() instanceof User ? auth()->user() : null);
        }
    }

    private function taken(ServiceRequest $request, ?string $assignee, ?User $actor): void
    {
        $last = ServiceEvent::query()->where('service_request_id', $request->id)->where('kind', 'taken')->orderByDesc('happened_at')->orderByDesc('id')->first()?->data['who'] ?? null;
        if ($last !== $assignee) {
            // An id, never the name: it is read when it is shown.
            $this->history->add($request, 'taken', $actor, ['who' => $assignee]);
        }
    }

    private function moved(ServiceRequest $request, string $status, string $public, ?User $actor): void
    {
        $solved = false;
        DB::transaction(function () use ($request, $status, $public, $actor, &$solved): void {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            $solved = $public === 'solved' && $locked->public_status !== 'solved';
            $this->history->add($locked, 'status', $actor, ['status' => $status]);
            if ($public !== $locked->public_status) {
                $locked->update(['public_status' => $public, 'solved_at' => $public === 'solved' ? now() : null]);
                $this->history->add($locked, 'public_status', $actor, ['to' => $public]);
            }
        });
        if ($solved) {
            $this->notices->solved($request->refresh());
        }
    }

    /** @param list<UploadedFile> $files */
    private function write(ServiceRequest $request, string $side, User $author, ?string $body, array $files, ?string $key): ServiceMessage
    {
        $message = ServiceMessage::query()->create(['service_request_id' => $request->id, 'side' => $side, 'author_id' => $author->id, 'body' => $body, 'sent_key' => $key, 'written_at' => now()]);
        $this->files->keep($message, $files, $author);

        return $message;
    }

    /** @phpstan-impure somebody may have sent it a moment later */
    private function sent(?string $key): ?ServiceRequest
    {
        $found = $key === null ? null : ServiceRequest::query()->where('sent_key', $key)->first();

        return $found;
    }

    private static function key(?string $sent, User $by): ?string
    {
        return $sent === null ? null : sha1("{$by->id}|{$sent}");
    }
}
