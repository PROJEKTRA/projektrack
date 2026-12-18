{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
<style>
    body { font-size: 9pt; color: #000d0e; } h1 { font-size: 16pt; color: #0e285c; margin: 0 0 2mm; } h2 { font-size: 11pt; color: #0e285c; margin: 5mm 0 1.5mm; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 4mm; } th { background: #eef2f7; } th, td { padding: 1.4mm 1.6mm; border-bottom: 0.2mm solid #cccccc; vertical-align: top; text-align: start; }
    .num { text-align: {{ $end }}; white-space: nowrap; } .text { white-space: pre-wrap; margin: 0; } .note { color: #555555; font-size: 8pt; }
</style>
@if (is_string($logo ?? null))<img src="{{ $logo }}" alt="" style="height: 14mm; margin-bottom: 4mm"><br>@endif
<h1>{{ $t('projects:reports.pdf.title') }}</h1>
<p><strong>{{ $bidi($project['number'].' '.$project['name']) }}</strong></p>
<table>
    <tr><td>{{ $t('projects:reports.pdf.period') }}</td><td>{{ $bidi($t('projects:reports.period', ['from' => $isolate($format->day($r['period_from'])), 'to' => $isolate($format->day($r['period_to']))])) }}</td></tr>
    <tr><td>{{ $t('projects:reports.version', ['version' => $r['version']]) }}</td><td>{{ $bidi($t('projects:reports.pdf.approved_on', ['date' => $isolate($format->date($approved_at))])) }}</td></tr>
    <tr><td>{{ $t('projects:reports.field.health') }}</td><td>{{ $t('projects:health.'.$r['health']) }}</td></tr>
</table>
@foreach (['highlights', 'risks', 'next_steps'] as $field)
    <h2>{{ $t('projects:reports.field.'.$field) }}</h2>
    @if (($r[$field] ?? '') === '' || $r[$field] === null)
        <p class="note">{{ $t('projects:reports.pdf.none') }}</p>
    @else
        <p class="text">{!! nl2br((string) $bidi($r[$field])) !!}</p>
    @endif
@endforeach
<h2>{{ $t('projects:reports.pdf.figures') }}</h2>
<table>
    {{-- Reports approved before the hours of the period existed have no such figure: no line, never 0. --}}
    @if (is_int($f['period_booked_minutes'] ?? null))
    <tr><td>{{ $t('projects:reports.booked_period') }}</td><td class="num">{{ $bidi($hours($f['period_booked_minutes'])) }}</td></tr>
    @endif
    @if (is_int($f['period_approved_minutes'] ?? null))
    <tr><td>{{ $t('projects:reports.approved_period') }}</td><td class="num">{{ $bidi($hours($f['period_approved_minutes'])) }}</td></tr>
    @endif
    <tr><td>{{ $t('projects:reports.booked_total') }}</td><td class="num">{{ $bidi($hours((int) ($f['booked_minutes'] ?? 0))) }}</td></tr>
    <tr><td>{{ $t('projects:reports.approved_total') }}</td><td class="num">{{ $bidi($hours((int) ($f['approved_minutes'] ?? 0))) }}</td></tr>
    @if (is_int($f['planned_minutes'] ?? null))
    <tr><td>{{ $t('projects:reports.planned') }}</td><td class="num">{{ $bidi($hours($f['planned_minutes'])) }}</td></tr>
    @endif
    @if (is_int($f['budget_minutes'] ?? null))
    <tr><td>{{ $t('projects:field.budget_hours') }}</td><td class="num">{{ $bidi($hours($f['budget_minutes'])) }}</td></tr>
    @endif
</table>
@if (($f['milestones'] ?? []) !== [])
    <h2>{{ $t('projects:reports.milestones') }}</h2>
    <table>
        <thead><tr><th>{{ $t('projects:field.name') }}</th><th>{{ $t('projects:reports.pdf.due') }}</th><th></th></tr></thead>
        @foreach ($f['milestones'] as $milestone)
            <tr><td>{{ $bidi($milestone['name']) }}</td><td>{{ $bidi($format->day($milestone['due_date'])) }}</td><td>{{ $t($milestone['status'] === 'reached' ? 'projects:reports.pdf.milestone_reached' : 'projects:reports.milestone_open') }}</td></tr>
        @endforeach
    </table>
@endif
@if ($f['milestones_truncated'] ?? false)<p class="note">{{ $t('projects:reports.milestones_truncated') }}</p>@endif
@if ($as_of !== null)<p class="note">{{ $t('projects:reports.figures_sealed') }} {{ $bidi($format->dateTime($as_of)) }}</p>@endif
