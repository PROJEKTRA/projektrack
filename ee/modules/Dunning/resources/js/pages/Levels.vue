<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import DunningTabs from '../components/DunningTabs.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import DunningController from '@/actions/Modules/Dunning/Http/DunningController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';

type Level = {
    days_after_due: number;
    pay_within_days: number;
    fee: string;
    interest: string;
    interest_private: string;
    texts: Record<string, { title: string; text: string }>;
};

const props = defineProps<{
    levels: Level[];
    saved: boolean;
    languages: string[];
    currency: string;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('dunning:title'), href: DunningController.index() },
            {
                title: t('dunning:levels.title'),
                href: DunningController.levels(),
            },
        ],
    }),
});

const MOST = 5;
const form = useForm({
    levels: props.levels.map((l) => structuredClone(l)),
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);

/** The errors of one level under the plain names of its fields. */
const of = (i: number) =>
    Object.fromEntries(
        Object.entries(errors.value)
            .filter(([key]) => key.startsWith(`levels.${i}.`))
            .map(([key, text]) => [key.slice(`levels.${i}.`.length), text]),
    );

function add(): void {
    const last = form.levels.at(-1);
    form.levels.push({
        days_after_due: Number(last?.days_after_due ?? 0) + 14,
        pay_within_days: 7,
        fee: last?.fee ?? '0',
        interest: last?.interest ?? '0',
        interest_private: last?.interest_private ?? '0',
        // Empty texts are the ones of the application.
        texts: Object.fromEntries(
            props.languages.map((l) => [l, { title: '', text: '' }]),
        ),
    });
}
</script>

<template>
    <Head :title="$t('dunning:levels.title')" />

    <form
        class="space-y-6 px-4 py-6"
        @submit.prevent="form.put(DunningController.saveLevels.url())"
    >
        <Heading
            :title="$t('dunning:levels.title')"
            :description="$t('dunning:levels.description')"
        />
        <DunningTabs current="levels" can-manage />
        <p v-if="!saved" class="text-sm" role="status">
            {{ $t('dunning:levels.proposed') }}
        </p>
        <fieldset
            v-for="(level, i) in form.levels"
            :key="i"
            class="space-y-4 rounded-lg border p-4"
        >
            <legend class="px-2 font-medium">
                {{ $t('dunning:levels.number', { level: i + 1 }) }}
            </legend>
            <div class="grid gap-4 sm:grid-cols-3 lg:grid-cols-5">
                <TextField
                    v-model="level.days_after_due"
                    name="days_after_due"
                    type="number"
                    :label="$t('dunning:levels.days_after_due')"
                    :errors="of(i)"
                    required
                />
                <TextField
                    v-model="level.pay_within_days"
                    name="pay_within_days"
                    type="number"
                    :label="$t('dunning:levels.pay_within_days')"
                    :errors="of(i)"
                    required
                />
                <TextField
                    v-model="level.fee"
                    name="fee"
                    inputmode="decimal"
                    :label="$t('dunning:levels.fee', { currency })"
                    :errors="of(i)"
                    required
                />
                <TextField
                    v-model="level.interest"
                    name="interest"
                    inputmode="decimal"
                    :label="$t('dunning:levels.interest')"
                    :errors="of(i)"
                    required
                />
                <TextField
                    v-model="level.interest_private"
                    name="interest_private"
                    inputmode="decimal"
                    :label="$t('dunning:levels.interest_private')"
                    :errors="of(i)"
                    required
                />
            </div>
            <details v-for="l in languages" :key="l">
                <summary class="cursor-pointer text-sm">
                    {{ $t(`dunning:language.${l}`) }}
                </summary>
                <div class="mt-2 grid gap-2">
                    <TextField
                        v-model="level.texts[l].title"
                        :name="`texts.${l}.title`"
                        :maxlength="120"
                        :label="$t('dunning:levels.text_title')"
                        :errors="of(i)"
                    />
                    <label class="grid gap-1.5 text-sm"
                        >{{ $t('dunning:levels.text')
                        }}<textarea
                            v-model="level.texts[l].text"
                            rows="4"
                            maxlength="2000"
                            dir="auto"
                            class="rounded-md border border-input bg-transparent px-3 py-2"
                        ></textarea>
                    </label>
                    <InputError :message="of(i)[`texts.${l}.text`]" />
                </div>
            </details>
            <Button
                v-if="i === form.levels.length - 1"
                type="button"
                variant="ghost"
                @click="form.levels.pop()"
                >{{ $t('dunning:levels.remove') }}</Button
            >
        </fieldset>
        <InputError :message="errors.levels" />
        <div class="flex flex-wrap gap-2">
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="save-levels"
                >{{ $t('dunning:levels.save') }}</Button
            >
            <Button
                v-if="form.levels.length < MOST"
                type="button"
                variant="secondary"
                @click="add"
                >{{ $t('dunning:levels.add') }}</Button
            >
        </div>
    </form>
</template>
