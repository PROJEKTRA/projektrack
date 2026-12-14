<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Invoices\Domain\Invoice;
use Modules\Invoices\Domain\InvoiceDoc;
use Modules\Invoices\Domain\InvoicePdf;
use Modules\Invoices\Domain\Invoices;
use Modules\Invoices\Domain\Originals;
use Modules\Quotes\Domain\Quote;
use Modules\Quotes\Domain\Quotes;

// The data of the old release after the update: documents still open, open work
// can be finished. Run from the repository root by run.sh.
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel would print an uncaught error and still exit with 0.
set_exception_handler(function (Throwable $e): never {
    fwrite(STDERR, $e.PHP_EOL);
    exit(1);
});

$failed = 0;
function check(string $name, bool $ok): void
{
    global $failed;
    $failed += $ok ? 0 : 1;
    echo ($ok ? 'ok    ' : 'FAIL  ').$name."\n";
}

$tenant = Tenant::query()->where('slug', 'e2e-company')->firstOrFail();
app(TenantContext::class)->run($tenant, function (): void {
    $user = User::query()->where('email', 'e2e-seed@example.test')->firstOrFail();
    $invoices = app(Invoices::class);
    $quotes = app(Quotes::class);

    $issued = Invoice::query()->whereNotNull('number')->firstOrFail();
    check('issued invoice keeps its amount', $issued->gross_minor === 35096);
    check('issued invoice: original PDF', str_starts_with(app(Originals::class)->pdf($issued, $user), '%PDF'));
    check('issued invoice: PDF of this code', str_starts_with(app(InvoicePdf::class)->render($issued), '%PDF'));
    check('issued invoice: Word file', str_starts_with(app(InvoiceDoc::class)->render($issued), 'PK'));

    $final = $invoices->finalizeUnseen(Invoice::query()->whereNull('number')->firstOrFail(), $user);
    check('open draft is issued with the same amount', $final->number !== null && $final->gross_minor === 35096);

    $accepted = Quote::query()->orderByDesc('number')->firstOrFail();
    $id = $quotes->toInvoice($accepted, $user);
    $made = $invoices->finalizeUnseen(Invoice::query()->findOrFail($id), $user);
    check('quote accepted before is invoiced with its amounts', $made->net_minor === 100000 && $made->gross_minor === 117000);
    try {
        $again = $quotes->toInvoice($accepted->refresh(), $user) !== $id;
    } catch (ValidationException) {
        $again = false;
    }
    check('the same quote is not invoiced twice', ! $again);

    $sent = Quote::query()->orderBy('number')->firstOrFail();
    check('quote sent before can be accepted', $quotes->decide($sent->latest(), true, [], 'Buyer', null, $quotes->today(), $user)->status === 'accepted');

    check('the new right reached the system roles', DB::table('role_permissions')->where('permission_key', 'crm.prospects.create')->exists());
});

exit($failed === 0 ? 0 : 1);
