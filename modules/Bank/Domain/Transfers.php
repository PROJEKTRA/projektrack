<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Domain\Money\Amount;
use App\I18n\TenantLanguages;
use App\Models\AuditEntry;
use App\Models\User;
use App\Support\Iban;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Expenses\Contracts\ExpensePayables;

/**
 * The transfer file for what the company owes people (S-1730): a SEPA credit transfer (pain.001) for an EUR account,
 * a plain list (CSV) for any other. The system sends no money and marks nothing paid: the person uploads the file at the
 * bank, and the expenses stay open until the payment is seen in the statement. The amounts are asked of expenses again
 * when the file is made, never taken from the browser.
 *
 * @phpstan-import-type Payable from ExpensePayables
 */
class Transfers
{
    /** Most transfers in one file. */
    public const int MAX = 500;

    /** Countries whose accounts a SEPA credit transfer reaches. */
    public function __construct(private readonly ExpensePayables $payables, private readonly AuditLog $audit, private readonly TenantContext $tenant) {}

    /**
     * What can and cannot go into a file of the account: the people with something open in the currency of the account,
     * with whether their account is known. No IBAN leaves here. "filed_on" is the day of the latest transfer file that
     * already held one of the open expenses of the person: a warning on the screen, never a block.
     *
     * @return array{ready: list<array{user_id: string, name: string, amount_minor: int, count: int, changed: bool, filed_on: string|null}>, missing: list<array{user_id: string, name: string, amount_minor: int, count: int, changed: bool, filed_on: string|null}>}
     */
    public function plan(BankAccount $account, User $by): array
    {
        $ready = $missing = [];
        $files = $this->files($account->currency);
        foreach ($this->payables->open($by) as $p) {
            if ($p['currency'] !== $account->currency || $p['amount_minor'] <= 0) {
                continue;
            }
            $row = ['user_id' => $p['user_id'], 'name' => $p['name'], 'amount_minor' => $p['amount_minor'], 'count' => $p['count'], 'changed' => $p['changed'], 'filed_on' => $this->filedOn($files, $p['user_id'], $p['since'])];
            if ($p['iban'] === null || ($account->currency === 'EUR' && ! in_array($p['country'], Iban::SEPA, true))) {
                $missing[] = $row;
            } else {
                $ready[] = $row;
            }
        }

        return ['ready' => $ready, 'missing' => $missing];
    }

    /**
     * The transfer files of this currency as the audit log holds them, newest first. No table of its own.
     *
     * shortcut: only the latest 200 files are read; keep the files in a table once older ones have to be found.
     *
     * @return list<array{at: CarbonImmutable, users: list<mixed>}>
     */
    private function files(string $currency): array
    {
        $files = [];
        foreach (AuditEntry::query()->where('action', 'bank.transfer_file_made')->orderByDesc('seq')->limit(200)->get() as $entry) {
            $data = $entry->contextData();
            if (($data['currency'] ?? null) === $currency && is_array($data['people'] ?? null)) {
                $files[] = ['at' => CarbonImmutable::parse($entry->occurred_at, 'UTC'), 'users' => array_column($data['people'], 'user')];
            }
        }

        return $files;
    }

