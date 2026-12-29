<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import ConfirmController from '@/actions/Modules/ServiceDesk/Http/ConfirmController';
import { Button } from '@/components/ui/button';

/** Somebody with an account starts to work for a second customer (S-1893). */
defineProps<{ account: string; company: string }>();

const form = useForm({});
</script>

<template>
    <Head :title="$t('servicedesk:portal.confirm.title')" />

    <h1 class="text-xl font-semibold">
        {{ $t('servicedesk:portal.confirm.title') }}
    </h1>
    <p>{{ $t('servicedesk:portal.confirm.text', { company }) }}</p>
    <Button
        :disabled="form.processing"
        data-test="confirm"
        @click="form.post(ConfirmController.store.url(account))"
        >{{ $t('servicedesk:portal.confirm.button') }}</Button
    >
</template>
