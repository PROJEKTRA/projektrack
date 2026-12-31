{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.connections_title'))
@section('content')
    <p>{{ $t('core:installer.connections_text') }}</p>
    @if ($values !== [])
        <p class="hint">{{ $t('core:installer.passwords_again') }}</p>
    @endif
    <form method="post" action="/install">
        @include('installer.form')
        <fieldset>
            <legend>{{ $t('core:installer.db_title') }}</legend>
            <p class="hint">{{ $t('core:installer.db_hint') }}</p>
            @if ($database ?? null)
                <p class="wrong" role="alert">{{ $database === 'company' ? $t('core:installer.db_company') : ($database === 'filled' ? $t('core:installer.db_filled') : $t('core:installer.db_unreachable')) }}</p>
            @endif
            <div class="pair">
                @include('installer.field', ['name' => 'db_host', 'label' => $t('core:installer.host'), 'default' => 'localhost', 'ltr' => true])
                @include('installer.field', ['name' => 'db_port', 'label' => $t('core:installer.port'), 'default' => '3306', 'ltr' => true, 'type' => 'number'])
            </div>
            @include('installer.field', ['name' => 'db_name', 'label' => $t('core:installer.db_name'), 'ltr' => true])
            @include('installer.field', ['name' => 'db_user', 'label' => $t('core:installer.user'), 'ltr' => true])
            @include('installer.field', ['name' => 'db_password', 'label' => $t('core:installer.password'), 'ltr' => true, 'type' => 'password', 'autocomplete' => 'new-password', 'required' => false])
        </fieldset>
        <fieldset>
            <legend>{{ $t('core:installer.mail_title') }}</legend>
            <p class="hint">{{ $t('core:installer.mail_hint') }}</p>
            @if ($mail ?? false)
                <p class="wrong" role="alert">{{ $t('core:installer.mail_unreachable') }}</p>
            @endif
            <div class="pair">
                @include('installer.field', ['name' => 'mail_host', 'label' => $t('core:installer.host'), 'ltr' => true])
                @include('installer.field', ['name' => 'mail_port', 'label' => $t('core:installer.port'), 'default' => '465', 'ltr' => true, 'type' => 'number'])
            </div>
            @include('installer.field', ['name' => 'mail_security', 'label' => $t('core:installer.mail_security'), 'default' => 'smtps', 'options' => ['smtps' => $t('core:installer.mail_smtps'), 'starttls' => $t('core:installer.mail_starttls')]])
            @include('installer.field', ['name' => 'mail_user', 'label' => $t('core:installer.user'), 'ltr' => true])
            @include('installer.field', ['name' => 'mail_password', 'label' => $t('core:installer.password'), 'ltr' => true, 'type' => 'password', 'autocomplete' => 'new-password'])
            @include('installer.field', ['name' => 'mail_from', 'label' => $t('core:installer.mail_from'), 'ltr' => true, 'type' => 'email'])
        </fieldset>
        <button>{{ $t('core:installer.connections_try') }}</button>
    </form>
@endsection
