{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.scheduler_title'))
@section('script', '1')
@section('content')
    <p>{{ $t('core:installer.scheduler_text') }}</p>
    <pre dir="ltr" tabindex="0"><code>{{ $line }}</code></pre>
    <p class="hint">{{ $t('core:installer.scheduler_php') }}</p>
    @if ($scheduler === 'ran')
        <p class="good" role="status">{{ $t('core:installer.scheduler_ran') }}</p>
    @elseif ($scheduler === 'blocked')
        <p class="wrong" role="status">{{ $t('core:installer.scheduler_blocked') }}</p>
    @else
        <p role="status" data-look-again>{{ $t('core:installer.scheduler_waiting') }}</p>
        <p><a class="button quiet" href="/install">{{ $t('core:installer.again') }}</a></p>
    @endif
    <form method="post" action="/install">
        @include('installer.form')
        <button @if ($scheduler !== 'ran') class="quiet" @endif>{{ $t('core:installer.continue') }}</button>
    </form>
    @if ($scheduler !== 'ran')
        <p class="hint">{{ $t('core:installer.scheduler_later') }}</p>
    @endif
@endsection
