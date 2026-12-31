{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.done_title'))
@section('content')
    <p>{{ $t('core:installer.done_text', ['company' => $company, 'minutes' => $minutes]) }}</p>
    <p><a class="button" href="{{ $link }}">{{ $t('core:installer.done_link') }}</a></p>
    @if ($mailed)
        <p>{{ $t('core:installer.done_mail', ['email' => $email]) }}</p>
    @endif
    <p class="hint">{{ $t('core:installer.done_closed') }}</p>
@endsection
