<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import CompanyBasicsController from '@/actions/App/Http/Controllers/CompanyBasicsController';
import CountryField from '@/components/CountryField.vue';
import CurrencyField from '@/components/CurrencyField.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { t, useStrings } from '@/i18n/strings';
import { countryName } from '@/lib/countries';
import { setup } from '@/routes';

/*
 * S-1787: the first questions about the company on one page. Another country suggests its currency and
 * time zone in the form; nothing is saved before the button. A fixed answer says why it is fixed.
 */
const props = defineProps<{
    values: Record<string, string>;
    locked: { country: string | null; currency: string | null };
    languages: { value: string; label: string }[];
    timezones: { value: string; label: string }[];
    questions: {
        name: string;
        label: string;
        /** It counts from a day; the note says until when another answer counted. */
        dated: boolean;
        note: string | null;
        options: { value: string; text: string }[];
    }[];
    suggestions: Record<string, { currency: string; timezone: string }>;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('core:setup.title'), href: setup() },
            {
                title: t('core:basics.title'),
                href: CompanyBasicsController.edit(),
            },
        ],
    }),
});

const { locale } = useStrings();
const form = useForm<Record<string, string>>({
    ...props.values,
    ...Object.fromEntries(
        props.questions
            .filter((question) => question.dated)
            .flatMap((question) => [
                [`${question.name}_from`, ''],
                [`${question.name}_confirmed`, ''],
            ]),
    ),
});
const suggested = ref(false);

function suggest(country: string): void {
    const start = props.suggestions[country];
    if (!start) {
        return;
    }
    if (props.locked.currency === null) {
        form.currency = start.currency;
    }
    form.timezone = start.timezone;
    suggested.value = true;
}

// The day only goes along with another answer; documents that no longer fit it are confirmed for that day.
function save(): void {
    form.transform((data) => {
        const sent: Record<string, string | boolean> = { ...data };
        for (const { name, dated } of props.questions) {
            if (dated && data[name] === props.values[name]) {
                delete sent[`${name}_from`];
            }
            if (dated) {
                sent[`${name}_confirmed`] =
                    data[`${name}_confirmed`] === data[`${name}_from`] &&
                    data[`${name}_from`] !== '';
            }
        }
        return sent;
    }).put(CompanyBasicsController.update.url());
}

const choices = (list: { value: string; label: string }[]) =>
    list.map(({ value, label }) => ({ value, text: label }));
</script>

<template>
    <Head :title="$t('core:basics.title')" />

    <form
        class="max-w-2xl space-y-6 px-4 py-6"
        data-test="basics"
        @submit.prevent="save"
    >
        <Heading
            :title="$t('core:basics.title')"
            :description="$t('core:basics.description')"
        />

        <div class="grid gap-6 sm:grid-cols-2">
            <div v-if="locked.country" class="space-y-1.5" data-test="fixed">
                <p class="text-sm font-medium">
                    {{ $t('core:sign_up.country') }}
                </p>
                <p>{{ countryName(form.country, locale) }}</p>
                <p class="text-sm text-muted-foreground">
                    {{ locked.country }}
                </p>
            </div>
            <CountryField
                v-else
                v-model="form.country"
                name="country"
                :label="$t('core:sign_up.country')"
                :errors="form.errors"
                @update:model-value="suggest"
            />

            <div v-if="locked.currency" class="space-y-1.5" data-test="fixed">
                <p class="text-sm font-medium">
                    {{ $t('core:basics.currency') }}
                </p>
                <p>
                    <bdi>{{ form.currency }}</bdi>
                </p>
                <p class="text-sm text-muted-foreground">
                    {{ locked.currency }}
                </p>
            </div>
            <CurrencyField
                v-else
                v-model="form.currency"
                name="currency"
                :label="$t('core:basics.currency')"
                :errors="form.errors"
            />

            <SelectField
                v-model="form.default_locale"
                name="default_locale"
                :label="$t('core:admin_settings.default_locale.label')"
                :errors="form.errors"
                :options="choices(languages)"
            />
            <SelectField
                v-model="form.timezone"
                name="timezone"
                :label="$t('core:admin_settings.timezone.label')"
                :errors="form.errors"
                :options="choices(timezones)"
            />
            <template v-for="question in questions" :key="question.name">
                <div class="space-y-1.5 sm:col-span-2">
                    <SelectField
                        v-model="form[question.name]"
                        :name="question.name"
                        :label="question.label"
                        :errors="form.errors"
                        :options="question.options"
                    />
                    <p
                        v-if="question.note"
                        class="text-sm text-muted-foreground"
                    >
                        {{ question.note }}
                    </p>
                </div>
                <div
                    v-if="
                        question.dated &&
                        form[question.name] !== values[question.name]
                    "
                    class="space-y-1.5"
                >
                    <TextField
                        v-model="form[`${question.name}_from`]"
                        :name="`${question.name}_from`"
                        type="date"
                        :label="
                            $t('core:basics.counts_from', {
                                field: question.label,
                            })
                        "
                        :errors="form.errors"
                        :required="!!(locked.country || question.note)"
                    />
                    <p class="text-sm text-muted-foreground">
                        {{ $t('core:basics.counts_from_help') }}
                        <template v-if="!locked.country && !question.note">{{
                            $t('core:basics.counts_from_empty')
                        }}</template>
                    </p>
                    <div
                        v-if="form.errors[`${question.name}_confirm`]"
                        role="alert"
                        class="space-y-2 rounded-lg border border-warning/50 p-3 text-sm"
                        data-test="basics-confirm"
                    >
                        <p>{{ form.errors[`${question.name}_confirm`] }}</p>
                        <label class="flex min-h-11 items-center gap-2">
                            <input
                                type="checkbox"
                                class="size-4"
                                :checked="
                                    form[`${question.name}_confirmed`] !== '' &&
                                    form[`${question.name}_confirmed`] ===
                                        form[`${question.name}_from`]
                                "
                                @change="
                                    form[`${question.name}_confirmed`] = (
                                        $event.target as HTMLInputElement
                                    ).checked
                                        ? form[`${question.name}_from`]
                                        : ''
                                "
                            />
                            {{ $t('core:basics.confirm') }}
                        </label>
                    </div>
                </div>
            </template>
        </div>

        <p
            role="status"
            class="text-sm text-muted-foreground"
            data-test="basics-suggested"
        >
            {{ suggested ? $t('core:basics.suggested') : '' }}
        </p>

        <div class="flex flex-wrap gap-2">
            <Button
                type="submit"
                :disabled="form.processing"
                data-test="basics-save"
                >{{ $t('core:common.save') }}</Button
            >
            <Button variant="ghost" as-child>
                <Link :href="setup()">{{ $t('core:basics.later') }}</Link>
            </Button>
        </div>
    </form>
</template>
