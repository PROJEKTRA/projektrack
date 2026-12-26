<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Signoff\Domain;

use App\Authorization\Permissions;
use App\I18n\Formats;
use App\I18n\RegionalFormat;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use App\Models\SharedLink;
use App\Models\User;
use App\SharedLinks\SharedLinkRecipients;
use App\SharedLinks\SharedLinks;
use App\SharedLinks\SharedLinkTarget;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Modules\ServiceReports\Contracts\ReportDocuments;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a customer sees and does through the link of a request. Guests get no
 * texts of modules, so the page receives its words in the language of the report.
 */
final class SignoffLink implements SharedLinkRecipients, SharedLinkTarget
{
    public const string TYPE = 'report_signoff';

    public const array ACTIONS = ['view', 'pdf', 'approve', 'comment'];

    /** Answers per link and hour: each one notifies a user. */
    private const int ANSWERS = 20;

    public function __construct(
        private readonly Signoffs $signoffs,
        private readonly ReportDocuments $reports,
        private readonly Permissions $permissions,
        private readonly Strings $strings,
        private readonly TenantContext $tenant,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function module(): string
    {
        return 'signoff';
    }

    public function actions(): array
    {
        return ['view' => false, 'pdf' => false, 'approve' => true, 'comment' => true];
    }

    public function find(string $id): ?Model
    {
        return SignoffRequest::query()->where('status', '!=', 'withdrawn')->find($id);
    }

    public function recipients(array $linkIds): array
    {
        /** @var array<string, string> $recipients */
        $recipients = SignoffDelivery::query()->whereIn('shared_link_id', $linkIds)->pluck('recipient', 'shared_link_id')->all();

        return $recipients;
    }

    public function canShare(User $user, Model $object): bool
    {
        $report = $object instanceof SignoffRequest ? $this->reports->find($object->report_id) : null;

        // Every right in every project of the report: one for a customer holds several (S-1827).
        return $report !== null && $report['project_ids'] !== [] && array_all($report['project_ids'], fn (string $id): bool => $this->permissions->allows($user, Signoffs::PERMISSION, $id)
            && $this->permissions->allows($user, 'service_reports.view', $id)
            && (! $report['with_amounts'] || $this->permissions->allows($user, 'service_reports.view_amounts', $id)));
    }

    public function respond(SharedLink $link, Model $object, string $action, Request $request): Response
    {
        abort_unless($object instanceof SignoffRequest, 404);
        $here = SharedLinks::here($request);
        if ($action === 'view') {
            return Inertia::render('Signoff::Shared', $this->props($object, $here))->toResponse($request);
        }
        if ($action === 'pdf') {
            $file = $this->reports->pdf($object->report_id);

            return response($file['bytes'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$file['name']}\""]);
        }
        $back = substr($here, 0, (int) strrpos($here, '/'));
        $approve = $action === 'approve';
        try {
            // Whoever is signed in works for the company; the approval is for the customer.
            if ($approve && $request->user() !== null) {
                throw ValidationException::withMessages(['request' => __('signoff:errors.signed_in')]);
            }
            /** @var array{name: string, comment?: string|null} $data */
            $data = Validator::make($request->all(), ['name' => ['required', 'string', 'max:191'], 'comment' => [$approve ? 'nullable' : 'required', 'string', 'max:2000']])->validate();
            abort_if(RateLimiter::tooManyAttempts("signoff:{$link->id}", self::ANSWERS), 429);
            RateLimiter::hit("signoff:{$link->id}", 3600);
            $this->signoffs->answer($object, $approve, $data['name'], $data['comment'] ?? null, $link, $request->ip(), $request->userAgent());
        } catch (ValidationException $e) {
            return redirect()->to($back)->withErrors($e->errors());
        }

        return redirect()->to($back);
    }

    /** @return array<string, mixed> */
    private function props(SignoffRequest $request, string $here): array
    {
        $report = $this->reports->find($request->report_id);
        abort_if($report === null, 404);
        $locale = app(TenantLanguages::class)->official($report['locale']);
        $t = function (string $key, array $args = []) use ($locale): string {
            /** @var array<string, mixed> $args */
            return $this->strings->get("signoff:shared.{$key}", $args, $locale);
        };
        $name = Formats::defaultFor($locale);
        $format = new RegionalFormat($name, $this->tenant->current()->timezone, Formats::datePattern($name));
        $events = $request->events()->get();
        $approval = $events->firstWhere('kind', 'approved');
        $words = [];
        foreach (['download', 'your_name', 'comment', 'approve', 'send_comment', 'binding', 'comments', 'logged'] as $word) {
            $words[$word] = $t($word);
        }

        return [
            ...$this->reports->page($request->report_id),
            'locale' => $locale, 'dir' => $this->strings->direction($report['locale']), 'here' => $here, 'words' => $words,
            'open' => $request->status === 'open' && $report['current'],
            'state' => match (true) {
                $approval !== null => $t('approved', ['date' => $format->dateTime($approval->occurred_at), 'name' => $approval->name]),
                ! $report['current'] => $t('replaced'),
                default => '',
            },
            'comments' => array_values($events->whereNotNull('comment')->map(fn (SignoffEvent $e): array => ['name' => $e->name, 'at' => $format->dateTime($e->occurred_at), 'comment' => $e->comment])->all()),
        ];
    }
}
