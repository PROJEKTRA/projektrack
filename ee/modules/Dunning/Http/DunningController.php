<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\Dunning\Http;

use App\Audit\AuditLog;
use App\Auth\Confirmation;
use App\Documents\Numbers;
use App\Domain\Money\Amount;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Lists;
use App\Tenancy\TenantContext;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Money\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as FileResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Dunning\Domain\Dunning;
use Modules\Dunning\Domain\DunningDelivery;
use Modules\Dunning\Domain\DunningLevel;
use Modules\Dunning\Domain\DunningNotice;
use Modules\Dunning\Domain\NoticePdf;
use Modules\Invoices\Contracts\OpenInvoices;

/**
 * @phpstan-import-type LevelData from Dunning
 */
class DunningController extends Controller
{
    /** Languages documents are written in and a level has texts for. */
    private const array LANGUAGES = ['bs', 'en', 'de'];

    /** What a company without levels gets proposed: days after the due date. */
    private const array PROPOSED = [7, 21, 35];

    public function index(Request $request, Dunning $dunning, CompanyDirectory $companies): Response
    {
        $user = $this->currentUser($request);

        return Inertia::render('Dunning::Dunning', [
            'overdue' => self::overdue($dunning, $companies),
            'notices' => self::issued($companies),
            'hasLevels' => $dunning->levels()->isNotEmpty(),
            'canRun' => $user->can('dunning.run'),
            'canManage' => $user->can('dunning.levels.manage'),
            'canSeeInvoices' => $user->can('invoices.view'),
        ]);
    }

    public function issue(Request $request, Dunning $dunning, OpenInvoices $invoices, Confirmation $confirmation): RedirectResponse
    {
        // The same ids as run() takes, whatever letters they are written in; it refuses more than 100.
        $ids = array_map(strtolower(...), array_slice(Lists::strings(array_column(array_filter($request->array('items'), is_array(...)), 'invoice_id')), 0, 100));
        if ($request->boolean('send') && ($ask = $this->look($request, $dunning->recipientsOf($ids), $invoices, $confirmation)) !== null) {
            return $ask;
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('dunning:toast.issued', ['count' => count(self::run($request, $dunning, $this->currentUser($request)))])]);

