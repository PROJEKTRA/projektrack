<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Dashboard\Dashboard;
use App\I18n\TenantLanguages;
use App\Models\User;
use App\Samples\Samples;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\SampleCustomer;

/**
 * The first day of a service desk (S-1988): five steps, and a sample to look at. The sample is written directly: no
 * mail, no notice, no clock and no rule comes of it, and in lists of the company's own records it does not count.
 */
final readonly class DeskStart
{
    public const string PAGE = 'servicedesk';

    /** The steps, and the right each of their pages asks for. */
    public const array STEPS = ['project' => 'crm.view', 'kinds' => RequestTypes::PERMISSION, 'mailbox' => 'servicedesk.mailboxes.manage', 'targets' => 'servicedesk.sla.manage', 'contact' => 'servicedesk.portal.invite'];

    /** What the sample makes, somebody could make by hand: nobody gets more by it. */
    private const array SAMPLE = ['servicedesk.portal.manage', RequestTypes::PERMISSION, 'crm.manage'];

    /** Ending of servicedesk:sample.kind, sign and priority. */
    private const array KINDS = [['problem', 'triangle_alert', 'high'], ['question', 'circle_help', 'normal'], ['order', 'shopping_cart', 'normal']];

    /** Ending of servicedesk:sample, kind, status, hours since it arrived, and whether staff have answered. */
    private const array REQUESTS = [['printer', 0, 'received', 2, false], ['away', 1, 'received', 5, false], ['keyboard', 2, 'waiting', 26, true], ['wifi', 0, 'solved', 75, true]];

    public function __construct(private Dashboard $dashboard, private Samples $samples, private SampleCustomer $customers, private RequestTypes $types, private Desk $desk, private MessageFiles $files, private TenantLanguages $languages, private AuditLog $audit) {}

    /** @return array{steps: list<array{key: string, href: string, done: bool, skipped: bool}>, sample: 'offered'|'there'|'no'}|null for who may not set up the service desk */
    public function for(User $user): ?array
    {
        if (! $user->can('servicedesk.portal.manage')) {
            return null;
        }
        $steps = [];
        foreach ($this->dashboard->steps(self::PAGE) as $step) {
            $key = substr($step['label'], strlen('servicedesk:start.'));
            if ($user->can(self::STEPS[$key])) {
                $steps[] = ['key' => $key, 'href' => $step['href'], 'done' => $step['done'], 'skipped' => $step['skipped']];
            }
        }
        $may = array_all(self::SAMPLE, fn (string $right): bool => $user->can($right));

        return ['steps' => $steps, 'sample' => match (true) {
            ! $may => 'no',
            $this->samples->given('service_requests', self::PAGE) !== [] => 'there',
            default => 'offered',
        }];
    }

    public function skip(string $step, bool $skipped, User $actor): void
    {
        abort_unless(isset(self::STEPS[$step]), 404);
        abort_unless($actor->can(self::STEPS[$step]), 403);
        $this->dashboard->skip("servicedesk:start.{$step}", $skipped, $actor, self::PAGE);
    }

    /** @throws ValidationException when it is there already */
    public function add(User $actor): void
    {
        $this->mayUseSample($actor);
        DB::transaction(function () use ($actor): void {
            $this->samples->lock();
            if ($this->samples->given('service_requests', self::PAGE) !== []) {
                throw ValidationException::withMessages(['sample' => __('servicedesk:start.sample_there')]);
            }
            $locale = $this->languages->official();
            foreach ($made = $this->customers->one($locale, $actor) as $table => $records) {
                $this->samples->keep($table, $records, self::PAGE);
            }
            $kinds = $this->kinds($actor);
            foreach ($kinds as $kind) {
                $this->samples->keep('request_types', [$kind->id => self::name($kind)], self::PAGE);
            }
            $requests = [];
            foreach (self::REQUESTS as [$key, $kind, $status, $hours, $answered]) {
                $arrived = now()->subHours($hours);
                $request = ServiceRequest::query()->create([
                    'number' => $this->desk->nextNumber(), 'company_id' => array_key_first($made['companies']), 'contact_id' => array_key_first($made['contacts']), 'requester_name' => __('servicedesk:sample.person', [], $locale),
                    'request_type_id' => $kinds[$kind]->id, 'subject' => __("servicedesk:sample.{$key}", [], $locale), 'channel' => 'portal', 'public_status' => $status, 'arrived_at' => $arrived, 'solved_at' => $status === 'solved' ? $arrived->addHours(3) : null,
                ]);
                $write = fn (string $side, ?User $author, string $text, int $minutes) => ServiceMessage::query()->create(['service_request_id' => $request->id, 'side' => $side, 'author_id' => $author?->id, 'author_name' => $author === null ? $request->requester_name : null, 'body' => __($text, [], $locale), 'written_at' => $arrived->addMinutes($minutes)]);
                $write('customer', null, "servicedesk:sample.{$key}_text", 0);
                if ($answered) {
                    $write('staff', $actor, "servicedesk:sample.{$key}_answer", 40);
                }
                ServiceEvent::query()->create(['service_request_id' => $request->id, 'kind' => 'arrived', 'actor_id' => null, 'data' => ['channel' => 'portal'], 'happened_at' => $arrived]);
                $requests[$request->id] = null;
            }
            $this->samples->keep('service_requests', $requests, self::PAGE);
            $this->audit->record('servicedesk.sample_added', null, ['requests' => count($requests)], $actor);
        }, 3);
    }

    /**
     * The requests go in any case. A kind that is offered or used, and the customer once something hangs on it or
     * somebody gave it another name, stay as the company's own.
     *
     * @return list<string> the names of what stays
     */
    public function remove(User $actor): array
    {
        $this->mayUseSample($actor);

        return DB::transaction(function () use ($actor): array {
            $this->samples->lock();
            $given = fn (string $table): array => $this->samples->given($table, self::PAGE);
            $kept = [];
            foreach (ServiceRequest::query()->whereIn('id', array_keys($given('service_requests')))->orderBy('id')->lockForUpdate()->get() as $request) {
                foreach ($request->messages()->get() as $message) {
                    $this->files->remove($message, $actor);
                }
                $request->delete();
            }
            foreach (RequestType::query()->whereIn('id', array_keys($names = $given('request_types')))->orderBy('id')->lockForUpdate()->get() as $kind) {
                if ($kind->active || self::name($kind) !== $names[$kind->id] || $this->samples->used(['request_types' => [$kind->id]])) {
                    $kept[] = $this->desk->text($kind->name);
                } else {
                    $kind->delete();
                }
            }
            $names = [...$given('companies'), ...$given('contacts')];
            $ids = ['companies' => array_keys($given('companies')), 'contacts' => array_keys($given('contacts'))];
            $now = $this->customers->names($ids);
            if ($now !== []) {
                // With another name, or with somebody real entered over the invented person, it is no sample any more.
                if (array_diff_assoc($now, $names) !== [] || $this->samples->used($ids)) {
                    $kept[] = array_values($now)[0];
                } else {
                    $this->customers->remove($ids, $actor);
                }
            }
            $this->samples->forget(self::PAGE);
            $this->audit->record('servicedesk.sample_removed', null, ['kept' => count($kept)], $actor);

            return $kept;
        }, 3);
    }

    private function mayUseSample(User $actor): void
    {
        abort_unless(array_all(self::SAMPLE, fn (string $right): bool => $actor->can($right)), 403);
    }

    /** @return list<RequestType> not offered: no customer finds them in the portal */
    private function kinds(User $actor): array
    {
        $texts = fn (string $key): array => array_combine($all = $this->languages->locales()->available(), array_map(fn (string $locale): string => __($key, [], $locale), $all));

        return array_map(fn (array $k): RequestType => $this->types->save(null, [
            'name' => $texts("servicedesk:sample.kind.{$k[0]}"), 'description' => $texts("servicedesk:sample.kind.{$k[0]}_text"), 'icon' => $k[1], 'issue_type_id' => null, 'priority' => $k[2],
            'questions' => [], 'only_requester' => false, 'active' => false,
        ], $actor), self::KINDS);
    }

    /** A name in any language that is changed makes the kind the company's own. */
    private static function name(RequestType $kind): string
    {
        $names = $kind->name;
        ksort($names);

        return mb_substr(implode(', ', $names), 0, 191);
    }
}
