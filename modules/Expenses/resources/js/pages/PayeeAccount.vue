<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import PayeeAccountController from '@/actions/Modules/Expenses/Http/PayeeAccountController';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import ExpenseTabs from '../components/ExpenseTabs.vue';
import type { Tabs } from '../types';

defineProps<{ account: string | null; tabs: Tabs }>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('expenses:payee.title'),
                href: PayeeAccountController.show(),
            },
        ],
    }),
});

const form = useForm({ holder: '', iban: '' });
const removal = useForm({});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function save(): void {
    form.put(PayeeAccountController.save.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}
</script>

<template>
    <Head :title="$t('expenses:payee.title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('expenses:payee.title')"
            :description="$t('expenses:payee.help')"
        />
        <ExpenseTabs :tabs="tabs" current="own" />
        <p class="text-sm" data-test="payee-current">
            <template v-if="account">
                {{ $t('expenses:payee.current', { account: '' })
                }}<bdi class="font-mono">{{ account }}</bdi>
            </template>
            <template v-else>{{ $t('expenses:payee.none') }}</template>
        </p>
        <form class="max-w-md space-y-4" @submit.prevent="save">
            <TextField
                v-model="form.holder"
                name="holder"
                :maxlength="70"
                :label="$t('expenses:payee.holder')"
                :errors="errors"
                required
            />
            <TextField
                v-model="form.iban"
                name="iban"
                :maxlength="42"
                :label="$t('expenses:payee.iban')"
                :errors="errors"
                autocomplete="off"
                required
            />
            <div class="flex gap-2">
                <Button
                    type="submit"
                    :disabled="form.processing"
                    data-test="payee-save"
                    >{{ $t('expenses:payee.save') }}</Button
                >
                <Button
                    v-if="account"
                    type="button"
                    variant="ghost"
                    :disabled="removal.processing"
                    data-test="payee-remove"
                    @click="removal.delete(PayeeAccountController.forget.url())"
                    >{{ $t('expenses:payee.remove') }}</Button
                >
            </div>
        </form>
    </div>
</template>
