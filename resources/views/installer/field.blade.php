{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only

    One field with its label, hint and error.
--}}
@php($type ??= 'text')
@php($error = $errors[$name] ?? null)
<div class="field">
    <label for="{{ $name }}">{{ $label }}</label>
    @if ($options ?? null)
        <select id="{{ $name }}" name="{{ $name }}" @if ($error) aria-invalid="true" aria-describedby="{{ $name }}-error" @endif>
            @foreach ($options as $value => $option)
                <option value="{{ $value }}" @selected((string) $value === ($values[$name] ?? $default ?? ''))>{{ $option }}</option>
            @endforeach
        </select>
    @else
        <input id="{{ $name }}" name="{{ $name }}" type="{{ $type }}" value="{{ $type === 'password' ? '' : $values[$name] ?? $default ?? '' }}" autocomplete="{{ $autocomplete ?? 'off' }}" @if ($ltr ?? false) dir="ltr" class="ltr" @endif @if ($required ?? true) required @endif @if ($error) aria-invalid="true" aria-describedby="{{ $name }}-error" @endif>
    @endif
    @if ($error)
        <p class="wrong" id="{{ $name }}-error">{{ $error }}</p>
    @endif
</div>
