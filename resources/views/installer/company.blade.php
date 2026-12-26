{{--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
--}}
@extends('installer.layout')
@section('title', $t('core:installer.company_title'))
@section('content')
    <p>{{ $t('core:installer.company_text') }}</p>
    @if ($failed ?? false)
        <p class="wrong" role="alert">{{ $t('core:installer.company_failed') }}</p>
    @endif
    <form method="post" action="/install">
        @include('installer.form')
        @include('installer.field', ['name' => 'company', 'label' => $t('core:installer.company_name'), 'autocomplete' => 'organization'])
        @include('installer.field', ['name' => 'country', 'label' => $t('core:installer.country'), 'options' => $countries, 'default' => 'BA'])
        <div class="pair">
            @include('installer.field', ['name' => 'locale', 'label' => $t('core:installer.language'), 'options' => $locales, 'default' => $text->locale()])
            @include('installer.field', ['name' => 'currency', 'label' => $t('core:installer.currency'), 'options' => array_combine($currencies, $currencies), 'default' => 'BAM'])
        </div>
        @include('installer.field', ['name' => 'admin_name', 'label' => $t('core:installer.admin_name'), 'autocomplete' => 'name'])
        @include('installer.field', ['name' => 'admin_email', 'label' => $t('core:installer.admin_email'), 'type' => 'email', 'ltr' => true, 'autocomplete' => 'email'])
        <button>{{ $t('core:installer.company_create') }}</button>
    </form>
@endsection
