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
use Modules\Invoices\Contracts\DocumentBasis;
use Modules\Projects\Contracts\ProjectDirectory;
use Modules\Rates\Contracts\CurrencyRates;

/**
 * E-invoices of suppliers (PRD-INV-14): taken in unchanged, proposed for a
 * project, and after a person confirmed it a cost of its work packages.
 *
 * @phpstan-import-type Parsed from InvoiceReader
 *
 * @phpstan-type Share array{work_package_id: string, cost_category: string, amount_minor: int}
 * @phpstan-type Typed array{supplier: string, number: string, country: string|null, issue_date: string, due_date: string|null, currency: string, net_minor: int, tax_minor: int, gross_minor: int}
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
        private readonly DocumentBasis $basis,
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
                // Type and size first, so nothing else is ever read; kept only afterwards, as reading can end the process.
                $checked = $this->files->check($upload, 'incoming_invoices', $actor, 'file', true);
                $parsed = $this->reader->read($bytes);
                $file = $this->files->store($upload, 'incoming_invoices', $actor, 'file', $checked);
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
                    'cost_minor' => $this->cost($parsed['service_to'] ?? $parsed['issue_date'], $parsed['seller']['country'], $parsed['net_minor'], $parsed['gross_minor']),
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

    /**
     * An invoice on paper or in a plain PDF, typed in by a person (S-1748). Kept like one that was read, so
     * everything after it is the same. Its file has no fingerprint here: an entry with a mistake is rejected
     * and typed in again with the same file.
     *
     * @param  Typed  $typed
     * @param  bool  $confirmed  the person was told of the invoice with the same number and wants this one too
     */
    public function enter(array $typed, ?UploadedFile $upload, bool $confirmed, User $actor): IncomingInvoice
    {
        if ($typed['gross_minor'] !== $typed['net_minor'] + $typed['tax_minor']) {
            self::refuse('gross_minor', 'gross');
        }
        $companyId = $this->companies->find('', $typed['supplier']);
        $company = $companyId === null ? null : $this->companies->billing($companyId, $typed['issue_date']);
        $vat = self::normal((string) ($company['tax']['vat_id'] ?? ''));
        $party = ['name' => '', 'vat_id' => '', 'tax_number' => '', 'address' => '', 'country' => '', 'email' => '', 'iban' => ''];
        // What the person says, else the company in the list, else the own country: it decides whether the tax is a cost.
        $country = $typed['country'] ?? $company['tax']['country_code'] ?? $company['address']['country_code'] ?? $this->tenant->current()->country_code;
        /** @var Parsed $parsed */
        $parsed = [
            'syntax' => 'manual', 'profile' => '', 'kind' => 'invoice', 'number' => $typed['number'], 'issue_date' => $typed['issue_date'], 'due_date' => $typed['due_date'], 'service_from' => null, 'service_to' => null, 'currency' => $typed['currency'],
            'seller' => [...$party, 'name' => $typed['supplier'], 'vat_id' => $vat, 'country' => $country], 'buyer' => $party,
            'references' => ['buyer' => '', 'order' => '', 'contract' => '', 'project' => ''], 'notes' => [], 'terms' => '', 'lines' => [], 'taxes' => [],
            'lines_minor' => $typed['net_minor'], 'allowance_minor' => 0, 'charge_minor' => 0, 'net_minor' => $typed['net_minor'], 'tax_minor' => $typed['tax_minor'], 'gross_minor' => $typed['gross_minor'], 'paid_minor' => 0, 'due_minor' => $typed['gross_minor'],
        ];
        $content = CanonicalJson::encode($parsed);
        $invoice = new IncomingInvoice([
            'syntax' => 'manual', 'kind' => 'invoice', 'number' => $typed['number'], 'supplier_name' => $typed['supplier'], 'supplier_key' => $vat !== '' ? $vat : mb_strtolower($typed['supplier']), 'supplier_company_id' => $companyId,
            'issue_date' => $typed['issue_date'], 'due_date' => $typed['due_date'], 'currency' => $typed['currency'], 'net_minor' => $typed['net_minor'], 'tax_minor' => $typed['tax_minor'], 'gross_minor' => $typed['gross_minor'],
            'cost_minor' => $this->cost($typed['issue_date'], $country, $typed['net_minor'], $typed['gross_minor']), 'content' => $content, 'content_hash' => hash('sha256', $content),
            'problems' => $typed['due_date'] === null ? ['due_date'] : [], 'status' => 'received', 'received_by' => $actor->id,
        ]);
        $twin = SameBill::copies($invoice)[0] ?? null;
        if ($twin !== null && ! $confirmed) {
            throw ValidationException::withMessages(['twin' => __('einvoice_inbound:errors.twin', ['number' => $twin->number, 'supplier' => $twin->supplier_name])]);
        }
        // Stored before the transaction: a refused file keeps the audit entry the store writes for it.
        $file = $upload === null ? null : $this->files->store($upload, 'receipts', $actor, 'file');

        return DB::transaction(function () use ($invoice, $file, $twin, $actor): IncomingInvoice {
            $invoice->fill(['file_id' => $file?->id])->save();
            $this->audit->record('einvoice_inbound.received', $invoice, ['number' => $invoice->number, 'gross_minor' => $invoice->gross_minor, 'currency' => $invoice->currency, 'source' => 'manual', ...($twin === null ? [] : ['twin' => $twin->id])], $actor);

            return $invoice;
        });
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

    /**
     * What another VAT status from a day on (S-1787) makes of the costs: tax that can be deducted is none.
     *
     * @return list<string> numbers of the invoices already booked on projects whose cost is another one then
     */
    public function recount(string $from, string $status, ?User $actor): array
    {
        $booked = [];
        foreach (IncomingInvoice::query()->where('tax_minor', '!=', 0)->orderBy('id')->lazy() as $invoice) {
            $content = json_decode($invoice->content, true);
            $day = is_array($content) && is_string($content['service_to'] ?? null) ? $content['service_to'] : $invoice->issue_date->toDateString();
            $country = is_array($content) && is_array($content['seller'] ?? null) && is_string($content['seller']['country'] ?? null) ? $content['seller']['country'] : '';
            $cost = $this->cost($day, $country, $invoice->net_minor, $invoice->gross_minor, $status);
            if ($day < $from || $cost === $invoice->cost_minor) {
                continue;
            }
            if ($invoice->status === 'assigned') {
                $booked[] = $invoice->number;
            }
            if ($actor !== null) {
                $this->audit->record('einvoice_inbound.cost_changed', $invoice, ['number' => $invoice->number, 'from' => $invoice->cost_minor, 'to' => $cost], $actor);
                $invoice->update(['cost_minor' => $cost]);
            }
        }

        return $booked;
    }

    /** Not an invoice for the company, or a wrong one. The file stays. */
    public function reject(IncomingInvoice $invoice, string $reason, User $actor): void
    {
        DB::transaction(function () use ($invoice, $reason, $actor): void {
            $locked = IncomingInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'rejected') {
                self::refuse('invoice', 'rejected');
            }
            // Marking paid holds the same lock until it commits, and this is the first plain read of the transaction:
            // it sees every payment made before the lock. A locking read would hold the gap of a payment that is not
            // there on MySQL, and wait for the audit log while the marking of others waits for that gap.
            if ($locked->payment()->exists()) {
                self::refuse('reason', 'paid');
            }
            $locked->allocations()->delete();
            // It counts no longer, so the expense it stood for does again (S-1833).
            SameCost::query()->where('incoming_invoice_id', $locked->id)->where('same', true)->delete();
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

    /** Without input tax deduction the tax is a cost as well, and so are the tax of another country and the sales tax of the United States, which nobody gives back. The VAT status of the company on the day of the service counts, or of the invoice where it names none. */
    private function cost(string $day, string $country, int $net, int $gross, ?string $status = null): int
    {
        return ($status ?? $this->basis->seller($day)['vat_status']) === 'registered' && $country === $this->tenant->current()->country_code && $country !== 'US' ? $net : $gross;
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
