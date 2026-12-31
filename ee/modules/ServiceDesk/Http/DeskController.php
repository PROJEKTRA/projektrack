<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Audit\AuditLog;
use App\Authorization\UserType;
use App\Files\FileStore;
use App\Http\Controllers\Controller;
use App\I18n\Strings;
use App\Models\StoredFile;
use App\Models\User;
use App\SavedViews\SavedViews;
use App\Support\Lists;
use App\Support\TextTable;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Crm\Contracts\ContactDirectory;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\DeskOpen;
use Modules\ServiceDesk\Domain\DeskStart;
use Modules\ServiceDesk\Domain\Handover;
use Modules\ServiceDesk\Domain\MessageFiles;
use Modules\ServiceDesk\Domain\People;
use Modules\ServiceDesk\Domain\Placing;
use Modules\ServiceDesk\Domain\Queues;
use Modules\ServiceDesk\Domain\ReplyDraft;
use Modules\ServiceDesk\Domain\RequestFilter;
use Modules\ServiceDesk\Domain\RequestReader;
use Modules\ServiceDesk\Domain\Requests;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\RequestTypes;
use Modules\ServiceDesk\Domain\ServiceMessage;
use Modules\ServiceDesk\Domain\ServiceQueue;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\ServiceDesk\Domain\Sorter;
use Modules\Work\Contracts\Tasks;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Requests of customers for staff (S-1896, S-1994, S-1897, S-1972, S-1979). */
class DeskController extends Controller
{
    public const int PER_PAGE = 50;

    private const int EXPORT = 10_000;

    /** Queues are for everybody: who sets up the service desk adds them. */
    public const string QUEUES = 'servicedesk.portal.manage';