    /** @param list<array{at: CarbonImmutable, users: list<mixed>}> $files */
    private function filedOn(array $files, string $userId, ?string $since): ?string
    {
        foreach ($files as $file) {
            if ($since !== null && $file['at']->greaterThanOrEqualTo(CarbonImmutable::parse($since)) && in_array($userId, $file['users'], true)) {
                return $file['at']->setTimezone($this->tenant->current()->timezone)->toDateString();
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $userIds  the people to pay; those without an account or with nothing open in the currency are left out
     * @param  bool  $again  the person has seen that someone chosen is in an earlier file already
     * @return array{content: string, filename: string, mime: string, count: int, total_minor: int}
     */
    public function make(BankAccount $account, array $userIds, string $executionDate, User $by, bool $again = false): array
    {
        $own = $account->iban();
        if ($own === null) {
            throw ValidationException::withMessages(['account' => __('bank:transfer.no_iban')]);
        }
        $today = now($this->tenant->current()->timezone)->toDateString();
        if ($executionDate < $today || $executionDate > now($this->tenant->current()->timezone)->addDays(60)->toDateString()) {
            throw ValidationException::withMessages(['execution_date' => __('bank:transfer.date_invalid')]);
        }
        $rows = array_values(array_filter($this->payables->open($by, true), fn (array $p): bool => in_array($p['user_id'], $userIds, true) && $p['currency'] === $account->currency && $p['iban'] !== null && $p['iban'] !== '' && $p['amount_minor'] > 0 && ($account->currency !== 'EUR' || in_array($p['country'], Iban::SEPA, true))));
        if ($rows === []) {
            throw ValidationException::withMessages(['user_ids' => __('bank:transfer.none')]);
        }
        if (count($rows) > self::MAX) {
            throw ValidationException::withMessages(['user_ids' => __('bank:transfer.too_many', ['count' => self::MAX])]);
        }
        $files = $again ? [] : $this->files($account->currency);
        foreach ($rows as $p) {
            if ($this->filedOn($files, $p['user_id'], $p['since']) !== null) {
                throw ValidationException::withMessages(['user_ids' => __('bank:transfer.again')]);
            }
        }
        $total = array_sum(array_column($rows, 'amount_minor'));
        $sepa = $account->currency === 'EUR';
        $stamp = now('UTC');
        $id = 'PR'.$stamp->format('YmdHis').strtoupper(Str::random(6));
        $content = $sepa ? $this->pain001($id, $stamp->format('Y-m-d\TH:i:s'), $executionDate, $own, $rows, $total) : $this->csv($rows, $account->currency);
        $this->audit->record('bank.transfer_file_made', $account, ['format' => $sepa ? 'pain.001' : 'csv', 'count' => count($rows), 'total_minor' => $total, 'currency' => $account->currency, 'execution_date' => $executionDate, 'message' => $id, 'people' => array_map(fn (array $p): array => ['user' => $p['user_id'], 'account_end' => substr((string) $p['iban'], -4)], $rows), 'sha256' => hash('sha256', $content)], $by);

        return ['content' => $content, 'filename' => strtolower($id).($sepa ? '.xml' : '.csv'), 'mime' => $sepa ? 'application/xml' : 'text/csv', 'count' => count($rows), 'total_minor' => $total];
    }

    /** @param list<Payable> $rows */
    private function pain001(string $id, string $created, string $on, string $debtorIban, array $rows, int $total): string
    {
        $company = self::name($this->tenant->current()->name);
        $sum = Amount::decimal($total, 'EUR');
        $n = count($rows);
        $out = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.03"><CstmrCdtTrfInitn>'
            ."<GrpHdr><MsgId>{$id}</MsgId><CreDtTm>{$created}</CreDtTm><NbOfTxs>{$n}</NbOfTxs><CtrlSum>{$sum}</CtrlSum><InitgPty><Nm>{$company}</Nm></InitgPty></GrpHdr>"
            ."<PmtInf><PmtInfId>{$id}-1</PmtInfId><PmtMtd>TRF</PmtMtd><BtchBookg>false</BtchBookg><NbOfTxs>{$n}</NbOfTxs><CtrlSum>{$sum}</CtrlSum><PmtTpInf><SvcLvl><Cd>SEPA</Cd></SvcLvl></PmtTpInf><ReqdExctnDt>{$on}</ReqdExctnDt>"
            ."<Dbtr><Nm>{$company}</Nm></Dbtr><DbtrAcct><Id><IBAN>{$debtorIban}</IBAN></Id></DbtrAcct><DbtrAgt><FinInstnId><Othr><Id>NOTPROVIDED</Id></Othr></FinInstnId></DbtrAgt><ChrgBr>SLEV</ChrgBr>";
        foreach ($rows as $i => $p) {
            $name = self::name($p['holder'] ?? $p['name']);
            $amount = Amount::decimal($p['amount_minor'], 'EUR');
            $out .= '<CdtTrfTxInf><PmtId><EndToEndId>'.$id.'-'.($i + 1)."</EndToEndId></PmtId><Amt><InstdAmt Ccy=\"EUR\">{$amount}</InstdAmt></Amt>"
                ."<Cdtr><Nm>{$name}</Nm></Cdtr><CdtrAcct><Id><IBAN>{$p['iban']}</IBAN></Id></CdtrAcct><RmtInf><Ustrd>".self::name(__('bank:transfer.reference', [], app(TenantLanguages::class)->official())).'</Ustrd></RmtInf></CdtTrfTxInf>';
        }

        return $out.'</PmtInf></CstmrCdtTrfInitn></Document>'."\n";
    }

    /** @param list<Payable> $rows */
    private function csv(array $rows, string $currency): string
    {
        $handle = fopen('php://memory', 'w+') ?: throw new \RuntimeException('No memory stream.');
        fputcsv($handle, ['name', 'iban', 'amount', 'currency', 'reference'], ';', '"', '');
        foreach ($rows as $p) {
            // A name that starts like a formula is not one in a spreadsheet.
            $name = ltrim($p['holder'] ?? $p['name']);
            fputcsv($handle, [preg_match('/^[=+\-@\t\r]/', $name) === 1 ? "'".$name : $name, $p['iban'], Amount::decimal($p['amount_minor'], $currency), $currency, __('bank:transfer.reference', [], app(TenantLanguages::class)->official())], ';', '"', '');
        }
        rewind($handle);

        return (string) stream_get_contents($handle);
    }

    /** The characters banks accept in a name or a text of a SEPA file, at most 70. */
    private static function name(string $text): string
    {
        $plain = preg_replace('/[^A-Za-z0-9\/\-?:().,\'+ ]/', ' ', Str::ascii($text)) ?? '';
        $name = ltrim(trim(mb_substr(preg_replace('/\s+/', ' ', $plain) ?? '', 0, 70)), '/');

        return htmlspecialchars($name === '' ? 'Payee' : $name, ENT_XML1);
    }
}
