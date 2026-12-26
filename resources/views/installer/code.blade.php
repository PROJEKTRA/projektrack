{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.code_title'))
@section('content')
    <p>{{ $t('core:installer.code_text') }}</p>
    <p><code dir="ltr">{{ \App\Installation\InstallerState::CODE_FILE }}</code></p>
    @if ($minutes > 0)
        <p class="wrong" role="alert">{{ $t('core:installer.code_wait', ['minutes' => $minutes]) }}</p>
        <p><a class="button" href="/install">{{ $t('core:installer.again') }}</a></p>
    @else
        <form method="post" action="/install">
            @include('installer.form')
            @include('installer.field', ['name' => 'code', 'label' => $t('core:installer.code'), 'ltr' => true, 'errors' => $wrong ? ['code' => $t('core:installer.code_wrong')] : []])
            <button>{{ $t('core:installer.continue') }}</button>
        </form>
    @endif
    <p class="hint">{{ $t('core:installer.code_day') }}</p>
@endsection
