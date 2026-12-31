<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Http;

use App\Authorization\RoleManager;
use App\Http\Controllers\Controller;
use App\I18n\TenantLanguages;
use App\Models\Role;
use App\Models\User;
use App\Support\Lists;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\ServiceDesk\Domain\Clocks;
use Modules\ServiceDesk\Domain\Desk;
use Modules\ServiceDesk\Domain\DeskSettings;
use Modules\ServiceDesk\Domain\DeskStart;
use Modules\ServiceDesk\Domain\Limits;
use Modules\ServiceDesk\Domain\RequestType;
use Modules\ServiceDesk\Domain\RequestTypes;
use Modules\ServiceDesk\Domain\ServiceRequest;
use Modules\Work\Contracts\Tasks;

/** What customers see: names, words for a status, greeting, second factor (S-1896, S-1975), and the kinds of requests (S-1894). */
class SettingsController extends Controller
{
    public function edit(Request $request, Desk $desk, Tasks $tasks, TenantLanguages $languages, DeskStart $start): Response
    {
        return Inertia::render('ServiceDesk::Settings', ['start' => $start->for($this->currentUser($request)), 'settings' => self::values($desk, $tasks), 'kinds' => array_values(RequestType::query()->orderBy('sort_order')->orderBy('id')->get()->map(fn (RequestType $t): array => ['value' => $t->id, 'label' => $desk->text($t->name)])->all()), 'locales' => $languages->options(), 'types' => $this->currentUser($request)->can(RequestTypes::PERMISSION), 'targets' => $this->currentUser($request)->can(TargetsController::MANAGE)]);
    }

    public function update(Request $request, Desk $desk, RoleManager $roles, TenantLanguages $languages): RedirectResponse
    {
        self::saved($request, $desk, $roles, $languages, $this->currentUser($request));

        return $this->done('service_desk.settings.edit');
    }

    public function statuses(Request $request, Desk $desk, Tasks $tasks, Clocks $clocks): RedirectResponse
    {
        self::savedStatuses($request, $desk, $tasks, $clocks, $this->currentUser($request));

        return $this->done('service_desk.settings.edit');
    }

    public function types(Request $request, RequestTypes $types, Tasks $tasks, TenantLanguages $languages): Response
    {
        return Inertia::render('ServiceDesk::Kinds', [
            'kinds' => self::list($types), 'locales' => $languages->options(), 'locale' => app()->getLocale(), 'taskTypes' => $tasks->types(), 'fields' => array_map(fn (array $f): array => ['id' => $f['id'], 'name' => $f['name'], 'kind' => $f['kind']], $tasks->fields()),
            'priorities' => Tasks::PRIORITIES, 'icons' => RequestTypes::ICONS, 'questionKinds' => RequestTypes::KINDS, 'questionsLimit' => RequestTypes::QUESTIONS, 'skills' => $types->skills(), 'settings' => $this->currentUser($request)->can('servicedesk.portal.manage'), 'targets' => $this->currentUser($request)->can(TargetsController::MANAGE),
        ]);
    }

    public function storeType(Request $request, RequestTypes $types, TenantLanguages $languages): RedirectResponse
    {
        $types->save(null, self::typeInput($request, $languages), $this->currentUser($request));

        return $this->done('service_desk.settings.types.index');
    }

    public function updateType(Request $request, string $type, RequestTypes $types, TenantLanguages $languages): RedirectResponse
    {
        $types->save(RequestType::query()->findOrFail($type), self::typeInput($request, $languages), $this->currentUser($request));

        return $this->done('service_desk.settings.types.index');
    }

    /** @return array<string, mixed> */
    public static function values(Desk $desk, Tasks $tasks): array
    {
        $settings = $desk->settings();

        return [
            'staff_names' => $settings->staff_names, 'shows_owner' => $settings->shows_owner, 'deputies_take' => $settings->deputies_take, 'rules_close' => $settings->rules_close, 'ratings' => $settings->ratings_since !== null, 'rating_kinds' => $settings->rating_kinds ?? [], 'welcome' => $settings->welcome ?? [], 'ai_note' => $settings->ai_note ?? [], 'reopen_days' => $settings->reopen_days, 'two_factor' => self::customers()->requires_two_factor,
            ...$settings->only(DeskSettings::LIMITS), 'storage' => app(Limits::class)->storage(),
            'workflows' => array_map(fn (array $w): array => ['id' => $w['id'], 'name' => $w['name'], 'statuses' => array_map(fn (array $s): array => ['key' => $s['key'], 'name' => $s['name'], 'public_status' => $desk->publicOf($w['id'], $s['key'], $s['category']), 'pauses' => $desk->pauses($w['id'], $s['key'])], $w['statuses'])], $tasks->workflows()),
            'public_statuses' => ServiceRequest::STATUSES,
        ];
    }

