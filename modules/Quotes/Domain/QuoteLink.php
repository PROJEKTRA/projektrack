<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Documents\Numbers;
use App\Files\FileStore;
use App\Models\SharedLink;
use App\Models\User;
use App\SharedLinks\SharedLinkRecipients;
use App\SharedLinks\SharedLinks;
use App\SharedLinks\SharedLinkTarget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a customer sees and does through the link of a quote (PRD-QUO-05).
 * Guests get no texts of modules, so the page receives its words from the
 * sealed quote.
 */
final class QuoteLink implements SharedLinkRecipients, SharedLinkTarget
{
    public const string TYPE = 'quote';

    /** Files per link and minute: each is rendered anew. */
    private const int PDFS = 10;

    /** Downloads of files per link and minute (S-1835). */
    private const int FILES = 30;

    public const array ACTIONS = ['view', 'pdf', 'file', 'accept', 'decline'];

    public function __construct(private readonly Quotes $quotes, private readonly QuotePdf $pdf, private readonly QuotePage $page, private readonly QuoteFiles $files, private readonly FileStore $store) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function module(): string
    {
        return 'quotes';
    }

    public function actions(): array
    {
        return ['view' => false, 'pdf' => false, 'file' => false, 'accept' => true, 'decline' => true];
    }

    public function find(string $id): ?Model
    {
        // A draft is nothing to look at from outside.
        return QuoteVersion::query()->where('status', '!=', 'draft')->find($id);
    }

    public function recipients(array $linkIds): array
    {
        /** @var array<string, string> $recipients */
        $recipients = QuoteDelivery::query()->whereIn('shared_link_id', $linkIds)->pluck('recipient', 'shared_link_id')->all();

        return $recipients;
    }

    public function canShare(User $user, Model $object): bool
    {
        return $user->can('quotes.send');
    }

    public function respond(SharedLink $link, Model $object, string $action, Request $request): Response
    {
        abort_unless($object instanceof QuoteVersion, 404);
        $here = SharedLinks::here($request);
        if ($action === 'view') {
            return Inertia::render('Quotes::Shared', $this->page->props($object, $here, self::positions($request)))->toResponse($request);
        }
        if ($action === 'pdf') {
            abort_if(RateLimiter::tooManyAttempts("quote-pdf:{$link->id}", self::PDFS), 429);
            RateLimiter::hit("quote-pdf:{$link->id}");

            return response($this->pdf->render($object->content()), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.Numbers::fileName($object->quote->number).'-v'.$object->version.'.pdf"']);
        }
        if ($action === 'file') {
            abort_if(RateLimiter::tooManyAttempts("quote-file:{$link->id}", self::FILES), 429);
            RateLimiter::hit("quote-file:{$link->id}");
            // By its number on this version, so the link opens nothing else.
            $one = $this->files->offered($object->content())[$request->integer('n')] ?? null;
            abort_if($one === null || $this->files->bytes($one['file']) === null, 404);

            return $this->store->download($one['file'], false, $one['name']);
        }
        $back = substr($here, 0, (int) strrpos($here, '/'));
        try {
            /** @var array{name: string, note?: string|null, positions?: list<int>} $data */
            $data = Validator::make($request->all(), [
                'name' => ['required', 'string', 'max:191'], 'note' => ['nullable', 'string', 'max:500'],
                'positions' => ['sometimes', 'list', 'max:200'], 'positions.*' => ['integer', 'between:1,200', 'distinct'],
            ])->validate();
            $this->quotes->decide($object, $action === 'accept', $action === 'accept' ? array_map(intval(...), $data['positions'] ?? []) : [], $data['name'], $data['note'] ?? null, $this->quotes->today(), null, $link);
        } catch (ValidationException $e) {
            // With what was chosen, so the total stays the one the customer saw.
            $chosen = self::positions($request);

            return redirect()->to($back.($chosen === [] ? '' : '?'.http_build_query(['positions' => $chosen])))->withErrors($e->errors());
        }

        return redirect()->to($back);
    }

    /** @return list<int> */
    private static function positions(Request $request): array
    {
        $sent = $request->input('positions');

        return array_values(array_unique(array_filter(array_map(fn (mixed $p): int => is_scalar($p) && preg_match('/^\d{1,3}\z/', (string) $p) === 1 ? (int) $p : 0, is_array($sent) ? array_slice($sent, 0, 200) : []))));
    }
}
