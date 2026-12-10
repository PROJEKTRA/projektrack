<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Quotes\Domain;

use App\Models\SharedLink;
use App\Models\User;
use App\SharedLinks\SharedLinks;
use App\SharedLinks\SharedLinkTarget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a customer sees and does through the link of a quote (PRD-QUO-05).
 * Guests get no texts of modules, so the page receives its words from the
 * sealed quote.
 */
final class QuoteLink implements SharedLinkTarget
{
    public const string TYPE = 'quote';

    public const array ACTIONS = ['view', 'pdf', 'accept', 'decline'];

    public function __construct(private readonly Quotes $quotes, private readonly QuotePdf $pdf, private readonly QuotePage $page) {}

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
        return ['view' => false, 'pdf' => false, 'accept' => true, 'decline' => true];
    }

    public function find(string $id): ?Model
    {
        // A draft is nothing to look at from outside.
        return QuoteVersion::query()->where('status', '!=', 'draft')->find($id);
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
            return Inertia::render('Quotes::Shared', $this->page->props($object, $here))->toResponse($request);
        }
        if ($action === 'pdf') {
            return response($this->pdf->render($object->content()), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$object->quote->number.'-v'.$object->version.'.pdf"']);
        }
        $back = substr($here, 0, (int) strrpos($here, '/'));
        try {
            /** @var array{name: string, note?: string|null, positions?: list<int>} $data */
            $data = Validator::make($request->all(), [
                'name' => ['required', 'string', 'max:191'], 'note' => ['nullable', 'string', 'max:500'],
                'positions' => ['sometimes', 'list', 'max:200'], 'positions.*' => ['integer', 'distinct'],
            ])->validate();
            $this->quotes->decide($object, $action === 'accept', $action === 'accept' ? array_map(intval(...), $data['positions'] ?? []) : [], $data['name'], $data['note'] ?? null, $this->quotes->today(), null);
        } catch (ValidationException $e) {
            return redirect()->to($back)->withErrors($e->errors());
        }

        return redirect()->to($back);
    }
}
