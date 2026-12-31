{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t($problem === 'https' ? 'core:installer.https_title' : 'core:installer.address_title'))
@section('content')
    @if ($problem === 'https')
        <p>{{ $t('core:installer.https_text') }}</p>
        <p>{{ $t('core:installer.https_how') }}</p>
        <p><a class="button" href="{{ $secure }}">{{ $t('core:installer.https_open') }}</a></p>
    @else
        <p>{{ $t('core:installer.address_text') }}</p>
    @endif
@endsection
