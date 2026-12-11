<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import OauthController from '@/actions/App/Http/Controllers/Auth/OauthController';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

const props = defineProps<{
    app: string;
    host: string;
    person: string;
    scopes: string[];
    query: Record<string, string>;
}>();

defineOptions({
    layout: () => ({
        title: t('core:oauth.title'),
        description: t('core:oauth.description'),
    }),
});

const busy = ref(false);

function decide(allow: boolean): void {
    busy.value = true;
    router.post(
        OauthController.decide.url(),
        { ...props.query, allow },
        { onFinish: () => (busy.value = false) },
    );
}
</script>

<template>
    <Head :title="$t('core:oauth.title')" />

    <div class="space-y-6">
        <p data-test="oauth-app">
            <bdi class="font-semibold">{{ app }}</bdi>
            <span class="text-muted-foreground">
                (<bdi dir="ltr">{{ host }}</bdi
                >)</span
            >
        </p>
        <div class="space-y-2">
            <p class="text-sm font-medium">{{ $t('core:oauth.may') }}</p>
            <ul class="list-disc space-y-1 ps-5 text-sm">
                <li v-for="scope in scopes" :key="scope">{{ scope }}</li>
            </ul>
        </div>
        <p class="text-sm text-muted-foreground">
            {{ $t('core:oauth.as', { person }) }}
        </p>
        <div class="flex gap-3">
            <Button :disabled="busy" data-test="allow" @click="decide(true)">{{
                $t('core:oauth.allow')
            }}</Button>
            <Button
                variant="outline"
                :disabled="busy"
                data-test="deny"
                @click="decide(false)"
                >{{ $t('core:oauth.deny') }}</Button
            >
        </div>
    </div>
</template>