    public static function saved(Request $request, Desk $desk, RoleManager $roles, TenantLanguages $languages, User $user): void
    {
        $request->validate(['staff_names' => ['required', Rule::in(DeskSettings::STAFF_NAMES)], 'shows_owner' => ['sometimes', 'boolean'], 'deputies_take' => ['sometimes', 'boolean'], 'rules_close' => ['sometimes', 'boolean'], 'ratings' => ['sometimes', 'boolean'], 'rating_kinds' => ['sometimes', 'list'], 'rating_kinds.*' => [Rule::in(RequestType::query()->pluck('id')->all())], 'welcome' => ['present', 'array'], 'welcome.*' => ['nullable', 'string', 'max:1000'], 'ai_note' => ['sometimes', 'array'], 'ai_note.*' => ['nullable', 'string', 'max:1000'], 'two_factor' => ['required', 'boolean'], 'reopen_days' => ['sometimes', 'integer', 'between:0,365'],
            ...array_map(fn (int $most): array => ['sometimes', 'integer', "between:1,{$most}"], DeskSettings::MOST)]);
        $welcome = self::texts($request->input('welcome'), $languages);
        $note = $request->has('ai_note') ? self::texts($request->input('ai_note'), $languages) : $desk->settings()->ai_note ?? [];
        $desk->save(['staff_names' => $request->string('staff_names')->toString(), 'shows_owner' => $request->has('shows_owner') ? $request->boolean('shows_owner') : $desk->settings()->shows_owner, 'deputies_take' => $request->has('deputies_take') ? $request->boolean('deputies_take') : $desk->settings()->deputies_take, 'rules_close' => $request->has('rules_close') ? $request->boolean('rules_close') : $desk->settings()->rules_close, ...self::ratings($request, $desk->settings()), 'welcome' => $welcome === [] ? null : $welcome, 'ai_note' => $note === [] ? null : $note, 'reopen_days' => $request->has('reopen_days') ? $request->integer('reopen_days') : $desk->settings()->reopen_days,
            ...array_map(fn (string $limit): int => $request->integer($limit), array_filter(array_combine(DeskSettings::LIMITS, DeskSettings::LIMITS), $request->has(...)))], $user);
        $roles->setTwoFactorRequired(self::customers(), $request->boolean('two_factor'), $user);
    }

    /** @return array<string, mixed> asked only about what is closed from now on */
    private static function ratings(Request $request, DeskSettings $settings): array
    {
        return [
            ...($request->has('ratings') ? ['ratings_since' => $request->boolean('ratings') ? $settings->ratings_since ?? now() : null] : []),
            ...($request->has('rating_kinds') ? ['rating_kinds' => array_values(array_filter($request->array('rating_kinds'), is_string(...))) ?: null] : []),
        ];
    }

    public static function savedStatuses(Request $request, Desk $desk, Tasks $tasks, Clocks $clocks, User $user): void
    {
        $request->validate(['statuses' => ['required', 'list', 'max:500'], 'statuses.*.workflow_id' => ['required', 'string'], 'statuses.*.status' => ['required', 'string'], 'statuses.*.public_status' => ['required', Rule::in(ServiceRequest::STATUSES)], 'statuses.*.pauses' => ['sometimes', 'boolean']]);
        $known = [];
        foreach ($tasks->workflows() as $workflow) {
            foreach ($workflow['statuses'] as $status) {
                $known["{$workflow['id']}|{$status['key']}"] = $status['category'];
            }
        }
        $chosen = [];
        foreach (array_keys($request->array('statuses')) as $i) {
            [$workflow, $status] = [$request->string("statuses.{$i}.workflow_id")->toString(), $request->string("statuses.{$i}.status")->toString()];
            $chosen[] = ['workflow_id' => $workflow, 'status' => $status, 'category' => $known["{$workflow}|{$status}"] ?? abort(404), 'public_status' => $request->string("statuses.{$i}.public_status")->toString(), 'pauses' => $request->has("statuses.{$i}.pauses") ? $request->boolean("statuses.{$i}.pauses") : $desk->pauses($workflow, $status)];
        }
        $marked = [];
        foreach ($chosen as $c) {
            if ($c['pauses'] !== $desk->pauses($c['workflow_id'], $c['status'])) {
                $marked["{$c['workflow_id']}|{$c['status']}"] = $c['pauses'];
            }
        }
        $desk->saveStatuses($chosen, $user);
        $clocks->marked($marked);
    }

    /** @return list<array<string, mixed>> */
    public static function list(RequestTypes $types): array
    {
        return array_values(RequestType::query()->orderBy('sort_order')->orderBy('id')->get()->map(fn (RequestType $t): array => self::type($t, $types))->all());
    }

