<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Landmark } from '@lucide/vue';
import { computed, ref } from 'vue';
import BankController from '@/actions/Modules/Bank/Http/BankController';
import EmptyState from '@/components/EmptyState.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import BankTabs from '../components/BankTabs.vue';

defineProps<{
    accounts: {
        id: string;
        name: string;
        currency: string;
        iban: string | null;
    }[];
    can: { manage: boolean };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [{ title: t('bank:title'), href: BankController.index() }],
    }),
});

const adding = ref(false);
const form = useForm({
    name: '',
    currency: 'EUR',
    iban: '',
    domestic_number: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function save(): void {
    form.post(BankController.store.url(), {
        onSuccess: () => {
            adding.value = false;
            form.reset();
        },
    });
}
</script>

<template>
    <Head :title="$t('bank:title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('bank:title')"
                :description="$t('bank:accounts.description')"
            />
            <Button
                v-if="can.manage"
                data-test="new-account"
                @click="adding = true"
                >{{ $t('bank:accounts.new') }}</Button
            >
        </div>

        <BankTabs current="accounts" />

        <EmptyState
            v-if="accounts.length === 0"
            :icon="Landmark"
            :title="$t('bank:accounts.empty')"
            :description="$t('bank:accounts.empty_help')"
        />
        <ul v-else class="divide-y rounded-lg border" data-test="accounts">
            <li v-for="a in accounts" :key="a.id">
                <Link
                    :href="BankController.show.url(a.id)"
                    class="flex min-h-14 flex-wrap items-center justify-between gap-2 px-4 py-3 hover:bg-muted/50"
                >
                    <span class="font-medium">{{ a.name }}</span>
                    <span class="text-sm text-muted-foreground">
                        <bdi>{{ a.iban }}</bdi> · {{ a.currency }}
                    </span>
                </Link>
            </li>
        </ul>
    </div>

    <FormDialog
        v-model:open="adding"
        :title="$t('bank:accounts.new')"
        :save="$t('bank:accounts.save')"
        :processing="form.processing"
        @submit="save"
    >
        <TextField
            v-model="form.name"
            name="name"
            :maxlength="80"
            :label="$t('bank:accounts.name')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.currency"
            name="currency"
            :maxlength="3"
            :label="$t('bank:accounts.currency')"
            :errors="errors"
            required
        />
        <TextField
            v-model="form.iban"
            name="iban"
            :maxlength="42"
            :label="$t('bank:accounts.iban')"
            :errors="errors"
        />
        <TextField
            v-model="form.domestic_number"
            name="domestic_number"
            :maxlength="34"
            :label="$t('bank:accounts.domestic')"
            :errors="errors"
        />
    </FormDialog>
</template>
