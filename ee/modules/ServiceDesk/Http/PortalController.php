<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Branding\Brand;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\Models\AppNotification;
use App\Models\StoredFile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\ServiceDesk\Contracts\PortalQuestions;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\DeskOpen;
use Modules\ServiceDesk\Domain\MailStops;
use Modules\ServiceDesk\Domain\MessageFiles;
use Modules\ServiceDesk\Domain\People;
use Modules\ServiceDesk\Domain\PortalAccount;
use Modules\ServiceDesk\Domain\PortalNotice;
use Modules\ServiceDesk\Domain\Ratings;
use Modules\ServiceDesk\Domain\RequestFilter;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\RequestTypes;
use Modules\ServiceDesk\Domain\ServiceMailbox;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\Visitor;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The pages of a customer (S-1895). They read the records of the service desk only, never the task, its notes, its
 * files or its title, and every query starts from the visitor.
 */
class PortalController extends Controller
{
    private const int PER_PAGE = 50;

    public function __construct(private readonly Visitor $visitor, private readonly Desk $desk, private readonly CompanyDirectory $directory, private readonly DeskOpen $open) {}

    public function index(Request $request): Response
    {
        $companies = $this->visitor->companies();
        $mine = $request->query('show') === 'mine';
        $find = $request->query('q');
        $find = is_string($find) ? mb_substr(trim($find), 0, 100) : '';
        // Open ones first, the newest above.
        $page = ($mine ? $this->visitor->mine() : $this->visitor->requests())->when($find !== '', fn (Builder $q) => $q->where(fn (Builder $any) => RequestFilter::said($any, $find)))->orderByRaw("case when public_status = 'solved' then 1 else 0 end")->orderByDesc('arrived_at')->orderByDesc('id')->paginate(self::PER_PAGE)->withQueryString();
        $names = People::names($page->getCollection()->pluck('requester_id')->all());

        return Inertia::render('ServiceDesk::portal/Home', [
            ...$this->closed(),
            // An answer would be refused while nothing can be sent.
            'questions' => ! $this->open->writes() ? [] : app(PortalQuestions::class)->open(QuestionController::contacts($this->visitor), $this->visitor->user()->email),
            'welcome' => $this->desk->text($this->desk->settings()->welcome),
            'owners' => $this->owners(),
            'offerSecondStep' => Features::canManageTwoFactorAuthentication() && ! $this->visitor->user()->hasEnabledTwoFactorAuthentication() && ! array_any($this->visitor->ties(), fn (PortalAccount $tie): bool => $tie->second_step_declined),
            // Only somebody who sees requests of colleagues can choose the own ones.
            'show' => array_any($this->visitor->ties(), fn ($tie): bool => $tie->sees_all) ? ($mine ? 'mine' : 'all') : null,
            'severalCompanies' => count($companies) > 1, 'hasCompany' => $companies !== [],
            'requests' => array_values($page->getCollection()->map(fn (ServiceRequest $r): array => [...$this->row($r), 'requester' => $names[(string) $r->requester_id] ?? $r->requester_name ?? __('servicedesk:privacy.former')])->all()),
            'find' => $find, 'page' => $page->currentPage(), 'pages' => $page->lastPage(),
            'news' => array_values(AppNotification::query()->where('user_id', $this->visitor->user()->id)->where('type', PortalNotice::TYPE)->whereNull('read_at')
                ->whereIn('subject_id', $this->visitor->requests()->select('id')->toBase())->orderByDesc('id')->limit(10)->get()
                ->map(fn (AppNotification $n): array => ['id' => $n->id, 'text' => __($n->data['message'], $n->data['args'] ?? []), 'url' => $n->data['url'] ?? null, 'at' => $n->created_at?->toIso8601String()])->all()),
        ]);
    }

    /** @return list<array{company: string, name: string}> who is in charge of the customer, when the company says so (S-2002) */
    private function owners(): array
    {
        $settings = $this->desk->settings();
        $owners = [];
        foreach ($settings->shows_owner && $settings->staff_names !== 'team' ? $this->visitor->companies() : [] as $id => $company) {
            $owner = $this->directory->owner($id);
            $owner === null || $owners[] = ['company' => $company, 'name' => $this->desk->staffName($owner->name)];
        }

        return $owners;
    }

