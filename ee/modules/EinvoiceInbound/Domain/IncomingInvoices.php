<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

namespace Modules\EinvoiceInbound\Domain;

use App\Audit\AuditLog;
use App\Audit\CanonicalJson;
use App\Domain\Money\Amount;
use App\Files\FileStore;
use App\Files\ScanRefused;
use App\Models\User;
use App\Settings\Settings;
use App\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Crm\Contracts\CompanyDirectory;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Contracts\CurrencyRates;

/**
 * E-invoices of suppliers (PRD-INV-14): taken in unchanged, proposed for a
 * project, and after a person confirmed it a cost of its work packages.
 *
 * @phpstan-type Share array{work_package_id: string, cost_category: string, amount_minor: int}
 */
final class IncomingInvoices
{
    public const array CATEGORIES = ['subcontractor', 'license', 'hardware', 'travel', 'other'];

    public function __construct(
        private readonly InvoiceReader $reader,
        private readonly FileStore $files,
        private readonly CompanyDirectory $companies,
        private readonly ProjectDirectory $projects,
        private readonly CurrencyRates $rates,
        private readonly Settings $settings,
        private readonly TenantContext $tenant,
        private readonly AuditLog $audit,
    ) {}

    /** @param string|null $sender who mailed it, as the mail claims; null for an upload */
    public function receive(UploadedFile $upload, User $actor, ?string $sender = null): IncomingInvoice
    {
        $bytes = (string) file_get_contents((string) $upload->getRealPath());
        $hash = hash('sha256', $bytes);
        if (IncomingInvoice::query()->where('original_sha256', $hash)->exists()) {
            self::refuse('file', 'duplicate');
        }
        try {
            return DB::transaction(function () use ($upload, $actor, $sender, $bytes, $hash): IncomingInvoice {
                // Type and size first, so nothing else is ever read.
                $file = $this->files->store($upload, 'incoming_invoices', $actor, 'file');
                $parsed = $this->reader->read($bytes);
                $vat = self::normal($parsed['seller']['vat_id']);
                $own = $this->setting('vat_id');
                $theirs = self::normal($parsed['buyer']['vat_id']);
                $content = CanonicalJson::encode($parsed);
                $invoice = IncomingInvoice::query()->create([
                    'file_id' => $file->id, 'original_sha256' => $hash, 'syntax' => $parsed['syntax'], 'kind' => $parsed['kind'], 'number' => $parsed['number'],
                    'supplier_name' => $parsed['seller']['name'], 'supplier_key' => $vat !== '' ? $vat : mb_strtolower($parsed['seller']['name']),
                    'supplier_company_id' => $this->companies->find($vat, $parsed['seller']['name']),
                    'issue_date' => $parsed['issue_date'], 'due_date' => $parsed['due_date'], 'currency' => $parsed['currency'],
                    'net_minor' => $parsed['net_minor'], 'tax_minor' => $parsed['tax_minor'], 'gross_minor' => $parsed['gross_minor'],
                    // Without input tax deduction the tax is a cost as well, and so is the tax of another country.
                    'cost_minor' => $this->setting('vat_status') === 'registered' && $parsed['seller']['country'] === $this->tenant->current()->country_code ? $parsed['net_minor'] : $parsed['gross_minor'],
                    'content' => $content, 'content_hash' => hash('sha256', $content),
                    'problems' => [...InvoiceReader::problems($parsed), ...($own !== '' && $theirs !== '' && $own !== $theirs ? ['buyer'] : [])],
                    'status' => 'received', 'received_by' => $actor->id, 'sender' => $sender,
                ]);
                $this->audit->record('einvoice_inbound.received', $invoice, ['number' => $invoice->number, 'hash' => $hash, 'gross_minor' => $invoice->gross_minor, 'currency' => $invoice->currency, 'source' => $sender === null ? 'upload' : 'mail'], $actor);

                return $invoice;
            });
        } catch (ScanRefused $refused) {
            // The entry of the file store went with the rolled back transaction: it is written again outside of it.
            $this->audit->record('files.refused', null, ['context' => 'incoming_invoices', 'reason' => $refused->reason, 'source' => $sender === null ? 'upload' : 'mail'], $actor);

            throw $refused;
        } catch (Unreadable $e) {
            self::refuse('file', $e->getMessage());
        } catch (UniqueConstraintViolationException) {
            self::refuse('file', 'duplicate');
        }
    }

    /** Another invoice of the supplier with this number that was not rejected. */
    public function twin(IncomingInvoice $invoice): ?IncomingInvoice
    {
        return IncomingInvoice::query()->whereKeyNot($invoice->id)->where('supplier_key', $invoice->supplier_key)->where('number', $invoice->number)->where('status', '!=', 'rejected')->orderBy('id')->first();
    }

