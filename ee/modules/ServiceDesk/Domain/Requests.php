<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Automation\Happened;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\Work\Contracts\TaskGone;
use Modules\Work\Contracts\Tasks;

/**
 * Requests of customers and what is written in them (ADR-0012). Whoever calls this has checked who may.
 *
 * @phpstan-type Given array{company_id: string, contact_id: string|null, type: RequestType|null, subject: string, body: string|null, answers: list<array{label: string, value: string, field_id: string|null, raw: mixed}>, files: list<UploadedFile>, sent_key: string|null, follows_id: string|null}
 */
final readonly class Requests
{
    /** Steps of a task that show in the history of the request. */
    private const array STEPS = ['work.moved', 'work.changed', 'work.commented'];

    public function __construct(private Desk $desk, private Placing $placing, private Tasks $tasks, private History $history, private MessageFiles $files, private Notices $notices, private AuditLog $audit, private ContactDirectory $contacts, private Clocks $clocks, private Steps $steps, private Limits $limits, private Handover $handover, private RequestHooks $hooks, private RequestEvents $events) {}

    /**
     * A request a contact wrote in the portal or by mail. By mail nobody signed in: the requester is who the address
     * belongs to, if there is an account, and not who did it.
     *
     * @param  Given  $given
     */
    public function arrive(array $given, ?User $requester, ?MailOrigin $mail = null): ServiceRequest
    {
        // The key of a form belongs to who sent it: nobody reaches the request of somebody else with it.
        $key = $mail?->key() ?? self::key($given['sent_key'], $requester);
        $actor = $mail === null ? $requester : $mail->by;
        $channel = $mail === null ? 'portal' : 'mail';
        // Counted under the lock of the account, so that two at once are two.
        $count = fn () => $mail !== null || $requester === null ? null : $this->limits->request($requester);
        try {
            // What follows a request only the requester may see is as private: it can come from its mails, which name no kind.
            $private = ($given['type']->only_requester ?? false) || ($given['follows_id'] !== null && ServiceRequest::query()->whereKey($given['follows_id'])->where('only_requester', true)->exists());
            $request = $this->sent($key) ?? $this->files->saving($mail->keeper ?? $requester ?? throw new LogicException('Somebody asks.'), function () use ($given, $requester, $key, $mail, $actor, $channel, $count, $private): ServiceRequest {
                $count();
                $request = ServiceRequest::query()->create([
                    'number' => $this->desk->nextNumber(), 'company_id' => $given['company_id'], 'contact_id' => $given['contact_id'], 'requester_id' => $requester?->id,
                    'requester_name' => $requester === null ? $mail->name : null, 'requester_email' => $mail?->email, 'mailbox_id' => $mail?->mail->mailbox_id,
                    'request_type_id' => $given['type']?->id, 'only_requester' => $private, 'subject' => $given['subject'], 'answers' => $given['answers'] === [] ? null : $given['answers'],
                    'channel' => $channel, 'public_status' => 'received', 'arrived_at' => $mail->mail->arrived_at ?? now(), 'sent_key' => $key, 'follows_id' => $given['follows_id'],
                ]);
                $message = $given['body'] === null && $given['files'] === [] && $mail?->isEmpty() !== false ? null : $this->write($request, 'customer', $requester, $given['body'], $given['files'], null, $mail);
                $mail?->done($request, 'request', $message);
                $this->history->add($request, 'arrived', $actor, ['channel' => $channel]);
                $this->audit->record('servicedesk.request_arrived', $request, ['channel' => $channel], $actor);

                return $request;
            });
        } catch (UniqueConstraintViolationException $e) {
            // Sent twice at the same moment.
            return $this->sent($key) ?? throw $e;
        }
        if ($request->wasRecentlyCreated) {
            $this->put($request);
            $mail?->receipt === false || $this->notices->received($request);
        }

        return $request;
    }

    /**
     * A request staff enter for a customer after a call or a talk (S-1972). It counts from the time of the call and
     * reads in the portal as if the contact had written it. A program does the same through the API (S-1991).
     *
     * @param  array{company_id: string, contact_id: string|null, requester_name: string|null, type: RequestType|null, subject: string, body: string, channel: string, called_at: CarbonInterface, receipt: bool, sent_key: string|null, answers?: list<array{label: string, value: string, field_id: string|null, raw: mixed}>, files?: list<UploadedFile>}  $given
     *
     * @throws ValidationException
     */
    public function enter(array $given, User $actor): ServiceRequest
    {
        $by = $given['contact_id'] === null ? ['contact_id' => null, 'requester_id' => null, 'requester_name' => $given['requester_name']] : $this->asker($given['company_id'], $given['contact_id']);
        $key = self::key($given['sent_key'], $actor);
        try {
            $request = $this->sent($key) ?? $this->files->saving($actor, function () use ($given, $by, $actor, $key): ServiceRequest {
                $request = ServiceRequest::query()->create([
                    ...$by, 'number' => $this->desk->nextNumber(), 'company_id' => $given['company_id'], 'entered_by' => $actor->id,
                    'request_type_id' => $given['type']?->id, 'only_requester' => $given['type']->only_requester ?? false, 'subject' => $given['subject'], 'answers' => ($given['answers'] ?? []) === [] ? null : $given['answers'],
                    'channel' => $given['channel'], 'public_status' => 'received', 'arrived_at' => $given['called_at'], 'sent_key' => $key,
                ]);
                $message = ServiceMessage::query()->create(['service_request_id' => $request->id, 'side' => 'customer', 'author_id' => $by['requester_id'], 'author_name' => $by['requester_name'], 'body' => $given['body'], 'written_at' => $given['called_at']]);
                $this->files->keep($message, $given['files'] ?? [], $actor);
                $this->history->add($request, 'arrived', $actor, ['channel' => $given['channel']]);
                $this->audit->record('servicedesk.request_arrived', $request, ['channel' => $given['channel']], $actor);

                return $request;
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->sent($key) ?? throw $e;
        }
        if ($request->wasRecentlyCreated) {
            $this->put($request);
            if ($given['receipt']) {
                $this->notices->received($request);
            }
        }

        return $request;
    }

    /**
     * The contact of a caller nobody knew becomes known later (S-1972). What was written stays under the name of then.
     * A request that came by mail belongs to the account of the contact only when it came from its address.
     */
    public function setContact(ServiceRequest $request, string $contactId, User $actor): void
    {
        $by = $this->asker($request->company_id, $contactId);
        DB::transaction(function () use ($request, $by, $actor): void {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->contact_id !== null) {
                throw ValidationException::withMessages(['contact_id' => __('servicedesk:errors.has_contact')]);
            }
            $own = $locked->requester_email === null || mb_strtolower($locked->requester_email) === mb_strtolower((string) User::query()->find($by['requester_id'])?->email);
            $locked->update($own ? $by : ['contact_id' => $by['contact_id']]);
            $this->history->add($locked, 'contact_changed', $actor);
            $this->audit->record('servicedesk.contact_changed', $locked, ['contact_id' => $by['contact_id']], $actor);
        });
    }

    /** @param list<UploadedFile> $files */
    public function answer(ServiceRequest $request, ?User $customer, ?string $body, array $files, ?string $sentKey, ?MailOrigin $mail = null): void
    {
        $key = $mail?->key() ?? self::key($sentKey, $customer);
        $actor = $mail === null ? $customer : $mail->by;
        $again = $key !== null && ServiceMessage::query()->where('sent_key', $key)->exists();
        if ($again) {
            return;
        }
        [$waited, $opened] = [false, false];
        try {
            $this->files->saving($mail->keeper ?? $customer ?? throw new LogicException('Somebody answers.'), function () use ($request, $customer, $body, $files, $key, $mail, $actor, &$waited, &$opened): void {
                $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
                $message = $this->write($locked, 'customer', $customer, $body, $files, $key, $mail);
                $mail?->done($locked, 'message', $message);
                $this->history->add($locked, 'answered', $actor);
                $waited = $locked->public_status === 'waiting';
                if ($waited) {
                    $locked->update(['public_status' => 'in_work']);
                    $this->history->add($locked, 'public_status', $actor, ['to' => 'in_work']);
                }
                // A rule closed it because nobody answered, and now somebody does (S-2003).
                $opened = $locked->rule_closed_at !== null && $this->canOpen($locked);
                if ($opened) {
                    $locked->update(['public_status' => 'received', 'solved_at' => null, 'rule_closed_at' => null]);
                    $this->history->add($locked, 'public_status', $actor, ['to' => 'received']);
                }
                $this->clocks->follow($locked);
                $this->audit->record('servicedesk.message_arrived', $locked, $mail === null ? [] : ['channel' => 'mail'], $actor);
            });
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $opened && $this->steps->take($request->refresh(), false);
        $this->handover->pass($request->refresh(), $actor);
        $waited && $this->events->waits($request->refresh(), now());
        $this->notices->answered($request->refresh(), $customer->name ?? $mail->name ?? '');
    }

    /**
     * The customer says that it is solved (S-1996): it closes. Where the workflow asks staff for something first, it
     * waits for them, and its time stands still.
     */
    public function solvedBy(ServiceRequest $request, User $customer): void
    {
        $first = DB::transaction(function () use ($request, $customer): bool {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            if ($locked->public_status === 'solved' || $locked->said_solved_at !== null) {
                return false;
            }
            $locked->update(['said_solved_at' => now()]);
            $this->history->add($locked, 'said_solved', $customer);
            $this->audit->record('servicedesk.said_solved', $locked, [], $customer);
            // Nothing to close: no task yet, a deleted one, or one that no step leads back from.
            if ($this->steps->reads($locked) !== false) {
                $locked->update(['public_status' => 'solved', 'solved_at' => now(), 'said_solved_at' => null]);
                $this->history->add($locked, 'public_status', $customer, ['to' => 'solved']);
            }
            $this->clocks->follow($locked);

            return true;
        }, 3);
        if ($first) {
            $this->steps->take($request->refresh(), true);
            $this->events->waits($request->refresh(), now());
            $this->notices->said($request->refresh(), 'said_solved', $customer);
        }
    }

    /**
     * It is not solved after all: it is open again with the same assignee, and its time goes on where it stood.
     *
     * @throws ValidationException when it was closed too long ago
     */
    public function again(ServiceRequest $request, User $customer, string $body, ?string $sentKey): void
    {
        $key = self::key($sentKey, $customer);
        if ($key !== null && ServiceMessage::query()->where('sent_key', $key)->exists()) {
            return;
        }
        try {
            $this->files->saving($customer, function () use ($request, $customer, $body, $key): void {
                $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
                if (! $this->canOpen($locked)) {
                    throw ValidationException::withMessages(['body' => __('servicedesk:portal.too_late')]);
                }
                $closed = $locked->public_status === 'solved';
                $this->write($locked, 'customer', $customer, $body, [], $key);
                $locked->update(['said_solved_at' => null, 'rule_closed_at' => null, ...($closed ? ['public_status' => 'received', 'solved_at' => null] : [])]);
                $this->history->add($locked, 'said_again', $customer);
                if ($closed) {
                    $this->history->add($locked, 'public_status', $customer, ['to' => 'received']);
                }
                $this->audit->record('servicedesk.said_again', $locked, [], $customer);
                $this->clocks->follow($locked);
            });
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $this->steps->take($request->refresh(), false);
        $this->handover->pass($request->refresh(), $customer);
        $this->notices->said($request->refresh(), 'said_again', $customer);
    }

    /** Whether the customer can say "not solved": for some days after it closed, and while it waits to be closed. */
    public function canOpen(ServiceRequest $request): bool
    {
        return $request->said_solved_at !== null || ($request->public_status === 'solved' && $request->solved_at !== null && $request->solved_at->addDays($this->desk->settings()->reopen_days)->isFuture());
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
            $this->hooks->replied($locked, $message, $actor);
            // A closed request is open again only with its task.
            if ($wait && ! in_array($locked->public_status, ['waiting', 'solved'], true)) {
                $locked->update(['public_status' => 'waiting']);
                $this->history->add($locked, 'public_status', $actor, ['to' => 'waiting']);
            }
            $this->clocks->follow($locked);
            $this->audit->record('servicedesk.message_sent', $locked, ['wait' => $wait], $actor);

            return $message;
        });
        $this->notices->replied($request->refresh(), $message);
        $this->events->waits($request, $message->written_at);

        return $message;
    }

    /**
     * What a rule writes to a customer who has not answered (S-2003), and the closing after it. It stands under the
     * name of the rule; who the rule runs as is kept with it.
     *
     * @throws ValidationException when it does not wait for the customer, was written to within a day, or closes
     *                             without a message before that has left
     */
    public function byRule(ServiceRequest $request, User $as, string $text, string $rule, bool $close): void
    {
        $refuse = fn (string $why) => throw ValidationException::withMessages(['do' => __("servicedesk:auto.error.{$why}")]);
        $message = DB::transaction(function () use ($request, $as, $text, $rule, $close, $refuse): ServiceMessage {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            $locked->public_status === 'waiting' || $refuse('not_waiting');
            $last = ServiceMessage::query()->where('service_request_id', $locked->id)->orderByDesc('written_at')->orderByDesc('id')->first();
            $told = $last?->rule !== null ? $last : null;
            // An hour less than a day: a reminder can leave some seconds late, and the next day of service begins at the same time.
            $told?->written_at->addHours(23)->isFuture() !== true || $refuse('twice');
            if ($close) {
                $this->desk->settings()->rules_close || $refuse('off');
                $told !== null && $this->notices->reached($locked, $told) || $refuse('not_told');
            }
            $message = $this->write($locked, 'staff', $as, $text, [], null, null, $rule);
            $this->history->add($locked, $close ? 'rule_closed' : 'rule_reminded', null, ['rule' => $rule]);
            $this->hooks->replied($locked, $message, $as);
            if ($close) {
                $locked->update(['public_status' => 'solved', 'solved_at' => now(), 'rule_closed_at' => now()]);
                $this->history->add($locked, 'public_status', null, ['to' => 'solved']);
                $this->steps->take($locked, true);
                $this->steps->reads($locked) !== false || $refuse('workflow');
            }
            $this->clocks->follow($locked);
            $this->audit->record($close ? 'servicedesk.closed_by_rule' : 'servicedesk.message_sent', $locked, ['rule' => $rule], $as);

            return $message;
        }, 3);
        $this->notices->replied($request->refresh(), $message);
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
            $this->hooks->forget($locked);
            $locked->update(['body' => null, 'quoted' => null, 'held_back' => null, 'removed_at' => now(), 'removed_by' => $actor->id]);
            $request = ServiceRequest::query()->findOrFail($locked->service_request_id);
            Sorting::forget($request->id);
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
        // Given to somebody who is away: the deputy gets it (S-1914).
        $this->taken($request, $facts['assignee_id'], $actor) && $this->handover->pass($request, $actor);
        $fields = is_array($event->facts['field'] ?? null) ? $event->facts['field'] : [];
        // Another type can bring another workflow, and with it another status.
        if ($event->trigger === 'work.moved' || array_intersect(['status', 'issue_type_id'], $fields) !== []) {
            $this->moved($request, $facts['status_name'], $this->desk->publicOf($facts['workflow_id'], $facts['status'], $facts['category']), $this->desk->pauses($facts['workflow_id'], $facts['status']), $actor);
        }
        if ($event->trigger === 'work.changed') {
            in_array('work_package_id', $fields, true) ? $this->clocks->changed($request) : $this->clocks->follow($request);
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

    /** A new request goes to its project, and its time starts. The project comes first: its contract says how much there is. */
    private function put(ServiceRequest $request): void
    {
        try {
            $this->placing->auto($request);
        } finally {
            $request->unplaced() && $this->clocks->start($request);
        }
    }

    /** @return bool whether somebody else has it now */
    private function taken(ServiceRequest $request, ?string $assignee, ?User $actor): bool
    {
        $last = ServiceEvent::query()->where('service_request_id', $request->id)->where('kind', 'taken')->orderByDesc('happened_at')->orderByDesc('id')->first()?->data['who'] ?? null;
        if ($last !== $assignee) {
            // An id, never the name: it is read when it is shown.
            $this->history->add($request, 'taken', $actor, ['who' => $assignee]);
        }

        return $last !== $assignee;
    }

    private function moved(ServiceRequest $request, string $status, string $public, bool $pauses, ?User $actor): void
    {
        [$solved, $said, $changed] = [false, false, false];
        DB::transaction(function () use ($request, $status, $public, $pauses, $actor, &$solved, &$said, &$changed): void {
            $locked = ServiceRequest::query()->lockForUpdate()->findOrFail($request->id);
            $solved = $public === 'solved' && $locked->public_status !== 'solved';
            $this->history->add($locked, 'status', $actor, ['status' => $status, 'pauses' => $pauses]);
            $changed = $public !== $locked->public_status;
            if ($changed) {
                $locked->update(['public_status' => $public, 'solved_at' => $public === 'solved' ? now() : null, 'rule_closed_at' => null]);
                $this->history->add($locked, 'public_status', $actor, ['to' => $public]);
            }
            // Closed by what the customer said: they know. Somebody has seen to it in any case.
            $said = $actor?->user_type === UserType::Service;
            $locked->update(['said_solved_at' => null]);
            $this->clocks->follow($locked);
        });
        // Who said so knows.
        if ($solved && ! $said) {
            $this->notices->solved($request->refresh());
        }
        $changed && $this->events->waits($request->refresh(), now());
    }

    /**
     * Who asked: the account of the contact when there is one, else the name.
     *
     * @return array{contact_id: string, requester_id: string|null, requester_name: string|null}
     *
     * @throws ValidationException when it is no contact of this customer
     */
    private function asker(string $companyId, string $contactId): array
    {
        $contact = $this->contacts->find($contactId);
        if (($contact['company_id'] ?? null) !== $companyId) {
            throw ValidationException::withMessages(['contact_id' => __('servicedesk:errors.contact_of')]);
        }
        $account = PortalAccount::query()->where('company_id', $companyId)->where('contact_id', $contactId)->whereNull('closed_at')->whereNotNull('confirmed_at')->value('user_id');

        return ['contact_id' => $contactId, 'requester_id' => is_string($account) ? $account : null, 'requester_name' => is_string($account) ? null : $contact['name']];
    }

    /** @param list<UploadedFile> $files */
    private function write(ServiceRequest $request, string $side, ?User $author, ?string $body, array $files, ?string $key, ?MailOrigin $mail = null, ?string $rule = null): ServiceMessage
    {
        $side !== 'customer' || $author === null || $mail !== null || $this->limits->message($author);
        $message = ServiceMessage::query()->create(['service_request_id' => $request->id, 'side' => $side, 'author_id' => $author?->id, 'body' => $body, 'sent_key' => $key, 'written_at' => now(), 'rule' => $rule, ...$mail?->message() ?? []]);
        $author === null || $this->files->keep($message, $files, $author);

        return $message;
    }

    /** @phpstan-impure somebody may have sent it a moment later */
    private function sent(?string $key): ?ServiceRequest
    {
        $found = $key === null ? null : ServiceRequest::query()->where('sent_key', $key)->first();

        return $found;
    }

    private static function key(?string $sent, ?User $by): ?string
    {
        return $sent === null ? null : sha1("{$by?->id}|{$sent}");
    }
}
