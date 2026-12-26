<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';

/*
 * The rounding of billed time a client has of its own (S-1836). The server sends it only to who may
 * set it; an empty value is as the company.
 */
const props = defineProps<{
    rounding: {
        rounding_minutes: number | null;
        minimum_minutes: number | null;
        company: { rounding: number; minimum: number };
        steps: number[];
        url: string;
    };
}>();

const form = useForm({
    rounding_minutes: String(props.rounding.rounding_minutes ?? ''),
    minimum_minutes: String(props.rounding.minimum_minutes ?? ''),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

function save(): void {
    form.put(props.rounding.url, {
        preserveScroll: true,
        onSuccess: () => form.defaults(),
    });
}
</script>

<template>
    <section class="space-y-3" data-test="client-rounding">
        <h3 class="font-semibold">{{ $t('projects:rounding.title') }}</h3>
        <p class="text-sm text-muted-foreground">
            {{ $t('projects:rounding.client_note') }}
        </p>
        <form class="space-y-3" @submit.prevent="save">
            <div class="grid gap-3 sm:grid-cols-2">
                <SelectField
                    v-model="form.rounding_minutes"
                    name="rounding_minutes"
                    :label="$t('projects:field.rounding')"
                    :hint="$t('projects:hint.rounding')"
                    :errors="errors"
                    :options="[
                        {
                            value: '',
                            text: $t('projects:rounding.as_company', {
                                minutes: rounding.company.rounding,
                            }),
                        },
                        ...rounding.steps.map((step) => ({
                            value: String(step),
                            text: String(step),
                        })),
                    ]"
                />
                <TextField
                    v-model="form.minimum_minutes"
                    name="minimum_minutes"
                    type="number"
                    :label="$t('projects:field.minimum')"
                    :hint="$t('projects:hint.minimum')"
                    :placeholder="
                        $t('projects:rounding.as_company', {
                            minutes: rounding.company.minimum,
                        })
                    "
                    :errors="errors"
                />
            </div>
            <Button
                type="submit"
                variant="outline"
                :disabled="form.processing || !form.isDirty"
                >{{ $t('projects:save') }}</Button
            >
        </form>
    </section>
</template>