    /**
     * What a person most likely chooses: the project named on the invoice, else
     * what was chosen for this supplier last time. Never more than a proposal.
     *
     * @return list<Share>
     */
    public function proposal(IncomingInvoice $invoice): array
    {
        $last = IncomingAllocation::query()->whereHas('invoice', fn ($q) => $q->where('supplier_key', $invoice->supplier_key)->where('status', 'assigned'))->latest('id')->first();
        $category = $last->cost_category ?? 'subcontractor';
        $active = [];
        foreach ($this->projects->active() as $project) {
            $active[$project['id']] = $project;
        }
        $outline = $this->projects->outline(array_keys($active));
        $named = array_map(self::normal(...), array_filter($invoice->parsed()['references'], fn (string $r): bool => $r !== ''));
        foreach ($outline as $id => $project) {
            $numbers = array_map(self::normal(...), [$active[$id]['number'] ?? '', ...array_column($project['contracts'], 'number')]);
            if ($project['packages'] !== [] && array_intersect($named, array_filter($numbers, fn (string $n): bool => $n !== '')) !== []) {
                $same = $last !== null && $last->project_id === $id && in_array($last->work_package_id, array_column($project['packages'], 'id'), true);

                return [['work_package_id' => $same ? $last->work_package_id : $project['packages'][0]['id'], 'cost_category' => $category, 'amount_minor' => $invoice->cost_minor]];
            }
        }

        return $last !== null && isset($active[$last->project_id]) ? [['work_package_id' => $last->work_package_id, 'cost_category' => $category, 'amount_minor' => $invoice->cost_minor]] : [];
    }

    /**
     * Book the invoice as a cost of work packages. What is left over belongs to
     * no project. May be done again as long as it is needed, also after the
     * invoice was rejected by mistake.
     *
     * @param  list<Share>  $shares
     */
    public function assign(IncomingInvoice $invoice, ?string $supplierId, array $shares, User $actor): IncomingInvoice
    {
        return DB::transaction(function () use ($invoice, $supplierId, $shares, $actor): IncomingInvoice {
            $locked = IncomingInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $total = array_sum(array_column($shares, 'amount_minor'));
            foreach ($shares as $share) {
                // A credit note lowers costs, an invoice raises them.
                if ($share['amount_minor'] === 0 || ($share['amount_minor'] < 0) !== ($locked->cost_minor < 0)) {
                    self::refuse('allocations', 'sign');
                }
            }
            if (abs($total) > abs($locked->cost_minor)) {
                self::refuse('allocations', 'too_much');
            }
            $packages = $this->projects->workPackages(array_column($shares, 'work_package_id'));
            $projects = $this->projects->projects(array_values(array_unique(array_column($packages, 'project_id'))));
            $before = $locked->allocations()->get()->map(fn (IncomingAllocation $a): array => $a->only(['work_package_id', 'cost_category', 'amount_minor']))->all();
            $locked->allocations()->delete();
            $byCurrency = [];
            foreach ($shares as $i => $share) {
                $package = $packages[$share['work_package_id']] ?? null;
                $project = $package === null ? null : ($projects[$package['project_id']] ?? null);
                if ($project === null) {
                    self::refuse('allocations', 'package');
                }
                $byCurrency[$project['currency']][$i] = ['project' => $project['id'], 'minor' => $share['amount_minor']];
            }
            foreach ($byCurrency as $currency => $parts) {
                $converted = $this->converted(array_column($parts, 'minor'), $locked->currency, $currency, $locked->issue_date->toDateString());
                foreach (array_keys($parts) as $n => $i) {
                    IncomingAllocation::query()->create(['incoming_invoice_id' => $locked->id, 'project_id' => $parts[$i]['project'], ...$shares[$i], 'project_amount_minor' => $converted[$n], 'project_currency' => $currency]);
                }
            }
            $locked->update(['supplier_company_id' => $supplierId, 'status' => 'assigned', 'reason' => null, 'decided_by' => $actor->id]);
            $this->audit->record('einvoice_inbound.assigned', $locked, ['number' => $locked->number, 'supplier' => $supplierId, 'allocations' => $shares, ...($before === [] ? [] : ['before' => $before])], $actor);

            return $locked;
        }, 3);
    }

    /** Not an invoice for the company, or a wrong one. The file stays. */
    public function reject(IncomingInvoice $invoice, string $reason, User $actor): void
    {
        DB::transaction(function () use ($invoice, $reason, $actor): void {
            $locked = IncomingInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'rejected') {
                self::refuse('invoice', 'rejected');
            }
            $locked->allocations()->delete();
            $locked->update(['status' => 'rejected', 'reason' => $reason, 'decided_by' => $actor->id]);
            $this->audit->record('einvoice_inbound.rejected', $locked, ['number' => $locked->number], $actor);
        }, 3);
    }

    /**
     * Parts in another currency that add up to their sum converted once.
     *
     * @param  list<int>  $minor
     * @return list<int>
     */
    private function converted(array $minor, string $from, string $to, string $date): array
    {
        if ($from === $to) {
            return $minor;
        }
        $rate = $this->rates->on($from, $to, $date);
        if ($rate === null) {
            throw ValidationException::withMessages(['allocations' => __('einvoice_inbound:errors.no_rate', ['from' => $from, 'to' => $to])]);
        }

        return array_values(Amount::convertParts($minor, $from, $to, (string) $rate));
    }

    private function setting(string $name): string
    {
        $value = $this->settings->get("invoices.{$name}");

        return is_string($value) ? ($name === 'vat_id' ? self::normal($value) : $value) : '';
    }

    private static function normal(string $value): string
    {
        return strtoupper((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $value));
    }

    private static function refuse(string $field, string $why): never
    {
        throw ValidationException::withMessages([$field => __("einvoice_inbound:errors.{$why}")]);
    }
}
