{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
--}}
@php
    $written = fn (string $kind, string|int|null $value, ?string $currency): string => match (true) {
        ! is_int($value) => (string) $value,
        $kind === 'minutes' => $hours($value),
        $kind === 'amount' => $format->money($value, $currency ?? 'EUR'),
        default => $format->number($value),
    };
@endphp
<style>
    body { font-size: 9pt; color: #000d0e; } h1 { font-size: 16pt; color: #0e285c; margin: 0 0 2mm; }
    table { width: 100%; border-collapse: collapse; margin-bottom: 4mm; } .about { width: 60%; } .about td { border: 0; padding: 0.6mm 1.6mm 0.6mm 0; }
    th { background: #eef2f7; } th, td { padding: 1.4mm 1.6mm; border-bottom: 0.2mm solid #cccccc; vertical-align: top; text-align: start; }
    .num { text-align: {{ $end }}; white-space: nowrap; } .total td { font-weight: bold; } .note { color: #555555; font-size: 8pt; margin: 0 0 1mm; }
</style>
@if (is_string($logo))<img src="{{ $logo }}" alt="" style="height: 14mm; margin-bottom: 4mm"><br>@endif
<h1>{{ $table['name'] }}</h1>
<table class="about">
    @foreach ($about as [$label, $value])
        <tr><td>{{ $label }}</td><td>{{ $bidi($value) }}</td></tr>
    @endforeach
</table>
<table>
    <thead><tr>@foreach ($table['columns'] as $column)<th @class(['num' => $column['kind'] !== 'text'])>{{ $column['name'] }}</th>@endforeach</tr></thead>
    <tbody>
    @foreach ([[$table['rows'], ''], [$table['totals'], 'total']] as [$lines, $class])
        @foreach ($lines as $line)
            <tr class="{{ $class }}">@foreach ($table['columns'] as $i => $column)<td @class(['num' => $column['kind'] !== 'text'])>{{ $bidi($written($column['kind'], $line['cells'][$i], $line['currency'])) }}</td>@endforeach</tr>
        @endforeach
    @endforeach
    </tbody>
</table>
@foreach ($notes as $note)<p class="note">{{ $note }}</p>@endforeach