    public function index(Request $request, RequestReader $reader, Queues $queues, RequestFilter $filter, RequestViews $views, SavedViews $saved, DeskStart $start, DeskOpen $open): Response
    {
        $user = $this->currentUser($request);
        $filters = $views->fit($request->query(), $user, '');
        [$queue, $page] = self::listed($request, $queues, $filters, $user);

        return Inertia::render('ServiceDesk::Requests', [
            'queues' => $queues->counted($user), 'queue' => $queue['key'] ?: null, 'filters' => (object) $filters, 'saved' => $saved->bar('requests', $user, $request),
            'requests' => ['rows' => $reader->rows($page->getCollection()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()],
            // Nobody has asked anything yet: the page says how to begin.
            'first' => ServiceRequest::query()->doesntExist(),
            // Back from an absence: what the deputy still has (S-1914).
            'handedOver' => $open->writes() ? app(Handover::class)->offer($user) : null,
            'choices' => $filter->choices($user, $reader->seen($user)), 'start' => $open->writes() ? $start->for($user) : null, 'closed' => ! $open->writes(),
            'may' => ['settings' => $user->can('servicedesk.portal.manage'), 'types' => $user->can('servicedesk.request_types.manage'), 'targets' => $user->can(TargetsController::MANAGE), 'queues' => $user->can(self::QUEUES), 'take' => $open->writes() && $user->can(RequestReader::AGENT)],
        ]);
    }

    public function show(Request $request, string $item, RequestReader $reader, Placing $placing, Queues $queues, ContactDirectory $contacts, RequestViews $views, DeskOpen $open): Response
    {
        $user = $this->currentUser($request);
        $model = $reader->find($item, $user);
        $filters = $views->fit($request->query(), $user, '');
        $list = self::key($request, $queues, $user);

        return Inertia::render('ServiceDesk::Request', [
            'request' => $reader->details($model, $user),
            'projects' => $open->writes() && $model->unplaced() && $user->can(RequestReader::AGENT) ? $placing->choices($model->company_id, $user) : null,
            // Only for who came from a queue or a list: the way on through it.
            'queue' => $filters === [] && $list === null ? null : [...$queues->around($queues->asked($filters, $list, $user), $model, $user), 'address' => $filters ?: ['queue' => $list]],
            // Only while nobody knows who asked.
            'contacts' => $open->writes() && $model->contact_id === null && $user->can(RequestReader::AGENT) ? self::named($contacts->of($model->company_id)) : null,
        ]);
    }

    /** Who is back takes what went to the deputy again, or leaves it there (S-1914). */
    public function settle(Request $request, Handover $handover): RedirectResponse
    {
        $request->validate(['take' => ['required', 'boolean']]);
        $taken = $handover->settle($this->currentUser($request), $request->boolean('take'));
        Inertia::flash('toast', ['type' => 'success', 'message' => __($request->boolean('take') ? 'servicedesk:toast.taken_back' : 'servicedesk:toast.saved', ['count' => $taken])]);

        return to_route('service_desk.index');
    }

    /** The form for a request after a call (S-1972). */
    public function create(Request $request, CompanyDirectory $companies, ContactDirectory $contacts, Desk $desk, TenantContext $tenant, DeskOpen $open): Response|RedirectResponse
    {
        if (! $open->writes()) {
            // The list says why.
            return to_route('service_desk.index');
        }
        $choices = self::named($companies->choices());
        $company = $request->query('company');
        $company = is_string($company) && in_array($company, array_column($choices, 'id'), true) ? $company : null;

        return Inertia::render('ServiceDesk::Enter', [
            'companies' => $choices, 'company' => $company, 'contacts' => $company === null ? [] : self::named($contacts->of($company)),
            'kinds' => array_values(RequestType::query()->where('active', true)->orderBy('sort_order')->orderBy('id')->get()->map(fn (RequestType $t): array => ['id' => $t->id, 'name' => $desk->text($t->name)])->all()),
            'channels' => ServiceRequest::ENTERED, 'now' => now(self::zone($this->currentUser($request), $tenant))->format('Y-m-d\TH:i'),
        ]);
    }

    public function store(Request $request, Requests $requests, CompanyDirectory $companies, TenantContext $tenant, RequestReader $reader): RedirectResponse
    {
        $user = $this->currentUser($request);
        $made = self::entered($request, $requests, $companies, $tenant, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.entered', ['number' => $made->label()])]);

        // It may have gone into a project the person does not see.
        return $reader->seen($user)->whereKey($made->id)->exists() ? to_route('service_desk.show', $made->id) : to_route('service_desk.index');
    }

    public function contact(Request $request, string $item, RequestReader $reader, Requests $requests): RedirectResponse
    {
        self::known($request, $item, $reader, $requests, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.saved')]);

        return back();
    }

    public function export(Request $request, RequestReader $reader, Queues $queues, RequestViews $views, AuditLog $audit, TenantContext $tenant): HttpResponse|RedirectResponse
    {
        try {
            return self::exported($request, $reader, $queues, $views, $audit, $tenant, $this->currentUser($request));
        } catch (ValidationException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return back();
        }
    }

    public function take(Request $request, string $item, RequestReader $reader, Tasks $tasks): RedirectResponse
    {
        self::taken($item, $reader, $tasks, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.taken')]);

        return back();
    }

    public function time(Request $request, string $item, RequestReader $reader, Placing $placing, Tasks $tasks): RedirectResponse
    {
        self::booked($request, $item, $reader, $placing, $tasks, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.booked')]);

        return back();
    }

    public function storeQueue(Request $request, Queues $queues, RequestFilter $filter): RedirectResponse
    {
        $queue = self::queue($request, null, $queues, $filter, $this->currentUser($request));

        return $this->saved($queue->id);
    }

    public function updateQueue(Request $request, string $queue, Queues $queues, RequestFilter $filter): RedirectResponse
    {
        self::queue($request, $queue, $queues, $filter, $this->currentUser($request));

        return $this->saved($queue);
    }

    public function destroyQueue(Request $request, string $queue, Queues $queues): RedirectResponse
    {
        $queues->delete(ServiceQueue::query()->findOrFail($queue), $this->currentUser($request));

        return $this->saved(null);
    }

    /** A draft of the reply by AI; nothing is saved or sent (S-2004). */
    public function draft(Request $request, string $item, RequestReader $reader, ReplyDraft $draft): JsonResponse
    {
        return response()->json(self::drafted($request, $item, $reader, $draft, $this->currentUser($request)));
    }

    /** @return array{request: string, text: string, sent: string, provider: string} */
    public static function drafted(Request $request, string $item, RequestReader $reader, ReplyDraft $draft, User $user): array
    {
        $model = $reader->find($item, $user);
        // Switched off or without a provider it says why; without the right there is nothing to say.
        abort_unless($user->can('ai.use'), 403);
        $request->validate(['say' => ['required', 'string', 'max:2000']]);

        return $draft->write($model, $request->string('say')->trim()->toString(), $user);
    }

    /** AI proposes kind, queue and priority (S-1913). */
    public function sort(Request $request, string $item, RequestReader $reader, Sorter $sorter): RedirectResponse
    {
        self::sorted('ask', $request, $item, $reader, $sorter, $this->currentUser($request));

        return back();
    }

    public function decideSort(Request $request, string $item, RequestReader $reader, Sorter $sorter): RedirectResponse
    {
        self::sorted('decide', $request, $item, $reader, $sorter, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.sorted')]);

        return back();
    }

    public function dismissSort(Request $request, string $item, RequestReader $reader, Sorter $sorter): RedirectResponse
    {
        self::sorted('dismiss', $request, $item, $reader, $sorter, $this->currentUser($request));

        return back();
    }

    public function undoSort(Request $request, string $item, RequestReader $reader, Sorter $sorter): RedirectResponse
    {
        self::sorted('undo', $request, $item, $reader, $sorter, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.unsorted')]);

        return back();
    }

    /**
     * @param  'ask'|'decide'|'dismiss'|'undo'  $what
     * @return array<string, mixed>|null the proposal as it is then
     */
    public static function sorted(string $what, Request $request, string $item, RequestReader $reader, Sorter $sorter, User $user): ?array
    {
        $model = $reader->find($item, $user);
        abort_unless($sorter->changes($model, $user) && ($what !== 'ask' || $user->can('ai.use')), 403);
        if ($what === 'decide') {
            $request->validate(['kind' => ['nullable', 'string'], 'queue' => ['nullable', 'string'], 'priority' => ['nullable', 'string']]);
            $value = fn (string $part): ?string => $request->string($part)->toString() ?: null;
            $sorter->decide($model, ['kind' => $value('kind'), 'queue' => $value('queue'), 'priority' => $value('priority')], $user);
        } else {
            $sorter->{$what}($model, $user);
        }

        return $sorter->of($model->refresh(), $user);
    }

    public function reply(Request $request, string $item, RequestReader $reader, Requests $requests): RedirectResponse
    {
        self::answered($request, $item, $reader, $requests, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.replied')]);

        return back();
    }

    public function removeText(Request $request, string $item, string $message, RequestReader $reader, Requests $requests): RedirectResponse
    {
        self::removed($item, $message, $reader, $requests, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.removed')]);

        return back();
    }

    public function place(Request $request, string $item, RequestReader $reader, Placing $placing): RedirectResponse
    {
        $placed = self::put($request, $item, $reader, $placing, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.placed')]);

        return to_route('work.show', (string) $placed->issue_id);
    }

    public function file(Request $request, string $item, string $file, RequestReader $reader, FileStore $files): StreamedResponse
    {
        return $files->download(self::sent($item, $file, $reader, $this->currentUser($request)), false);
    }

    public function attach(Request $request, string $item, string $file, RequestReader $reader, Tasks $tasks): RedirectResponse
    {
        self::added($item, $file, $reader, $tasks, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.attached')]);

        return back();
    }

    /** The queue or the list as a file, with the columns it shows (S-1979). */
    public static function exported(Request $request, RequestReader $reader, Queues $queues, RequestViews $views, AuditLog $audit, TenantContext $tenant, User $user): HttpResponse
    {
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';
        $filters = $views->fit($request->query(), $user, '');
        $key = $request->query('queue');
        $found = $queues->requests($queues->asked($filters, is_string($key) ? $key : null, $user), $user)->limit(self::EXPORT + 1)->get();
        if ($found->count() > self::EXPORT) {
            throw ValidationException::withMessages(['format' => __('core:list.too_many', ['count' => self::EXPORT])]);
        }
        $zone = self::zone($user, $tenant);
        $rows = [];
        foreach ($found->chunk(500) as $some) {
            foreach ($reader->rows($some) as $r) {
                $rows[] = [
                    $r['number'], $r['subject'], $r['type'] ?? '', $r['company'], $r['requester'], __("work:priority.{$r['priority']}"), __("servicedesk:portal.status.{$r['public_status']}"),
                    $r['task'] === null ? __('servicedesk:unplaced') : $r['task']['assignee'] ?? __('servicedesk:unassigned'), CarbonImmutable::parse($r['arrived_at'])->setTimezone($zone)->format('Y-m-d H:i'), __("servicedesk:channel.{$r['channel']}"),
                    ($due = $r['clock']['missed_at'] ?? $r['clock']['due_at'] ?? null) === null ? '' : CarbonImmutable::parse($due)->setTimezone($zone)->format('Y-m-d H:i'),
                    $r['clock'] === null ? '' : __("servicedesk:clock.{$r['clock']['kind']}"), $r['clock'] === null ? '' : __('servicedesk:clock.state.'.($r['clock']['missed_at'] === null ? $r['clock']['state'] : 'missed')),
                ];
            }
        }
        // Which filters, never what was searched for: that can be a name.
        $names = array_keys($filters);
        sort($names);
        $audit->record('servicedesk.exported', null, ['format' => $format, 'count' => count($rows), 'filters' => $names], $user);
        $head = array_map(fn (string $c): string => __("servicedesk:field.{$c}"), ['number', 'subject', 'kind', 'company', 'requester', 'priority', 'status', 'assignee', 'arrived', 'channel', 'due', 'target', 'target_state']);
        // A time in a file says by which clock it is read.
        foreach ([8, 10] as $i) {
            $head[$i] = __('servicedesk:export.zone', ['field' => $head[$i], 'zone' => $zone]);
        }

        return TextTable::response('requests-'.now($zone)->toDateString(), $format, $head, $rows, app(Strings::class)->direction(app()->getLocale()) === 'rtl');
    }

    private function saved(?string $queue): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.saved')]);

        return to_route('service_desk.index', $queue === null ? [] : ['queue' => $queue]);
    }

    /** The queue an address names, when it is there for the person. */
    private static function key(Request $request, Queues $queues, User $user): ?string
    {
        $key = $request->query('queue');

        return is_string($key) && in_array($key, array_column($queues->all($user), 'key'), true) ? $key : null;
    }

    /**
     * @param  array<string, string>  $filters
     * @return array{0: array{key: string, name: string, filter: array<string, string>, sort: string, own: bool}, 1: LengthAwarePaginator<int, ServiceRequest>}
     */
    public static function listed(Request $request, Queues $queues, array $filters, User $user): array
    {
        $key = $request->query('queue');
        $queue = $queues->asked($filters, is_string($key) ? $key : null, $user);

        return [$queue, $queues->requests($queue, $user)->paginate(self::PER_PAGE)->withQueryString()];
    }

    /**
     * @param  list<array{id: string, name: string}>  $list
     * @return list<array{id: string, name: string}>
     */
    private static function named(array $list): array
    {
        return array_map(fn (array $x): array => ['id' => $x['id'], 'name' => $x['name']], $list);
    }

    private static function zone(User $user, TenantContext $tenant): string
    {
        return $user->timezone ?? $tenant->current()->timezone;
    }

    /**
     * "called_at" is the local time of who enters it; without it the call is now. A program needs no name, and answers
     * the questions of the kind as a customer does (S-1991).
     */
    public static function entered(Request $request, Requests $requests, CompanyDirectory $companies, TenantContext $tenant, User $user, ?RequestTypes $types = null): ServiceRequest
    {
        $channel = $types === null ? $request->input('channel') : $request->input('channel') ?? ServiceRequest::API;
        $program = $channel === ServiceRequest::API && $types !== null;
        $kinds = RequestType::query()->where('active', true)->get();
        $request->validate([
            'company_id' => ['required', 'string', Rule::in(array_column($companies->choices(), 'id'))], 'contact_id' => ['nullable', 'string', 'max:26'], 'requester_name' => ['nullable', ...($program ? [] : ['required_without:contact_id']), 'string', 'max:150'],
            'request_type_id' => ['nullable', 'string', Rule::in($kinds->pluck('id')->all())], 'subject' => ['required', 'string', 'max:200'], 'body' => ['required', 'string', 'max:10000'],
            'channel' => $program ? ['nullable'] : ['required', Rule::in(ServiceRequest::ENTERED)], 'called_at' => ['nullable', 'string', 'date_format:Y-m-d\TH:i'], 'receipt' => ['sometimes', 'boolean'], 'key' => ['nullable', 'string', 'max:64'],
            'answers' => ['sometimes', 'array'], 'answer_files' => ['sometimes', 'array'], 'answer_files.*' => ['list'], 'answer_files.*.*' => ['file'],
        ]);
        $type = $kinds->firstWhere('id', $request->string('request_type_id')->toString());
        [$answers, $files] = $types === null || $type === null || (! $program && ! $request->hasAny(['answers', 'answer_files'])) ? [[], []]
            : $types->answers($type, $request->array('answers'), is_array($request->file('answer_files')) ? $request->file('answer_files') : []);

        return $requests->enter([
            'company_id' => $request->string('company_id')->toString(), 'contact_id' => $request->string('contact_id')->toString() ?: null, 'requester_name' => $request->string('requester_name')->trim()->toString() ?: ($program ? (string) __('servicedesk:by_program', [], $tenant->current()->default_locale) : null),
            'type' => $type, 'subject' => $request->string('subject')->trim()->toString(), 'body' => $request->string('body')->trim()->toString(),
            'channel' => $program ? ServiceRequest::API : $request->string('channel')->toString(), 'answers' => $answers, 'files' => $files, 'called_at' => self::calledAt($request->string('called_at')->toString(), self::zone($user, $tenant)), 'receipt' => $request->boolean('receipt'), 'sent_key' => $request->string('key')->toString() ?: null,
        ], $user);
    }

    private static function calledAt(string $local, string $zone): CarbonImmutable
    {
        if ($local === '') {
            return CarbonImmutable::now();
        }
        $at = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $local, $zone);
        // An hour the clock skipped reads differently once it is an instant.
        if ($at === null || $at->format('Y-m-d\TH:i') !== $local || $at->isFuture() || $at < now()->subYear()) {
            throw ValidationException::withMessages(['called_at' => __('servicedesk:errors.call_time')]);
        }

        return $at->utc();
    }

    public static function known(Request $request, string $item, RequestReader $reader, Requests $requests, User $user): void
    {
        $model = $reader->find($item, $user);
        $request->validate(['contact_id' => ['required', 'string', 'max:26']]);
        $requests->setContact($model, $request->string('contact_id')->toString(), $user);
    }

    /** Time on a request (S-1905). One that waits for a project gets it with the time: both or nothing. */
    public static function booked(Request $request, string $item, RequestReader $reader, Placing $placing, Tasks $tasks, User $user): void
    {
        $model = $reader->find($item, $user);
        abort_unless($tasks->time(null, $user)['book'], 403);
        $place = $model->unplaced() ? ['required', 'string', 'max:26'] : ['exclude'];
        $request->validate([
            'date' => ['required', 'date_format:Y-m-d'], 'minutes' => ['required', 'integer', 'min:1', 'max:1500'], 'note' => ['nullable', 'string', 'max:500'], 'job_role_id' => ['nullable', 'ulid'],
            'project_id' => $place, 'work_package_id' => $place,
        ]);
        DB::transaction(function () use ($request, $model, $placing, $tasks, $user): void {
            if ($model->unplaced()) {
                $placing->place($model, $request->string('project_id')->toString(), $request->string('work_package_id')->toString(), false, $user);
            }
            $tasks->book((string) $model->issue_id, $request->string('date')->toString(), $request->integer('minutes'), $request->string('note')->trim()->toString() ?: null, $request->filled('job_role_id') ? $request->string('job_role_id')->lower()->toString() : null, $user);
        });
    }

    /** @throws ValidationException naming who has it already */
    public static function taken(string $item, RequestReader $reader, Tasks $tasks, User $user): void
    {
        $model = $reader->find($item, $user);
        if ($model->unplaced()) {
            throw ValidationException::withMessages(['take' => __('servicedesk:errors.unplaced')]);
        }
        abort_unless($reader->mayTake((string) $model->project_id, $user), 403);
        $holder = $tasks->take((string) $model->issue_id, $user);
        if ($holder !== null) {
            throw ValidationException::withMessages(['take' => __('servicedesk:errors.taken', ['name' => People::names([$holder])[$holder] ?? ''])]);
        }
    }

    public static function queue(Request $request, ?string $id, Queues $queues, RequestFilter $filter, User $user): ServiceQueue
    {
        $queue = $id === null ? null : ServiceQueue::query()->findOrFail($id);
        $rules = $filter->rules();
        // Who is there already stays, also after leaving.
        $known = $queue === null ? [] : [$queue->head_id, ...$queue->people->pluck('user_id')->all()];
        $staff = fn (string $attribute, mixed $id, Closure $fail) => (is_string($id) && (in_array($id, $known, true) || User::query()->whereKey($id)->whereNotIn('user_type', [UserType::Portal, UserType::Service])->whereNull('deactivated_at')->exists())) || $fail(__('servicedesk:errors.filter'));
        $request->validate([
            'name' => ['required', 'string', 'max:80'], 'sort' => ['required', Rule::in(RequestFilter::SORTS)], 'filter' => ['present', 'array'],
            'head_id' => ['nullable', $staff], 'handed_only' => ['sometimes', 'boolean'], 'people' => ['sometimes', 'list', 'max:100'], 'people.*' => ['distinct', $staff],
            ...array_combine(array_map(fn (string $part): string => "filter.{$part}", array_keys($rules)), array_map(fn (array $rule): array => ['nullable', ...$rule], $rules)),
        ]);
        $given = array_filter(array_intersect_key($request->array('filter'), $rules), fn (mixed $value): bool => is_string($value) && $value !== '');

        return $queues->save($queue, $request->string('name')->trim()->toString(), $given, $request->string('sort')->toString(), $user, $request->filled('head_id') ? $request->string('head_id')->toString() : null, $request->boolean('handed_only'), Lists::strings($request->array('people')));
    }

    public static function answered(Request $request, string $item, RequestReader $reader, Requests $requests, User $user): ServiceMessage
    {
        $model = $reader->find($item, $user);
        $request->validate([
            'body' => ['required', 'string', 'max:10000'], 'wait' => ['sometimes', 'boolean'], 'seen' => ['nullable', 'string', 'max:26'],
            'files' => ['sometimes', 'list', 'max:'.MessageFiles::PER_MESSAGE], 'files.*' => ['file'],
        ]);

        return $requests->reply($model, $user, $request->string('body')->toString(), self::files($request->file('files')), $request->boolean('wait'), $request->string('seen')->toString() ?: null);
    }

    public static function removed(string $item, string $message, RequestReader $reader, Requests $requests, User $user): void
    {
        $model = $reader->find($item, $user);
        $requests->removeText($model->messages()->findOrFail($message), $user);
    }

    public static function put(Request $request, string $item, RequestReader $reader, Placing $placing, User $user): ServiceRequest
    {
        $model = $reader->find($item, $user);
        $request->validate(['project_id' => ['required', 'string', 'max:26'], 'work_package_id' => ['nullable', 'string', 'max:26'], 'remember' => ['sometimes', 'boolean']]);
        $placing->place($model, $request->string('project_id')->toString(), $request->string('work_package_id')->toString() ?: null, $request->boolean('remember'), $user);

        return $model;
    }

    public static function sent(string $item, string $file, RequestReader $reader, User $user): StoredFile
    {
        return self::fileOf($reader->find($item, $user), $file);
    }

    public static function added(string $item, string $file, RequestReader $reader, Tasks $tasks, User $user): void
    {
        $model = $reader->find($item, $user);
        abort_unless(! $model->unplaced() && $tasks->may($user, 'work.edit', (string) $model->project_id), 403);
        $stored = self::fileOf($model, $file);
        abort_if($stored->isInfected(), 403);
        // A copy of its own: the text and the files of a message can be removed, the file of the task stays.
        $path = (string) tempnam(sys_get_temp_dir(), 'desk');
        try {
            file_put_contents($path, (string) Storage::disk($stored->disk)->get($stored->storage_key));
            $tasks->attach((string) $model->issue_id, new UploadedFile($path, $stored->original_name, $stored->mime_type, test: true), $user);
        } finally {
            @unlink($path);
        }
    }

    /** A file of a message of this request; files of its task are not found here. */
    public static function fileOf(ServiceRequest $request, string $id): StoredFile
    {
        return StoredFile::query()->whereKey($id)->whereIn('id', fn (QueryBuilder $q) => $q->select('file_id')->from('service_message_files')
            ->whereIn('service_message_id', $request->messages()->select('service_messages.id')->reorder()->toBase()))->firstOrFail();
    }

    /** @return list<UploadedFile> */
    public static function files(mixed $given): array
    {
        return array_values(array_filter(is_array($given) ? $given : [], fn (mixed $f): bool => $f instanceof UploadedFile));
    }
}
