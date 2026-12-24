<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Modules\Bank\Console;

use App\Doctor\CheckResults;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Bank\Domain\CashBook;

/** The nightly check of the cash book (BL-167): no number is missing and no sealed month changed. */
final class CheckCash extends Command
{
    public const string RESULT_KEY = 'bank.cash_check';

    protected $signature = 'projektrack:cash:check';

    protected $description = 'Check the cash book for missing numbers and for changed sealed months';

    public function handle(TenantContext $context, CheckResults $results): int
    {
        $failures = 0;
        foreach (Tenant::query()->orderBy('slug')->get() as $tenant) {
            $failures += $context->run($tenant, function (Tenant $tenant): int {
                $problems = app(CashBook::class)->problems();
                foreach ($problems as $problem) {
                    $this->error(__("bank:check.{$problem['problem']}", ['tenant' => $tenant->slug, 'number' => $problem['number']]));
                }
                $this->line(__('bank:check.done', ['tenant' => $tenant->slug, 'failed' => count($problems)]));

                return count($problems);
            });
        }
        $results->put(self::RESULT_KEY, ['failed' => $failures]);
        if ($failures > 0) {
            Log::critical('The cash book failed the check', ['failed' => $failures]);
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