        return to_route('dunning.index');
    }

    public function levels(Request $request, Dunning $dunning, TenantContext $tenant): Response
    {
        $saved = $dunning->levels();

        return Inertia::render('Dunning::Levels', [
            'levels' => $saved->isNotEmpty() ? self::describe($saved->all(), $dunning, $tenant) : self::describe(array_map(fn (int $days, int $i): DunningLevel => new DunningLevel(['level_no' => $i + 1, 'days_after_due' => $days, 'pay_within_days' => 7, 'fee_minor' => 0, 'interest_ppm' => 0, 'private_interest_ppm' => 0, 'texts' => []]), self::PROPOSED, array_keys(self::PROPOSED)), $dunning, $tenant),
            'saved' => $saved->isNotEmpty(),
            'languages' => self::LANGUAGES,
            'currency' => $tenant->current()->base_currency,
        ]);
    }

    public function saveLevels(Request $request, Dunning $dunning, TenantContext $tenant): RedirectResponse
    {
        $dunning->saveLevels(self::input($request, $tenant), $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('dunning:toast.saved')]);

        return to_route('dunning.levels');
    }

    public function hold(Request $request, string $invoice, Dunning $dunning): RedirectResponse
    {
        self::setHold($request, $invoice, $dunning, $this->currentUser($request));

        return to_route('dunning.index');
    }

    public function release(Request $request, string $invoice, Dunning $dunning): RedirectResponse
    {
        $dunning->release($invoice, $this->currentUser($request));

        return to_route('dunning.index');
    }

    public function pdf(Request $request, string $notice, NoticePdf $pdf, AuditLog $audit): FileResponse
    {
        return self::file(DunningNotice::query()->findOrFail($notice), $pdf, $audit, $this->currentUser($request));
    }

    public function send(Request $request, string $notice, Dunning $dunning, OpenInvoices $invoices, Confirmation $confirmation): RedirectResponse
    {
        $model = DunningNotice::query()->findOrFail($notice);
        if (($ask = $this->look($request, [$model->company_id => $dunning->recipients($model)], $invoices, $confirmation)) !== null) {
            return $ask;
        }
        $dunning->send($model, $dunning->recipients($model), $this->currentUser($request), self::confirmed($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('dunning:toast.queued')]);

        return to_route('dunning.index');
    }

    /**
     * The invoice goes along with a reminder: an address that is new for the customer is looked at first, and who sends
     * there shows once more who they are, as for the invoice itself (S-1845).
     *
     * @param  array<string, list<string>>  $to
     */
    private function look(Request $request, array $to, OpenInvoices $invoices, Confirmation $confirmation): ?RedirectResponse
    {
        $new = $invoices->newRecipients($to);
        if ($new === []) {
            return null;
        }
        Inertia::flash('new_recipients', $new);

        return array_diff($new, array_map(mb_strtolower(...), self::confirmed($request))) === [] ? $confirmation->demand($request) : null;
    }

    // What follows is shared by the web routes and the API.

    /** @return list<string> */
    public static function confirmed(Request $request): array
    {
        $request->validate(['confirmed_recipients' => ['nullable', 'list', 'max:1000'], 'confirmed_recipients.*' => ['string', 'max:191']]);

        return Lists::strings($request->array('confirmed_recipients'));
    }

    /** @return list<DunningNotice> */
    public static function run(Request $request, Dunning $dunning, User $user): array
    {
        /** @var array{items: list<array{invoice_id: string, level_no: int|string}>, send?: bool} $data */
        $data = Validator::make($request->all(), [
            'items' => ['required', 'list', 'min:1', 'max:100'], 'items.*.invoice_id' => ['required', 'ulid', 'distinct'], 'items.*.level_no' => ['required', 'integer', 'between:1,5'], 'send' => ['sometimes', 'boolean'],
        ])->validate();

        return $dunning->issue(array_map(fn (array $i): array => ['invoice_id' => strtolower($i['invoice_id']), 'level_no' => (int) $i['level_no']], $data['items']), $request->boolean('send'), $user, self::confirmed($request));
    }

    public static function setHold(Request $request, string $invoice, Dunning $dunning, User $user): void
    {
        $request->validate(['reason' => ['required', 'string', 'max:500'], 'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$dunning->today()]]);
        $dunning->hold($invoice, $request->string('reason')->toString(), $request->filled('until') ? $request->string('until')->toString() : null, $user);
    }

    /** @return list<array<string, mixed>> */
    public static function overdue(Dunning $dunning, CompanyDirectory $companies): array
    {
        $rows = $dunning->overview();
        $names = $companies->names(array_values(array_unique(array_map(fn (array $r): string => $r['invoice']['company_id'], $rows))));

        return array_map(fn (array $r): array => [
            'invoice_id' => $r['invoice']['id'], 'number' => $r['invoice']['number'], 'company' => $names[$r['invoice']['company_id']] ?? '', 'due_date' => $r['invoice']['due_date'], 'overdue_days' => $r['overdue_days'],
            'open_minor' => $r['invoice']['open_minor'], 'currency' => $r['invoice']['currency'], 'last' => $r['last'], 'next' => $r['next'], 'next_on' => $r['next_on'], 'ready' => $r['ready'], 'hold' => $r['hold'], 'undelivered' => $r['undelivered'],
        ], $rows);
    }

    /** @return list<array<string, mixed>> the last 100 reminders with the state of their mails */
    public static function issued(CompanyDirectory $companies): array
    {
        $notices = DunningNotice::query()->orderByDesc('issued_on')->orderByDesc('id')->limit(100)->get(['id', 'tenant_id', 'company_id', 'invoice_number', 'level_no', 'issued_on', 'pay_until', 'currency', 'total_minor']);
        $names = $companies->names(array_values(array_unique($notices->map(fn (DunningNotice $n): string => $n->company_id)->all())));
        $mails = DunningDelivery::query()->whereIn('dunning_notice_id', $notices->pluck('id'))->orderBy('id')->get()->groupBy('dunning_notice_id');

        return array_values($notices->map(fn (DunningNotice $n): array => [
            ...$n->only(['id', 'level_no', 'currency', 'total_minor']), 'number' => $n->invoice_number, 'company' => $names[$n->company_id] ?? '', 'issued_on' => $n->issued_on->toDateString(), 'pay_until' => $n->pay_until->toDateString(),
            'mails' => array_values($mails->get($n->id)?->map(fn (DunningDelivery $d): array => ['recipient' => $d->recipient, 'status' => $d->status])->all() ?? []),
        ])->all());
    }

    public static function file(DunningNotice $notice, NoticePdf $pdf, AuditLog $audit, User $user): FileResponse
    {
        $file = $pdf->render($notice);
        $audit->record('dunning.downloaded', $notice, ['number' => $notice->invoice_number, 'level' => $notice->level_no], $user);

        return response($file, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.Numbers::fileName($notice->invoice_number)."-{$notice->level_no}.pdf\"", 'Cache-Control' => 'private, no-store']);
    }

    /**
     * @param  array<array-key, DunningLevel>  $levels
     * @return list<array<string, mixed>>
     */
    public static function describe(array $levels, Dunning $dunning, TenantContext $tenant): array
    {
        $currency = $tenant->current()->base_currency;

        return array_values(array_map(function (DunningLevel $l) use ($dunning, $currency): array {
            $texts = [];
            foreach (self::LANGUAGES as $locale) {
                $texts[$locale] = ['title' => $dunning->text($l, 'title', $locale), 'text' => $dunning->text($l, 'text', $locale)];
            }

            return [
                'days_after_due' => $l->days_after_due, 'pay_within_days' => $l->pay_within_days, 'fee' => Amount::decimal($l->fee_minor, $currency),
                'interest' => self::percent($l->interest_ppm), 'interest_private' => self::percent($l->private_interest_ppm), 'texts' => $texts,
            ];
        }, $levels));
    }

    /** Millionths as percent with the decimals it has. */
    public static function percent(int $ppm): string
    {
        return (string) BigDecimal::ofUnscaledValue($ppm, 4)->strippedOfTrailingZeros();
    }

    /** @return list<LevelData> */
    public static function input(Request $request, TenantContext $tenant): array
    {
        $languages = implode(',', self::LANGUAGES);
        /** @var array{levels: list<array{days_after_due: int|string, pay_within_days: int|string, fee: string, interest: string, interest_private?: string|null, texts?: array<string, array{title?: string|null, text?: string|null}>}>} $data */
        $data = Validator::make($request->all(), [
            'levels' => ['present', 'list', 'max:5'], 'levels.*.days_after_due' => ['required', 'integer', 'between:1,365'], 'levels.*.pay_within_days' => ['required', 'integer', 'between:1,90'],
            'levels.*.fee' => ['required', 'string', 'regex:/^\d{1,6}([.,]\d{1,3})?\z/'], 'levels.*.interest' => ['required', 'string', 'regex:/^\d{1,2}([.,]\d{1,4})?\z/'],
            // Left out: private customers pay no interest until somebody sets the rate that holds for them.
            'levels.*.interest_private' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,2}([.,]\d{1,4})?\z/'],
            'levels.*.texts' => ['sometimes', "array:{$languages}"], 'levels.*.texts.*' => ['array:title,text'], 'levels.*.texts.*.title' => ['nullable', 'string', 'max:120'], 'levels.*.texts.*.text' => ['nullable', 'string', 'max:2000'],
        ])->validate();
        $currency = $tenant->current()->base_currency;
        $ppm = fn (string $percent): int => BigDecimal::of(str_replace(',', '.', $percent))->multipliedBy(10_000)->toInt();
        $result = [];
        foreach ($data['levels'] as $i => $l) {
            try {
                $fee = Money::of(str_replace(',', '.', $l['fee']), $currency)->getMinorAmount()->toInt();
            } catch (MathException) {
                throw ValidationException::withMessages(["levels.{$i}.fee" => __('dunning:errors.fee')]);
            }
            $texts = [];
            foreach ($l['texts'] ?? [] as $locale => $parts) {
                $texts[$locale] = array_filter(['title' => trim($parts['title'] ?? ''), 'text' => trim($parts['text'] ?? '')], fn (string $t): bool => $t !== '');
            }
            $result[] = ['days_after_due' => (int) $l['days_after_due'], 'pay_within_days' => (int) $l['pay_within_days'], 'fee_minor' => $fee, 'interest_ppm' => $ppm($l['interest']), 'private_interest_ppm' => $ppm($l['interest_private'] ?? '0'), 'texts' => $texts];
        }

        return $result;
    }
}
