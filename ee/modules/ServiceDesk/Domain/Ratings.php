<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Models\User;
use App\Samples\Samples;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Asks contacts how satisfied they are, and keeps what they answer (S-1906). */
final readonly class Ratings
{
    /** The kind of its mail, and of the wish not to be asked again. */
    public const string KIND = MailStops::RATING;

    /** Hours after the closing: until then the customer may still say that it is not solved. */
    private const int AFTER_HOURS = 24;

    /** A person is asked once in so many days, whatever is closed. */
    private const int REST_DAYS = 30;

    /** Closed longer ago, nobody remembers: the program was off for a while. */
    private const int LATE_DAYS = 7;

    private const int AT_ONCE = 200;

    /** How often one answer is changed in an hour at most: staff hear of each. */
    private const int CHANGES = 10;

    public function __construct(private Desk $desk, private DeskOpen $open, private PortalAccounts $accounts, private Notices $notices, private History $history, private AuditLog $audit, private TenantContext $tenant) {}

    /** Asks about what was closed a day ago. */
    public function scan(): void
    {
        $settings = $this->desk->settings();
        if ($settings->ratings_since === null || ! $this->open->writes()) {
            return;
        }
        // Who was silent until a rule closed it has nothing to rate.
        $due = ServiceRequest::query()->where('public_status', 'solved')->whereNull('rule_closed_at')->where('solved_at', '<=', now()->subHours(self::AFTER_HOURS))
            ->where('solved_at', '>=', now()->subDays(self::LATE_DAYS)->max($settings->ratings_since))
            ->when($settings->rating_kinds !== null, fn (Builder $q) => $q->whereIn('request_type_id', $settings->rating_kinds ?? []))
            ->whereNotExists(ServiceRating::query()->whereColumn('service_ratings.service_request_id', 'service_requests.id')->whereColumn('service_ratings.closed_at', 'service_requests.solved_at')->toBase())
            ->orderBy('solved_at')->orderBy('id')->limit(self::AT_ONCE)->get();
        $samples = Samples::among('service_requests', array_values($due->map(fn (ServiceRequest $r): string => $r->id)->all()));
        foreach ($due->whereNotIn('id', $samples) as $request) {
            try {
                $this->ask($request);
            } catch (UniqueConstraintViolationException) {
                // Another run was faster.
            }
        }
    }

    private function ask(ServiceRequest $request): void
    {
        [$address, , $account] = $this->accounts->recipient($request);
        $email = mb_strtolower((string) $address);
        $reason = match (true) {
            $email === '' => 'nobody',
            // Who takes no mails at all, but has an account, is asked in the portal.
            MailStops::declined($email, self::KIND) || (! $account && MailStops::stopped($email, $request->id, self::KIND)) => 'unwanted',
            $this->askedLately($email, $request->contact_id) => 'recent',
            default => null,
        };
        $rating = ServiceRating::query()->create([
            'service_request_id' => $request->id, 'closed_at' => $request->solved_at, 'reason' => $reason, 'asked_at' => $reason === null ? now() : null,
            ...($reason === null ? ['contact_id' => $request->contact_id, 'user_id' => $this->accounts->reader($request)?->id, 'email' => $email] : []),
        ]);
        if ($reason === null) {
            $rating->update(['service_mail_id' => $this->notices->rate($request)?->id]);
        }
    }

    private function askedLately(string $email, ?string $contactId): bool
    {
        // By the calendar of the company: asked on 3 March, again from 2 April on.
        return self::arrived()->where('asked_at', '>=', now($this->tenant->current()->timezone)->startOfDay()->subDays(self::REST_DAYS - 1)->utc())
            ->where(fn (Builder $q) => $q->where('email', $email)->when($contactId !== null, fn (Builder $c) => $c->orWhere('contact_id', $contactId)))->exists();
    }

    /** @return Builder<ServiceRating> questions that reached somebody: a mail that did not arrive asked nobody, unless the question stood in the portal */
    public static function arrived(): Builder
    {
        return ServiceRating::query()->whereNotNull('asked_at')
            ->where(fn (Builder $q) => $q->whereNotNull('user_id')->orWhereNotNull('score')->orWhereNull('service_mail_id')->orWhereNotIn('service_mail_id', ServiceMail::query()->where('kind', self::KIND)->whereIn('status', ['failed', 'bounced'])->select('id')));
    }

    /** The address of the page for one question. It cannot be guessed and stands in no table. */
    public static function key(ServiceRating $rating): string
    {
        return substr(hash_hmac('sha256', "service-rating|{$rating->id}|{$rating->email}", config()->string('app.key')), 0, 40);
    }

    /**
     * The question a link belongs to, as long as the person who was asked still gets mails about the request.
     *
     * @return array{0: ServiceRating, 1: ServiceRequest, 2: string|null} with the language of the person
     */
    public function find(string $id, string $key): array
    {
        $rating = ServiceRating::query()->whereNotNull('asked_at')->find($id);
        abort_if($rating === null || $rating->email === '' || ! hash_equals(self::key($rating), $key), 404);
        $request = ServiceRequest::query()->findOrFail($rating->service_request_id);
        [$address, $locale] = $this->accounts->recipient($request);
        abort_if(mb_strtolower((string) $address) !== $rating->email, 404);

        return [$rating, $request, $locale];
    }

    /** The last question this account was asked about a request, while it can be answered. */
    public function mine(ServiceRequest $request, User $person): ?ServiceRating
    {
        $rating = ServiceRating::query()->where('service_request_id', $request->id)->where('user_id', $person->id)->whereNotNull('asked_at')->orderByDesc('closed_at')->first();

        return $rating?->open() === true ? $rating : null;
    }

    /**
     * What staff read at the request.
     *
     * @return list<array{state: string, closed_at: string, score: int|null, comment: string|null, answered_at: string|null}>
     */
    public function of(ServiceRequest $request): array
    {
        $ratings = ServiceRating::query()->where('service_request_id', $request->id)->orderByDesc('closed_at')->get();
        $lost = ServiceMail::query()->whereIn('id', $ratings->pluck('service_mail_id')->filter())->whereIn('status', ['failed', 'bounced'])->pluck('id')->all();

        return array_values($ratings->map(fn (ServiceRating $r): array => [
            'state' => $r->reason ?? ($r->score !== null ? 'answered' : (in_array($r->service_mail_id, $lost, true) && $r->user_id === null ? 'lost' : 'asked')),
            'closed_at' => $r->closed_at->toIso8601String(), 'score' => $r->score, 'comment' => $r->comment, 'answered_at' => $r->answered_at?->toIso8601String(),
        ])->all());
    }

    /**
     * @param  User|null  $by  null through the link of the mail: nobody signed in
     *
     * @throws ValidationException when the days are over, or it was changed too often
     */
    public function answer(ServiceRating $rating, int $score, ?string $comment, ?User $by): void
    {
        $request = DB::transaction(function () use ($rating, $score, $comment, $by): ?ServiceRequest {
            $locked = ServiceRating::query()->lockForUpdate()->findOrFail($rating->id);
            if (! $locked->open()) {
                throw ValidationException::withMessages(['score' => __('servicedesk:portal.rating.over')]);
            }
            $changed = $locked->score !== $score || $locked->comment !== $comment;
            if ($changed && ! RateLimiter::attempt("service-rating:{$locked->id}", self::CHANGES, fn (): bool => true, 3600)) {
                throw ValidationException::withMessages(['score' => __('servicedesk:portal.rating.many')]);
            }
            $locked->update(['score' => $score, 'comment' => $comment, 'answered_at' => now()]);
            $request = ServiceRequest::query()->findOrFail($locked->service_request_id);
            if ($changed) {
                $this->history->add($request, 'rated', $by, ['score' => $score]);
                $this->audit->record('servicedesk.rated', $request, ['score' => $score], $by);
            }

            return $changed ? $request : null;
        }, 3);
        $request === null || $this->notices->rated($request, $score);
    }
}
