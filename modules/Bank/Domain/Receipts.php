<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Domain;

use App\Audit\AuditLog;
use App\Files\FileStore;
use App\Models\StoredFile;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/** Receipts beside the payments they explain (S-1732). */
final class Receipts
{
    public function __construct(
        private readonly FileStore $files,
        private readonly AuditLog $audit,
    ) {}

    public function add(BankTransaction $transaction, UploadedFile $upload, User $actor): BankReceipt
    {
        // Stored before the transaction: a refused file keeps the audit entry the store writes for it.
        $file = $this->files->store($upload, 'receipts', $actor, 'receipt');

        return DB::transaction(function () use ($transaction, $file, $actor): BankReceipt {
            $receipt = BankReceipt::query()->create(['transaction_id' => $transaction->id, 'file_id' => $file->id, 'added_by' => $actor->id]);
            // Ids only: a file name can say who was paid.
            $this->audit->record('bank.receipt_added', $receipt, ['transaction' => $transaction->id], $actor);

            return $receipt;
        }, 3);
    }

    /**
     * @param  list<string>  $transactionIds
     * @return array<string, list<array{id: string, name: string}>> by transaction, in the order they came
     */
    public function of(array $transactionIds): array
    {
        $receipts = BankReceipt::query()->whereIn('transaction_id', $transactionIds)->orderBy('id')->get();
        $names = StoredFile::query()->whereIn('id', $receipts->pluck('file_id'))->pluck('original_name', 'id');
        $of = [];
        foreach ($receipts as $r) {
            $name = $names[$r->file_id] ?? '';
            $of[$r->transaction_id][] = ['id' => $r->id, 'name' => is_string($name) ? $name : ''];
        }

        return $of;
    }

    /** The file of a receipt; who takes it is noted, ids only. */
    public function file(BankReceipt $receipt, User $by): StoredFile
    {
        $file = StoredFile::query()->findOrFail($receipt->file_id);
        $this->audit->record('bank.receipt_downloaded', $receipt, ['transaction' => $receipt->transaction_id], $by);

        return $file;
    }
}
