{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.tables_title'))
@section('script', '1')
@section('content')
    @if ($failed ?? false)
        <p class="wrong" role="alert">{{ $t('core:installer.tables_failed') }}</p>
    @else
        <p>{{ $t('core:installer.tables_text') }}</p>
    @endif
    <p>
        <progress id="done" max="{{ $total }}" value="{{ $done }}" aria-labelledby="done-text"></progress>
        <span id="done-text">{{ $t('core:installer.tables_done', ['done' => $done, 'total' => $total]) }}</span>
    </p>
    {{-- Goes on by itself; without scripts, and after a failure, with the button. --}}
    <form method="post" action="/install" @if (! ($failed ?? false) && ! ($busy ?? false)) data-go-on @endif>
        @include('installer.form')
        <button>{{ ($failed ?? false) ? $t('core:installer.retry') : $t('core:installer.continue') }}</button>
    </form>
@endsection
