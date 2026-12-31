{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.server_title'))
@section('content')
    <p>{{ $t('core:installer.server_text') }}</p>
    <ul>
        @foreach ($extensions as $extension)
            <li>{{ $t('core:installer.server_extension', ['extension' => $extension]) }}</li>
        @endforeach
        @foreach ($folders as $folder)
            <li>{{ $t('core:installer.server_folder', ['folder' => $folder]) }}</li>
        @endforeach
    </ul>
    <p><a class="button" href="/install">{{ $t('core:installer.again') }}</a></p>
@endsection
