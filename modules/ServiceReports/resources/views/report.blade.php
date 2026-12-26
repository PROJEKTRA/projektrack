{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
<style>
    body { font-size: 9pt; color: #000d0e; } h1 { font-size: 16pt; color: #0e285c; margin: 0 0 4mm; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 6mm; } th { background: #eef2f7; } th, td { padding: 1.4mm 1.6mm; border-bottom: 0.2mm solid #cccccc; vertical-align: top; text-align: start; }
    .num { text-align: {{ $end }}; white-space: nowrap; } .sign td { border: 0; padding-top: 18mm; width: 50%; }
</style>
{{-- The design of the company (S-1704): colors, size, header line, logo and its footer on every page. --}}
@if ($design !== null)
<style>h1 { color: {{ $colors['text_accent'] }}; } th { background: {{ $colors['accent'] }}; color: {{ $colors['on_accent'] }}; }@if (isset($design['size'])) body { font-size: {{ (int) $design['size'] }}pt; }@endif</style>
@if ($seller !== null)
@include(\Modules\Invoices\Contracts\DocumentBasis::FOOTER, ['i' => ['seller' => $seller], 'sellerPlace' => \App\I18n\UsStates::place($seller['postal_code'], $seller['city'], $seller['region'], $seller['country'])])
@endif
@if (isset($design['header_line']))<div style="text-align: center; font-size: 7.5pt; color: #4b5563; margin-bottom: 3mm">{!! implode('<br>', array_map(static fn (string $line): string => (string) $bidi($line), explode("\n", $design['header_line']))) !!}</div>@endif
@endif
@if (is_string($logo ?? null) && (isset($design['logo_position']) || isset($design['logo_height'])))<div style="text-align: {{ ['center' => 'center', 'end' => $end][$design['logo_position'] ?? ''] ?? ($end === 'right' ? 'left' : 'right') }}"><img src="{{ $logo }}" alt="" style="height: {{ (int) ($design['logo_height'] ?? 14) }}mm; margin-bottom: 4mm"></div>
@elseif (is_string($logo ?? null))<img src="{{ $logo }}" alt="" style="height: 14mm; margin-bottom: 4mm"><br>@endif
<h1>{{ $t('service_reports:document.title') }} {{ $bidi($r['number']) }}</h1>
<table>
    <tr><td>{{ $t('service_reports:document.from') }}</td><td>{{ $bidi($r['seller']) }}</td>@if (($r['scope']['kind'] ?? null) !== 'person')<td>{{ $t('service_reports:document.customer') }}</td><td>{{ $bidi($r['company']) }}</td>@else<td colspan="2"><strong>{{ $t('service_reports:document.internal') }}</strong></td>@endif</tr>
    <tr>@if ($r['project'] !== '')<td>{{ $t('service_reports:document.project') }}</td><td>{{ $bidi($r['project']) }}</td>@else<td>{{ $t('service_reports:document.project') }}</td><td>{{ $bidi(implode(', ', array_keys($r['totals']['project'] ?? []))) }}</td>@endif<td>{{ $t('service_reports:document.period') }}</td><td>{{ $bidi($format->day($r['from']).' - '.$format->day($r['to'])) }}</td></tr>
    {{-- The preset of the report and its contracts (S-0953), without their budget (BL-124). Reports sealed before have neither. --}}
    @if (in_array($r['scope']['kind'] ?? null, ['work_package', 'user', 'person'], true) && $r['scope']['name'] !== '')
    <tr><td>{{ $t($r['scope']['kind'] !== 'work_package' ? 'service_reports:column.user' : 'service_reports:column.package') }}</td><td>{{ $bidi($r['scope']['name']) }}</td><td></td><td></td></tr>
    @endif
    @foreach ($r['contracts'] ?? [] as $contract)
    <tr><td>{{ $t('service_reports:document.contract') }}</td><td>{{ $bidi($contract['number']) }}</td><td></td><td></td></tr>
    @endforeach
</table>
{{-- Many rows go into several tables, one below the other with the same columns: the PDF library keeps a table in memory until it ends. --}}
@php($columns = \Modules\ServiceReports\Domain\ReportLook::columns($r))
@php($group = \Modules\ServiceReports\Domain\ReportLook::of($r)['group'])
{{-- What the rows are grouped by stands above them (S-1840). --}}
@php($shown = array_values(array_diff($columns, [$group])))
@php($share = ['user' => '16%', 'package' => '20%', 'role' => '14%', 'category' => '14%'])
@php($parts = array_chunk(\Modules\ServiceReports\Domain\ReportLook::rows($r), 250))
@php($width = fn (string $share): string => count($parts) > 1 ? ' style="width: '.$share.'"' : '')
@foreach ($parts as $part)
<table style="margin-bottom: {{ $loop->last ? '6mm' : '0' }}">
    <thead><tr><th{!! $width('13%') !!}>{{ $t('service_reports:column.date') }}</th>@foreach ($shown as $c)<th{!! $width($share[$c]) !!}>{{ $t("service_reports:column.{$c}") }}</th>@endforeach<th>{{ $t('service_reports:column.description') }}</th><th class="num"{!! $width('9%') !!}>{{ $t('service_reports:column.hours') }}</th>@if ($amounts)<th class="num"{!! $width('10%') !!}>{{ $t('service_reports:column.rate') }}</th><th class="num"{!! $width('13%') !!}>{{ $t('service_reports:column.amount') }}</th>@endif</tr></thead>
    <tbody>
    @foreach ($part as $line)
        @if (isset($line['heading']))<tr style="page-break-after: avoid"><td colspan="{{ count($shown) + 2 }}"><strong>{{ $bidi($line['heading']) }}</strong></td><td class="num"><strong>{{ $bidi($hours($line['minutes'])) }}</strong></td>@if ($amounts)<td></td><td></td>@endif</tr>@continue @endif
        <tr><td>{{ $bidi($format->day($line['date'])) }}</td>@foreach ($shown as $c)<td>{{ $bidi($line[$c] ?? '') }}</td>@endforeach<td>@if ($line['correction']){{ $t('service_reports:document.correction') }} @endif{{ $bidi($line['description']) }}</td><td class="num">{{ $bidi($hours($line['minutes'])) }}</td>@if ($amounts)<td class="num">{{ $line['rate'] === null ? '' : $bidi($decimal($line['rate'])) }}</td><td class="num">{{ $line['amount_minor'] === null ? '' : $bidi($format->money($line['amount_minor'], $line['currency'])) }}</td>@endif</tr>
    @endforeach
    </tbody>
</table>
@endforeach
{{-- The amounts of the rows are each rounded on their own; the amount of the report is rounded once per work package and rate. --}}
@if ($amounts && ($groups ?? []) !== [])
    <p>{{ $t('service_reports:document.row_amounts') }}</p>
    <table style="page-break-inside: avoid">
        <thead><tr><th>{{ $t('service_reports:document.per_package_rate') }}</th><th class="num">{{ $t('service_reports:column.hours') }}</th><th class="num">{{ $t('service_reports:column.rate') }}</th><th class="num">{{ $t('service_reports:column.amount') }}</th></tr></thead>
        @foreach ($groups as $group)
            <tr><td>{{ $bidi($group['package']) }}</td><td class="num">{{ $bidi($hours($group['minutes'])) }}</td><td class="num">{{ $bidi($decimal($group['rate'])) }}</td><td class="num">{{ $bidi($format->money($group['amount_minor'], $group['currency'])) }}</td></tr>
        @endforeach
    </table>
@endif
{{-- Reports sealed before S-0953 totals per job role and service category have none. --}}
@php($sums = array_filter(['project', 'package', 'user', 'role', 'category'], fn (string $by): bool => is_array($r['totals'][$by] ?? null) && in_array($by, \Modules\ServiceReports\Domain\ReportLook::sums($r), true)))
@foreach ($sums as $by)
    <table style="page-break-inside: avoid">
        <thead><tr><th>{{ $t("service_reports:document.per_{$by}") }}</th><th class="num">{{ $t('service_reports:column.hours') }}</th>@if ($amounts && $by === 'project')<th class="num">{{ $t('service_reports:column.amount') }}</th>@endif</tr></thead>
        @foreach ($r['totals'][$by] as $name => $minutes)
            <tr><td>{{ $bidi((string) $name) }}</td><td class="num">{{ $bidi($hours($minutes)) }}</td>@if ($amounts && $by === 'project')<td class="num">@foreach ($r['project_amounts'][$name] ?? [] as $currency => $minor)@if (! $loop->first)<br>@endif{{ $bidi($format->money($minor, $currency)) }}@endforeach</td>@endif</tr>
        @endforeach
        <tr><td><strong>{{ $t('service_reports:document.total') }}</strong></td><td class="num"><strong>{{ $bidi($hours($r['minutes'])) }}</strong></td>@if ($amounts && $by === 'project')<td></td>@endif</tr>
    </table>
@endforeach
{{-- Without sums by something the hours would stand nowhere together. --}}
@if ($sums === [])<p class="num"><strong>{{ $t('service_reports:document.total_hours') }}: {{ $bidi($hours($r['minutes'])) }}</strong></p>@endif
@foreach ($r['amounts'] as $currency => $minor)
    <p class="num"><strong>{{ $t('service_reports:document.amount') }}: {{ $bidi($format->money($minor, $currency)) }}</strong></p>
@endforeach
@if ($r['unvalued'] > 0)<p>{{ $t('service_reports:document.unvalued', ['count' => $r['unvalued']]) }}</p>@endif
@if (($r['left_out'] ?? 0) > 0)<p>{{ $t(($r['scope']['kind'] ?? null) === 'person' ? 'service_reports:document.left_out_person' : 'service_reports:document.left_out', ['count' => $r['left_out']]) }}</p>@endif
{{-- A report on a person is for the inside: nobody signs it (S-1827). --}}
@if (($r['scope']['kind'] ?? null) !== 'person')
<table class="sign" style="page-break-inside: avoid"><tr><td>____________________________<br>{{ $bidi($r['seller']) }}</td><td>____________________________<br>{{ $bidi($r['company']) }}</td></tr></table>
@endif
