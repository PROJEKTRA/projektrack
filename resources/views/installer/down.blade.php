{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.down_title'))
@section('content')
    <p>{{ $t('core:installer.down_text') }}</p>
    <p><a class="button" href="/install">{{ $t('core:installer.again') }}</a></p>
@endsection
