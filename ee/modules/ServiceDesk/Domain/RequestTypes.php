<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\ServiceDesk\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\I18n\TenantLanguages;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Work\Contracts\Tasks;

/**
 * Kinds of requests and their forms (S-1894).
 *
 * @phpstan-type Question array{id: string, kind: string, label: array<string, string>, options: list<array{id: string, label: array<string, string>}>, required: bool, field_id: string|null}
 * @phpstan-type Answer array{label: string, value: string, field_id: string|null, raw: mixed}
 */
final readonly class RequestTypes
{
    public const string PERMISSION = 'servicedesk.request_types.manage';

    public const int QUESTIONS = 20;

    public const array KINDS = ['text', 'long', 'number', 'date', 'choice', 'choices', 'file'];

    /** Own fields of a task a question can fill. */
    private const array FILLS = ['text' => 'text', 'number' => 'number', 'date' => 'date', 'choice' => 'select', 'choices' => 'multi_select'];

    public const array ICONS = ['message_circle', 'triangle_alert', 'monitor', 'printer', 'key_round', 'user_plus', 'shopping_cart', 'wrench', 'wifi', 'mail', 'file_text', 'circle_help'];

    public function __construct(private Desk $desk, private Tasks $tasks, private TenantLanguages $languages, private AuditLog $audit) {}

    /**
     * Kinds the portal offers, in the language of the person. None: the general request, with subject and text.
     *
     * @return list<array{id: string|null, name: string, description: string, icon: string, questions: list<array{id: string, kind: string, label: string, options: list<array{id: string, label: string}>, required: bool}>}>
     */
    public function offered(?string $locale = null): array
    {
        $types = RequestType::query()->where('active', true)->orderBy('sort_order')->orderBy('id')->get();
        if ($types->isEmpty()) {
            return [['id' => null, 'name' => __('servicedesk:portal.general'), 'description' => __('servicedesk:portal.general_hint'), 'icon' => self::ICONS[0], 'questions' => []]];
        }

        return array_values($types->map(fn (RequestType $t): array => $this->shown($t, $locale))->all());
    }

    /** @return array{id: string|null, name: string, description: string, icon: string, questions: list<array{id: string, kind: string, label: string, options: list<array{id: string, label: string}>, required: bool}>} a kind as the customer sees it */
    public function shown(RequestType $type, ?string $locale = null): array
    {
        return [
            'id' => $type->id, 'name' => $this->desk->text($type->name, $locale), 'description' => $this->desk->text($type->description, $locale), 'icon' => $type->icon,
            'questions' => array_map(fn (array $q): array => [
                'id' => $q['id'], 'kind' => $q['kind'], 'label' => $this->desk->text($q['label'], $locale), 'required' => $q['required'],
                'options' => array_map(fn (array $o): array => ['id' => $o['id'], 'label' => $this->desk->text($o['label'], $locale)], $q['options']),
            ], $type->questions),
        ];
    }

    /** @return list<string> skills of the people of all queues, each once, and those a kind names already */
    public function skills(): array
    {
        $words = [];
        // In a set order: of two ways to write a skill the first one counts, and a form is checked against it.
        foreach ([...RequestType::query()->orderBy('id')->get()->map(fn (RequestType $t): array => $t->skills ?? [])->all(), ...User::query()->whereNull('deactivated_at')->whereIn('id', QueuePerson::query()->select('user_id'))->orderBy('id')->get()->map(fn (User $u): array => $u->skills)->all()] as $list) {
            foreach ($list as $word) {
                $words[GivingOut::plain($word)] ??= trim($word);
            }
        }
        ksort($words);

        return array_values($words);
    }

    /** @return list<string> languages of the company in which a kind misses a text */
    public function missing(RequestType $type): array
    {
        $texts = [$type->name, ...array_column($type->questions, 'label')];
        foreach ($type->questions as $question) {
            $texts = [...$texts, ...array_column($question['options'], 'label')];
        }
        if (array_filter($type->description ?? []) !== []) {
            $texts[] = $type->description ?? [];
        }

        return array_values(array_filter($this->languages->locales()->available(), fn (string $locale): bool => array_any($texts, fn (array $text): bool => ($text[$locale] ?? '') === '')));
    }

    /**
     * @param  array{name: array<string, string>, description: array<string, string>, icon: string, issue_type_id: string|null, priority: string, questions: list<array{id: string|null, kind: string, label: array<string, string>, options: list<array{id: string|null, label: array<string, string>}>, required: bool, field_id: string|null}>, skills?: list<string>, only_requester: bool, active: bool}  $data
     *
     * @throws ValidationException
     */
    public function save(?RequestType $type, array $data, User $actor): RequestType
    {
        if ($data['issue_type_id'] !== null && ! in_array($data['issue_type_id'], array_column($this->tasks->types(), 'id'), true)) {
            throw ValidationException::withMessages(['issue_type_id' => __('servicedesk:errors.task_type')]);
        }
        // Chosen, not typed: what nobody of a queue has finds nobody.
        if (array_diff($data['skills'] ?? [], $this->skills()) !== []) {
            throw ValidationException::withMessages(['skills' => __('servicedesk:errors.skill')]);
        }
        $fields = array_column($this->tasks->fields(), 'kind', 'id');
        $questions = [];
        foreach ($data['questions'] as $i => $q) {
            if ($q['field_id'] !== null && ($fields[$q['field_id']] ?? null) !== (self::FILLS[$q['kind']] ?? '')) {
                throw ValidationException::withMessages(["questions.{$i}.field_id" => __('servicedesk:errors.field')]);
            }
            $choice = in_array($q['kind'], ['choice', 'choices'], true);
            if ($choice && count($q['options']) < 2) {
                throw ValidationException::withMessages(["questions.{$i}.options" => __('servicedesk:errors.options')]);
            }
            $questions[] = [
                'id' => $q['id'] ?? (string) Str::ulid(), 'kind' => $q['kind'], 'label' => $q['label'], 'required' => $q['required'], 'field_id' => $q['field_id'],
                'options' => $choice ? array_map(fn (array $o): array => ['id' => $o['id'] ?? (string) Str::ulid(), 'label' => $o['label']], $q['options']) : [],
            ];
        }

        return DB::transaction(function () use ($type, $data, $questions, $actor): RequestType {
            $new = $type === null;
            $type ??= new RequestType(['sort_order' => RequestType::query()->count()]);
            $type->fill([...$data, 'questions' => $questions]);
            $fields = array_values(array_diff(array_keys($type->getDirty()), ['sort_order']));
            $type->save();
            if ($new || $fields !== []) {
                $this->audit->record($new ? 'servicedesk.type_created' : 'servicedesk.type_changed', $type, ['fields' => $fields], $actor);
            }

            return $type;
        });
    }

    /**
     * What somebody answered, with the question in the words of now: a form that changes later does not change it.
     *
     * @param  array<array-key, mixed>  $given  by the id of the question
     * @param  array<array-key, mixed>  $files  lists of files by the id of the question
     * @return array{0: list<Answer>, 1: list<UploadedFile>}
     *
     * @throws ValidationException naming every question that needs an answer
     */
    public function answers(RequestType $type, array $given, array $files, ?string $locale = null): array
    {
        $answers = $sent = $errors = [];
        foreach ($type->questions as $q) {
            $label = $this->desk->text($q['label'], $locale);
            $value = $given[$q['id']] ?? null;
            if ($q['kind'] === 'file') {
                $list = array_values(array_filter(is_array($files[$q['id']] ?? null) ? $files[$q['id']] : [], fn (mixed $f): bool => $f instanceof UploadedFile));
                $sent = [...$sent, ...$list];
                [$text, $raw] = [implode(', ', array_map(fn (UploadedFile $f): string => FileStore::safeName($f->getClientOriginalName()), $list)), null];
            } else {
                [$text, $raw] = $this->read($q, $value, $locale);
            }
            if ($text === null || ($text === '' && $q['required'])) {
                $errors["answers.{$q['id']}"] = $text === null ? __("servicedesk:portal.answer_bad_{$q['kind']}") : __('servicedesk:portal.answer_needed');
            } elseif ($text !== '') {
                $answers[] = ['label' => $label, 'value' => $text, 'field_id' => $q['field_id'], 'raw' => $q['field_id'] === null ? null : $raw];
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [$answers, $sent];
    }

    /**
     * @param  Question  $q
     * @return array{0: string|null, 1: mixed} what is shown, and what fills an own field; null: not an answer to this
     */
    private function read(array $q, mixed $value, ?string $locale): array
    {
        if (in_array($q['kind'], ['choice', 'choices'], true)) {
            $picked = array_values(array_filter(is_array($value) ? $value : [$value], fn (mixed $v): bool => is_string($v) && $v !== ''));
            $chosen = array_values(array_filter($q['options'], fn (array $o): bool => in_array($o['id'], $picked, true)));
            if (count($chosen) !== count(array_unique($picked)) || ($q['kind'] === 'choice' && count($chosen) > 1)) {
                return [null, null];
            }

            return [implode(', ', array_map(fn (array $o): string => $this->desk->text($o['label'], $locale), $chosen)), $this->option($q, $chosen)];
        }
        if ($value !== null && ! is_scalar($value)) {
            return [null, null];
        }
        $text = trim((string) $value);
        $ok = $text === '' || match ($q['kind']) {
            'text' => mb_strlen($text) <= 255,
            'long' => mb_strlen($text) <= 5000,
            'number' => preg_match('/^-?\d{1,14}(?:[.,]\d{1,4})?\z/', $text) === 1,
            'date' => preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $text, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]),
            default => false,
        };

        return $ok ? [$text, $text === '' ? null : $text] : [null, null];
    }

    /**
     * The options of the own field with the same words, in any language.
     *
     * @param  Question  $q
     * @param  list<array{id: string, label: array<string, string>}>  $chosen
     * @return string|list<string>|null
     */
    private function option(array $q, array $chosen): string|array|null
    {
        $field = $q['field_id'] === null ? null : array_find($this->tasks->fields(), fn (array $f): bool => $f['id'] === $q['field_id']);
        $ids = [];
        foreach ($chosen as $option) {
            $same = array_find($field['options'] ?? [], fn (array $o): bool => in_array($o['name'], $option['label'], true));
            if ($same !== null) {
                $ids[] = $same['id'];
            }
        }

        return $ids === [] ? null : ($q['kind'] === 'choice' ? $ids[0] : $ids);
    }
}