    public function create(Request $request, RequestTypes $types): Response
    {
        $about = $this->about($request->query('about'));

        return Inertia::render('ServiceDesk::portal/New', [
            ...$this->closed(),
            'kinds' => $this->open->writes() ? $types->offered() : [],
            'companies' => array_map(fn (string $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($this->visitor->companies()), $this->visitor->companies()),
            'filesLimit' => MessageFiles::PER_MESSAGE, 'aiNote' => $this->desk->text($this->desk->settings()->ai_note),
            // The closed request it is about; nothing for a number that is not theirs.
            'about' => $about === null ? null : ['number' => $about->number, 'label' => $about->label(), 'subject' => $about->subject, 'company_id' => $about->company_id],
        ]);
    }

    public function store(Request $request, Requests $requests, RequestTypes $types): RedirectResponse
    {
        $user = $this->visitor->user();
        $ties = $this->visitor->ties();
        $kinds = RequestType::query()->where('active', true)->get();
        $request->validate([
            'company_id' => ['nullable', 'string', Rule::requiredIf(count($ties) > 1), Rule::in(array_keys($ties))],
            'request_type_id' => ['nullable', 'string', Rule::requiredIf($kinds->isNotEmpty()), Rule::in($kinds->pluck('id')->all())],
            'subject' => ['required', 'string', 'max:200'],
            // A kind has questions of its own; without one the text says everything.
            'body' => ['nullable', 'string', 'max:10000', Rule::requiredIf($kinds->isEmpty())],
            'answers' => ['sometimes', 'array'], 'answer_files' => ['sometimes', 'array'], 'answer_files.*' => ['list'], 'answer_files.*.*' => ['file'],
            'files' => ['sometimes', 'list'], 'files.*' => ['file'], 'key' => ['nullable', 'string', 'max:64'],
            'about' => ['nullable', 'integer'],
        ]);
        $company = ($request->string('company_id')->toString() ?: array_key_first($ties)) ?? throw ValidationException::withMessages(['company_id' => __('servicedesk:portal.no_company')]);
        $about = $this->about($request->input('about'));
        if ($request->filled('about') && $about?->company_id !== $company) {
            throw ValidationException::withMessages(['about' => __('servicedesk:portal.about_unknown')]);
        }
        $type = $kinds->firstWhere('id', $request->string('request_type_id')->toString());
        [$answers, $sent] = $type === null ? [[], []] : $types->answers($type, $request->array('answers'), is_array($request->file('answer_files')) ? $request->file('answer_files') : []);
        $made = $requests->arrive([
            'company_id' => $company, 'contact_id' => $ties[$company]->contact_id, 'type' => $type, 'subject' => $request->string('subject')->trim()->toString(),
            'body' => $request->string('body')->trim()->toString() ?: null, 'answers' => $answers, 'files' => [...$sent, ...DeskController::files($request->file('files'))], 'sent_key' => $request->string('key')->toString() ?: null, 'follows_id' => $about?->id,
        ], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:portal.sent', ['number' => $made->label()])]);

        return to_route('portal.requests.show', $made->number);
    }

    public function show(Request $request, int $number, Requests $requests, Ratings $ratings): Response
    {
        $model = $this->visitor->request($number);
        $me = $this->visitor->user();
        if ($request->user()?->id === $me->id) {
            AppNotification::query()->where('user_id', $me->id)->where('type', PortalNotice::TYPE)->where('subject_id', $model->id)->whereNull('read_at')->update(['read_at' => now()]);
        }
        $messages = $model->messages()->with('files')->get();
        $names = People::names([$model->requester_id, ...$messages->pluck('author_id')]);

        $rating = $this->open->writes() ? $ratings->mine($model, $me) : null;

        return Inertia::render('ServiceDesk::portal/Request', [
            ...$this->closed(),
            'request' => [
                ...$this->row($model), 'requester' => $names[(string) $model->requester_id] ?? $model->requester_name ?? __('servicedesk:privacy.former'),
                'said_solved' => $model->said_solved_at !== null,
                // Only for the account that was asked.
                'rating' => $rating === null ? null : ['score' => $rating->score, 'comment' => $rating->comment, 'until' => $rating->until()?->toIso8601String()],
                'can' => ! $this->open->writes() ? ['solved' => false, 'again' => false, 'new' => false] : ['solved' => $model->public_status !== 'solved' && $model->said_solved_at === null, 'again' => $requests->canOpen($model), 'new' => $model->public_status === 'solved' && ! $requests->canOpen($model)],
                'answers' => array_map(fn (array $a): array => ['label' => $a['label'], 'value' => $a['value']], $model->answers ?? []),
                'messages' => array_values($messages->map(fn (ServiceMessage $m): array => [
                    'id' => $m->id, 'side' => $m->side,
                    'author' => $m->side === 'staff' ? $this->desk->staffName($m->rule !== null ? null : $names[(string) $m->author_id] ?? null) : $names[(string) $m->author_id] ?? $m->author_name ?? __('servicedesk:privacy.former'),
                    'body' => $m->body, 'by_mail' => $m->by_mail, 'quoted' => $m->quoted, 'held_back' => $m->held_back ?? [], 'removed_at' => $m->removed_at?->toIso8601String(), 'at' => $m->written_at->toIso8601String(),
                    'files' => array_values($m->files->filter(fn (StoredFile $f): bool => ! $f->isInfected())->map(fn (StoredFile $f): array => ['id' => $f->id, 'name' => $f->original_name, 'bytes' => $f->size_bytes])->all()),
                ])->all()),
            ],
            'filesLimit' => MessageFiles::PER_MESSAGE,
        ]);
    }

    public function answer(Request $request, int $number, Requests $requests): RedirectResponse
    {
        $model = $this->visitor->request($number);
        $files = DeskController::files($request->file('files'));
        $request->validate(['body' => ['nullable', 'string', 'max:10000', Rule::requiredIf($files === [])], 'files' => ['sometimes', 'list'], 'files.*' => ['file'], 'key' => ['nullable', 'string', 'max:64']]);
        $requests->answer($model, $this->visitor->user(), $request->string('body')->trim()->toString() ?: null, $files, $request->string('key')->toString() ?: null);

        return to_route('portal.requests.show', $number);
    }

    /** It is solved: the customer closes the request (S-1996). */
    public function solved(int $number, Requests $requests): RedirectResponse
    {
        $requests->solvedBy($this->visitor->request($number), $this->visitor->user());
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:portal.thanks')]);

        return to_route('portal.requests.show', $number);
    }

    /** It is not: the request is open again. */
    public function again(Request $request, int $number, Requests $requests): RedirectResponse
    {
        $model = $this->visitor->request($number);
        $request->validate(['body' => ['required', 'string', 'max:10000'], 'key' => ['nullable', 'string', 'max:64']]);
        $requests->again($model, $this->visitor->user(), $request->string('body')->trim()->toString(), $request->string('key')->toString() ?: null);

        return to_route('portal.requests.show', $number);
    }

    /** Leads to an address that works for five minutes and only for this person. */
    public function file(int $number, string $file): RedirectResponse
    {
        DeskController::fileOf($this->visitor->request($number), $file);

        return redirect(URL::temporarySignedRoute('portal.requests.download', now()->addMinutes(config()->integer('uploads.link_minutes', 5)), ['number' => $number, 'file' => $file, 'for' => $this->visitor->user()->id], false));
    }

    public function download(Request $request, int $number, string $file, FileStore $files): StreamedResponse
    {
        // Past its time or passed on, it answers as if there was nothing.
        abort_unless($request->hasValidSignature(false) && $request->query('for') === $this->visitor->user()->id, 404);

        return $files->download(DeskController::fileOf($this->visitor->request($number), $file), false);
    }

    public function help(): Response
    {
        return Inertia::render('ServiceDesk::portal/Help', ['mail' => ServiceMailbox::query()->exists(), 'reopen' => $this->desk->settings()->reopen_days]);
    }

    public function settings(TenantLanguages $languages): Response
    {
        $user = $this->visitor->user();

        return Inertia::render('ServiceDesk::portal/Settings', ['locale' => $user->locale, 'locales' => $languages->options(), 'kinds' => MailStops::KINDS, 'mails' => MailStops::wanted($user->email)]);
    }

    public function saveSettings(Request $request, TenantLanguages $languages): RedirectResponse
    {
        $user = $this->visitor->user();
        $request->validate(['locale' => ['required', 'string', Rule::in($languages->locales()->available())], 'mails' => ['present', 'list'], 'mails.*' => [Rule::in(MailStops::KINDS)]]);
        $locale = $request->string('locale')->toString();
        $user->update(['locale' => $locale]);
        MailStops::want($user->email, array_values(array_filter($request->array('mails'), is_string(...))));
        app()->setLocale($locale);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:portal.saved')]);

        return to_route('portal.settings.edit');
    }

    /** "Not now" is kept for all customers of the person; the page of the sign-in still has it. */
    public function declineSecondStep(): RedirectResponse
    {
        PortalAccount::query()->where('user_id', $this->visitor->user()->id)->update(['second_step_declined' => true]);

        return to_route('portal.home');
    }

    /** @return array{closed: bool, help: string|null} whether nothing new can be sent, and how to reach the company then (S-1998) */
    private function closed(): array
    {
        return $this->open->writes() ? ['closed' => false, 'help' => null] : ['closed' => true, 'help' => app(Brand::class)->current()['links']['help']];
    }

    /** A request of theirs, by its number. */
    private function about(mixed $number): ?ServiceRequest
    {
        return is_numeric($number) ? $this->visitor->requests()->where('number', (int) $number)->first() : null;
    }

    /** @return array{number: int, label: string, subject: string, status: string, arrived_at: string, entered: bool, company: string, kind: string|null} */
    private function row(ServiceRequest $r): array
    {
        $type = $r->request_type_id === null ? null : RequestType::query()->find($r->request_type_id);

        return [
            'number' => $r->number, 'label' => $r->label(), 'subject' => $r->subject, 'status' => $r->public_status, 'arrived_at' => $r->arrived_at->toIso8601String(),
            'entered' => $r->entered_by !== null, 'company' => $this->visitor->companies()[$r->company_id] ?? '', 'kind' => $type === null ? null : $this->desk->text($type->name),
        ];
    }
}
