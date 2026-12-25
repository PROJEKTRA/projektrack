<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import SignUpController from '@/actions/App/Http/Controllers/Auth/SignUpController';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { t } from '@/i18n/strings';

defineProps<{ valid: boolean; company: string | null }>();

defineOptions({
    layout: () => ({ title: t('core:sign_up.confirm_title'), linked: false }),
});

const busy = ref(false);

// This page is the link of the mail; the same address opens the workspace.
function open(): void {
    router.post(
        window.location.pathname + window.location.search,
        {},
        {
            onStart: () => (busy.value = true),
            onFinish: () => (busy.value = false),
        },
    );
}
</script>

<template>
    <Head :title="$t('core:sign_up.confirm_title')" />

    <div v-if="valid" class="space-y-6">
        <p>
            {{
                $t('core:sign_up.confirm', {
                    company: `\u2068${company}\u2069`,
                })
            }}
        </p>
        <p class="text-sm text-muted-foreground">
            {{ $t('core:sign_up.confirm_hint') }}
        </p>
        <Button class="w-full" :disabled="busy" @click="open">
            <Spinner v-if="busy" />
            {{ $t('core:sign_up.confirm_submit') }}
        </Button>
    </div>
    <div v-else class="space-y-6">
        <p>{{ $t('core:sign_up.expired') }}</p>
        <Button as-child class="w-full">
            <a :href="SignUpController.create.url()">{{
                $t('core:sign_up.again')
            }}</a>
        </Button>
    </div>
</template>
