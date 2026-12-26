{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.backup_title'))
@section('script', '1')
@section('content')
    <p>{{ $t('core:installer.backup_text') }}</p>
    <p><strong>{{ $t('core:installer.backup_warning') }}</strong></p>
    @if ($made)
        <p class="good" role="status">{{ $t('core:installer.backup_made') }}</p>
        <p>{{ $t('core:installer.backup_environment') }}</p>
    @endif
    <form method="post" action="/install" data-then-reload>
        @include('installer.form')
        <button name="choice" value="make" @if ($made) class="quiet" @endif>{{ $made ? $t('core:installer.backup_again') : $t('core:installer.backup_make') }}</button>
    </form>
    <form method="post" action="/install">
        @include('installer.form')
        <button name="choice" value="go" @if (! $made) class="quiet" @endif>{{ $t('core:installer.continue') }}</button>
    </form>
    @if (! $made)
        <p class="hint">{{ $t('core:installer.backup_without') }}</p>
    @endif
@endsection
