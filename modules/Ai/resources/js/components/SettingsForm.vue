<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import AiController from '@/actions/Modules/Ai/Http/AiController';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import type { Settings } from '../types';

const props = defineProps<{ settings: Settings; currency: string }>();

const form = useForm({
    enabled: props.settings.enabled,
    confirmed: false,
    redact: props.settings.redact,
    month_cost: props.settings.month_cost,
    user_month_cost: props.settings.user_month_cost,
    day_requests: props.settings.day_requests,
    user_day_requests: props.settings.user_day_requests,
});

function save(): void {
    form.put(AiController.update.url(), {
        preserveScroll: true,
        onSuccess: () => (form.confirmed = false),
    });
}
</script>

<template>
    <form class="space-y-4 rounded-lg border p-4" @submit.prevent="save">
        <label class="flex items-center gap-2 font-medium">
            <input
                v-model="form.enabled"
                type="checkbox"
                class="size-4"
                data-test="ai-enabled"
            />
            {{ $t('ai:settings.enabled') }}
        </label>
        <p
            v-if="settings.enabled && settings.accepted_at"
            class="text-sm text-muted-foreground"
        >
            {{
                $t('ai:settings.accepted', {
                    name: settings.accepted_by ?? '',
                    time: formatDateTime(settings.accepted_at),
                })
            }}
        </p>
        <div
            v-if="form.enabled && !settings.enabled"
            class="space-y-2 rounded-md border border-primary p-3 text-sm"
        >
            <p>{{ $t('ai:settings.notice') }}</p>
            <label class="flex items-start gap-2">
                <input
                    v-model="form.confirmed"
                    type="checkbox"
                    class="mt-0.5 size-4"
                    data-test="ai-confirmed"
                />
                {{ $t('ai:settings.confirm') }}
            </label>
            <InputError :message="form.errors.confirmed" />
        </div>
        <label class="flex items-start gap-2 text-sm">
            <input
                v-model="form.redact"
                type="checkbox"
                class="mt-0.5 size-4"
            />
            <span>
                {{ $t('ai:settings.redact') }}
                <span class="block text-muted-foreground">{{
                    $t('ai:settings.redact_help')
                }}</span>
            </span>
        </label>
        <div class="grid gap-4 sm:grid-cols-2">
            <TextField
                v-model="form.month_cost"
                name="month_cost"
                inputmode="decimal"
                :label="$t('ai:settings.month_cost', { currency })"
                :errors="form.errors"
            />
            <TextField
                v-model="form.user_month_cost"
                name="user_month_cost"
                inputmode="decimal"
                :label="$t('ai:settings.user_month_cost', { currency })"
                :errors="form.errors"
            />
            <TextField
                v-model="form.day_requests"
                name="day_requests"
                type="number"
                :label="$t('ai:settings.day_requests')"
                :errors="form.errors"
            />
            <TextField
                v-model="form.user_day_requests"
                name="user_day_requests"
                type="number"
                :label="$t('ai:settings.user_day_requests')"
                :errors="form.errors"
            />
        </div>
        <p class="text-sm text-muted-foreground">
            {{ $t('ai:settings.limits_help') }}
        </p>
        <Button type="submit" :disabled="form.processing" data-test="save-ai">{{
            $t('core:common.save')
        }}</Button>
    </form>
</template>