    /** @return array<string, mixed> */
    public static function type(RequestType $type, RequestTypes $types): array
    {
        return [...$type->only(['id', 'name', 'icon', 'issue_type_id', 'priority', 'questions', 'only_requester', 'active']), 'skills' => $type->skills ?? [], 'description' => $type->description ?? [], 'missing' => $types->missing($type)];
    }

    /** @return array{name: array<string, string>, description: array<string, string>, icon: string, issue_type_id: string|null, priority: string, questions: list<array{id: string|null, kind: string, label: array<string, string>, options: list<array{id: string|null, label: array<string, string>}>, required: bool, field_id: string|null}>, skills?: list<string>, only_requester: bool, active: bool} */
    public static function typeInput(Request $request, TenantLanguages $languages): array
    {
        $request->validate([
            'name' => ['required', 'array'], 'name.*' => ['nullable', 'string', 'max:80'], 'description' => ['sometimes', 'array'], 'description.*' => ['nullable', 'string', 'max:255'],
            'icon' => ['required', Rule::in(RequestTypes::ICONS)], 'issue_type_id' => ['nullable', 'string', 'max:26'], 'priority' => ['required', Rule::in(Tasks::PRIORITIES)],
            'skills' => ['sometimes', 'list', 'max:20'], 'skills.*' => ['string', 'max:255', 'distinct'],
            'only_requester' => ['required', 'boolean'], 'active' => ['required', 'boolean'],
            'questions' => ['present', 'list', 'max:'.RequestTypes::QUESTIONS], 'questions.*.id' => ['nullable', 'ulid', 'distinct'], 'questions.*.kind' => ['required', Rule::in(RequestTypes::KINDS)],
            'questions.*.label' => ['required', 'array'], 'questions.*.label.*' => ['nullable', 'string', 'max:255'], 'questions.*.required' => ['required', 'boolean'], 'questions.*.field_id' => ['nullable', 'string', 'max:26'],
            'questions.*.options' => ['sometimes', 'list', 'max:50'], 'questions.*.options.*.id' => ['nullable', 'ulid'], 'questions.*.options.*.label' => ['required', 'array'], 'questions.*.options.*.label.*' => ['nullable', 'string', 'max:120'],
        ]);
        $name = self::texts($request->input('name'), $languages, 'name');
        $questions = [];
        foreach ($request->array('questions') as $i => $q) {
            $q = is_array($q) ? $q : [];
            $options = [];
            foreach (is_array($q['options'] ?? null) ? $q['options'] : [] as $n => $o) {
                $o = is_array($o) ? $o : [];
                $options[] = ['id' => is_string($o['id'] ?? null) ? $o['id'] : null, 'label' => self::texts($o['label'] ?? null, $languages, "questions.{$i}.options.{$n}.label")];
            }
            $questions[] = [
                'id' => is_string($q['id'] ?? null) ? $q['id'] : null, 'kind' => is_string($q['kind'] ?? null) ? $q['kind'] : '', 'label' => self::texts($q['label'] ?? null, $languages, "questions.{$i}.label"),
                'options' => $options, 'required' => filter_var($q['required'] ?? false, FILTER_VALIDATE_BOOL), 'field_id' => is_string($q['field_id'] ?? null) && $q['field_id'] !== '' ? $q['field_id'] : null,
            ];
        }

        return [
            'name' => $name, 'description' => self::texts($request->input('description'), $languages), 'icon' => $request->string('icon')->toString(), 'issue_type_id' => $request->string('issue_type_id')->toString() ?: null,
            ...($request->has('skills') ? ['skills' => Lists::strings($request->array('skills'))] : []),
            'priority' => $request->string('priority')->toString(), 'questions' => $questions, 'only_requester' => $request->boolean('only_requester'), 'active' => $request->boolean('active'),
        ];
    }

    /** @return array<string, string> texts in languages of the company, without empty ones; with a field at least one is needed */
    private static function texts(mixed $given, TenantLanguages $languages, ?string $field = null): array
    {
        $texts = [];
        foreach ($languages->locales()->available() as $locale) {
            $text = is_array($given) && is_string($given[$locale] ?? null) ? trim($given[$locale]) : '';
            if ($text !== '') {
                $texts[$locale] = $text;
            }
        }
        if ($field !== null && $texts === []) {
            throw ValidationException::withMessages([$field => __('servicedesk:errors.text')]);
        }

        return $texts;
    }

    private static function customers(): Role
    {
        return Role::query()->where('key', 'customer')->firstOrFail();
    }

    private function done(string $to): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => __('servicedesk:toast.saved')]);

        return to_route($to);
    }
}
