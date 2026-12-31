<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Branding\Brand;
use App\Http\Controllers\Controller;
use App\I18n\Strings;
use App\I18n\TenantLanguages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ServiceDesk\Domain\DeskOpen;
use Modules\ServiceDesk\Domain\MailStops;
use Modules\ServiceDesk\Domain\Ratings;
use Modules\ServiceDesk\Domain\Visitor;

/**
 * How satisfied a contact is, by the link of a mail or in the portal (S-1906). A program of the customer may open the
 * link: only the button counts. Behind the link stand number and title, nothing else of the request.
 */
class RatingController extends Controller
{
    public function show(Request $request, string $rating, string $key, Ratings $ratings, Strings $strings, TenantLanguages $languages, Brand $brand, DeskOpen $open): Response
    {
        [$found, $about, $locale] = $ratings->find($rating, $key);
        $locale = $languages->official($locale);
        // A guest has no texts of modules: every word comes with the page.
        $say = fn (string $id): string => $strings->get("servicedesk:portal.rating.{$id}", ['brand' => $brand->forCustomers()['name'], 'days' => $found::DAYS], $locale);
        $here = route('service_desk.rating.store', ['rating' => $rating, 'key' => $key], false);

        return Inertia::render('ServiceDesk::Shared', [
            'locale' => $locale, 'dir' => $strings->direction($locale), 'done' => null, 'here' => $here,
            'rating' => [
                'number' => $about->label(), 'subject' => $about->subject, 'stop' => "{$here}/stop",
                'state' => $request->session()->get('service_desk_rated') ?? ($found->open() && $open->writes() ? 'ask' : 'over'),
            ],
            'words' => [
                'title' => $say('title'), 'text' => $say('text'), 'comment' => $say('comment'), 'send' => $say('send'), 'thanks' => $say('thanks'), 'over' => $say('over'), 'many' => $say('many'),
                'stop' => $say('stop'), 'stopped' => $say('stopped'), 'again' => $say('again'), ...array_combine(array_map(fn (int $n): string => "score{$n}", range(1, 5)), array_map(fn (int $n): string => $say("score.{$n}"), range(1, 5))),
            ],
        ]);
    }

    public function store(Request $request, string $rating, string $key, Ratings $ratings): RedirectResponse
    {
        [$found] = $ratings->find($rating, $key);
        [$score, $comment] = self::given($request);
        // Whoever comes too late reads so on the page.
        $said = $found->open() ? 'thanks' : null;
        try {
            $said === null || $ratings->answer($found, $score, $comment, null);
        } catch (ValidationException) {
            // Said on the page in the language of the person.
            $said = 'many';
        }

        return to_route('service_desk.rating.show', ['rating' => $rating, 'key' => $key])->with('service_desk_rated', $said);
    }

    public function stop(string $rating, string $key, Ratings $ratings): RedirectResponse
    {
        [$found] = $ratings->find($rating, $key);
        MailStops::stop($found->email, kind: Ratings::KIND);

        return to_route('service_desk.rating.show', ['rating' => $rating, 'key' => $key])->with('service_desk_rated', 'stopped');
    }

    /** In the portal: the account that was asked, and nobody else. */
    public function rate(Request $request, int $number, Visitor $visitor, Ratings $ratings): RedirectResponse
    {
        $found = $ratings->mine($visitor->request($number), $visitor->user()) ?? abort(404);
        [$score, $comment] = self::given($request);
        $ratings->answer($found, $score, $comment, $visitor->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:portal.rating.saved')]);

        return to_route('portal.requests.show', $number);
    }

    /** @return array{0: int, 1: string|null} */
    private static function given(Request $request): array
    {
        $request->validate(['score' => ['required', 'integer', 'between:1,5'], 'comment' => ['nullable', 'string', 'max:2000']]);

        return [$request->integer('score'), $request->string('comment')->trim()->toString() ?: null];
    }
}
