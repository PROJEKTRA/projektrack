<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import AiController from '@/actions/Modules/Ai/Http/AiController';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import type { Provider, Use } from '../types';

const props = defineProps<{
    use: Use;
    providers: Provider[];
    currency: string;
}>();

const form = useForm({
    enabled: props.use.enabled,
    provider_id: props.use.provider_id,
    categories: [...props.use.categories],
    day_requests: props.use.day_requests,
    month_cost: props.use.month_cost,
});

function save(): void {
    form.put(AiController.use.url(props.use.key), { preserveScroll: true });
}
</script>

<template>
    <form
        class="space-y-3 rounded-lg border p-4"
        :data-test="`use-${use.key}`"
        @submit.prevent="save"
    >
        <div class="flex flex-wrap items-center gap-2">
            <label class="flex items-center gap-2 font-medium">
                <input
                    v-model="form.enabled"
                    type="checkbox"
                    class="size-4 pointer-coarse:size-6"
                />
                {{ $t(use.label) }}
            </label>
            <Badge variant="secondary">{{ $t(`ai:risk.${use.risk}`) }}</Badge>
        </div>
        <p class="text-sm text-muted-foreground">
            {{ $t(`${use.label}_hint`) }}
        </p>
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            <SelectField
                v-model="form.provider_id"
                name="provider_id"
                :label="$t('ai:use.provider')"
                :errors="form.errors"
                :options="[
                    { value: '', text: $t('ai:use.choose') },
                    ...providers.map((p) => ({ value: p.id, text: p.name })),
                ]"
            />
            <TextField
                v-model="form.day_requests"
                name="day_requests"
                type="number"
                :label="$t('ai:use.day_requests')"
                :errors="form.errors"
            />
            <TextField
                v-model="form.month_cost"
                name="month_cost"
                inputmode="decimal"
                :label="$t('ai:settings.month_cost', { currency })"
                :errors="form.errors"
            />
        </div>
        <fieldset class="space-y-1">
            <legend class="text-sm font-medium">
                {{ $t('ai:use.categories') }}
            </legend>
            <label
                v-for="c in [...use.required, ...use.optional]"
                :key="c"
                class="flex items-start gap-2 text-sm"
            >
                <input
                    v-model="form.categories"
                    type="checkbox"
                    class="mt-0.5 size-4"
                    :value="c"
                />
                <span
                    >{{ $t(`ai:category.${c}`) }}
                    <span
                        v-if="use.required.includes(c)"
                        class="text-muted-foreground"
                        >{{ $t('ai:use.needed') }}</span
                    ></span
                >
            </label>
            <InputError :message="form.errors.categories" />
        </fieldset>
        <Button type="submit" variant="secondary" :disabled="form.processing">{{
            $t('core:common.save')
        }}</Button>
    </form>
</template>
