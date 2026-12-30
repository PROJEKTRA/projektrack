<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import PrivacyController from '@/actions/Modules/Timesheets/Http/PrivacyController';
import UtilizationController from '@/actions/Modules/Timesheets/Http/UtilizationController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

/** S-2037: in plain words who sees which figures of people; who manages the settings changes it here. */
const STEPS = ['own', 'teams', 'people'] as const;

const props = defineProps<{
    step: (typeof STEPS)[number];
    least: number;
    canChange: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('timesheets:utilization.title'),
                href: UtilizationController.index(),
            },
            {
                title: t('timesheets:privacy.title'),
                href: PrivacyController.index(),
            },
        ],
    }),
});

const form = useForm({ step: props.step, least: props.least });

function save(): void {
    form.put(PrivacyController.update.url(), { preserveScroll: true });
}
</script>

<template>
    <Head :title="$t('timesheets:privacy.title')" />

    <div class="max-w-3xl space-y-6 px-4 py-6">
        <Heading
            :title="$t('timesheets:privacy.title')"
            :description="$t('timesheets:privacy.description')"
        />
        <section class="space-y-2" data-test="now">
            <h2 class="font-medium">{{ $t('timesheets:privacy.now') }}</h2>
            <p>
                {{ $t(`timesheets:privacy.step.${step}_help`, { least }) }}
            </p>
        </section>
        <section class="space-y-2 text-sm">
            <h2 class="text-base font-medium">
                {{ $t('timesheets:privacy.always') }}
            </h2>
            <ul class="list-disc space-y-1 ps-5">
                <li>{{ $t('timesheets:privacy.rule_own') }}</li>
                <li>{{ $t('timesheets:privacy.rule_small', { least }) }}</li>
                <li>{{ $t('timesheets:privacy.rule_rest') }}</li>
                <li>{{ $t('timesheets:privacy.rule_possible') }}</li>
                <li>{{ $t('timesheets:privacy.rule_work') }}</li>
                <li>{{ $t('timesheets:privacy.rule_looked') }}</li>
            </ul>
        </section>
        <form
            v-if="canChange"
            class="space-y-4 rounded-lg border p-4"
            @submit.prevent="save"
        >
            <fieldset class="space-y-3">
                <legend class="font-medium">
                    {{ $t('timesheets:privacy.change') }}
                </legend>
                <label
                    v-for="s in STEPS"
                    :key="s"
                    class="flex items-start gap-3 text-sm"
                >
                    <input
                        v-model="form.step"
                        type="radio"
                        name="step"
                        :value="s"
                        class="mt-1"
                        :data-test="`step-${s}`"
                    />
                    <span
                        ><span class="block font-medium">{{
                            $t(`timesheets:privacy.step.${s}`)
                        }}</span
                        >{{
                            $t(`timesheets:privacy.step.${s}_help`, { least })
                        }}</span
                    >
                </label>
            </fieldset>
            <InputError
                :message="
                    (form.errors as Record<string, string>).people_figures ??
                    form.errors.step
                "
            />
            <TextField
                v-model="form.least"
                name="least"
                type="number"
                :label="$t('timesheets:privacy.least')"
                :errors="{
                    least:
                        (form.errors as Record<string, string>).people_least ??
                        form.errors.least,
                }"
            />
            <p class="text-sm text-muted-foreground">
                {{ $t('timesheets:privacy.told') }}
            </p>
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="save"
                >{{ $t('core:common.save') }}</Button
            >
        </form>
    </div>
</template>
