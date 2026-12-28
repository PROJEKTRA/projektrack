<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import RateTabs from '../components/RateTabs.vue';
import { Head, useForm } from '@inertiajs/vue3';
import { Percent, Plus } from '@lucide/vue';
import { computed, ref } from 'vue';
import RateController from '@/actions/Modules/Rates/Http/RateController';
import SurchargeController from '@/actions/Modules/Rates/Http/SurchargeController';
import CurrencyField from '@/components/CurrencyField.vue';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDay, formatPlain } from '@/i18n/formats';
import { formatDecimal } from '@/lib/decimal';
import { t } from '@/i18n/strings';

type Rule = {
    id: string;
    kind: string;
    scope: string;
    name: string;
    mode: string;
    value: string;
    currency: string | null;
    valid_from: string;
    valid_to: string | null;
};

const props = defineProps<{
    rules: Rule[];
    kinds: string[];
    /** Kinds only a work package can stand for. */
    byPackage: string[];
    scopes: string[];
    choices: Record<string, { value: string; text: string }[]>;
    currency: string;
    today: string;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('rates:title'), href: RateController.index() },
            {
                title: t('rates:surcharge.title'),
                href: SurchargeController.index(),
            },
        ],
    }),
});

const open = ref(false);
const form = useForm({
    kind: 'saturday',
    scope: 'tenant',
    scope_id: '',
    mode: 'percent',
    value: '',
    currency: props.currency,
    valid_from: props.today,
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
const packageOnly = computed(() => props.byPackage.includes(form.kind));

function pickKind(kind: string): void {
    if (props.byPackage.includes(kind)) {
        form.scope = 'work_package';
        form.scope_id = '';
    }
}

function save(): void {
    form.transform((d) => ({
        ...d,
        scope_id: d.scope_id || null,
        currency: d.mode === 'amount' ? d.currency : null,
    })).post(SurchargeController.store.url(), {
        preserveScroll: true,
        onSuccess: () => {
            open.value = false;
            form.reset();
        },
    });
}

const ending = ref<Rule | null>(null);
const endOpen = ref(false);
const endForm = useForm({ valid_to: props.today });
const endErrors = computed(
    () => endForm.errors as Record<string, string | undefined>,
);

function end(): void {
    if (ending.value) {
        endForm.post(SurchargeController.end.url(ending.value.id), {
            preserveScroll: true,
            onSuccess: () => (endOpen.value = false),
        });
    }
}

const shown = (r: Rule) =>
    r.mode === 'percent'
        ? `${formatPlain(Number(r.value))} %`
        : `${formatDecimal(r.value, 2)} ${r.currency}/h`;
</script>

<template>
    <Head :title="$t('rates:surcharge.title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('rates:surcharge.title')"
                :description="$t('rates:surcharge.description')"
            />
            <Button
                v-if="rules.length > 0"
                data-test="new-surcharge"
                @click="open = true"
                >{{ $t('rates:surcharge.new') }}</Button
            >
        </div>
        <RateTabs current="surcharges" />
        <EmptyState
            v-if="rules.length === 0"
            :icon="Percent"
            :title="$t('rates:surcharge.empty')"
        >
            <Button data-test="new-surcharge" @click="open = true"
                ><Plus class="size-4" />{{ $t('rates:surcharge.new') }}</Button
            >
        </EmptyState>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'surcharge.for',
                                'field.scope',
                                'surcharge.value',
                                'field.valid_from',
                                'field.valid_to',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`rates:${c}`) }}
                        </th>
                        <th scope="col">
                            <span class="sr-only">{{ $t('rates:end') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rules" :key="r.id" class="border-t">
                        <td class="px-4 py-2">
                            {{ $t(`rates:surcharge.kind.${r.kind}`) }}
                        </td>
                        <td class="px-4 py-2">
                            <template v-if="r.scope === 'tenant'">{{
                                $t('rates:surcharge.everybody')
                            }}</template>
                            <template v-else
                                >{{ $t(`rates:scope.${r.scope}`) }}:
                                <bdi>{{ r.name }}</bdi></template
                            >
                        </td>
                        <td class="px-4 py-2 tabular-nums">
                            <bdi>{{ shown(r) }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ formatDay(r.valid_from) }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{
                                r.valid_to
                                    ? formatDay(r.valid_to)
                                    : $t('rates:open')
                            }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end">
                            <Button
                                v-if="!r.valid_to"
                                size="sm"
                                variant="ghost"
                                @click="((ending = r), (endOpen = true))"
                                >{{ $t('rates:end') }}</Button
                            >
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>

    <FormDialog
        v-model:open="open"
        :title="$t('rates:surcharge.new')"
        :description="$t('rates:surcharge.hint')"
        :save="$t('rates:save')"
        :processing="form.processing"
        @submit="save"
    >
        <SelectField
            v-model="form.kind"
            name="kind"
            :label="$t('rates:surcharge.for')"
            :errors="errors"
            :options="
                kinds.map((value) => ({
                    value,
                    text: $t(`rates:surcharge.kind.${value}`),
                }))
            "
            @update:model-value="pickKind"
        />
        <SelectField
            v-model="form.scope"
            name="scope"
            :label="$t('rates:field.scope')"
            :errors="errors"
            :options="
                scopes
                    .filter((s) => !packageOnly || s === 'work_package')
                    .map((value) => ({
                        value,
                        text:
                            value === 'tenant'
                                ? $t('rates:surcharge.everybody')
                                : $t(`rates:scope.${value}`),
                    }))
            "
            @update:model-value="form.scope_id = ''"
        />
        <SelectField
            v-if="form.scope !== 'tenant'"
            v-model="form.scope_id"
            class="sm:col-span-2"
            name="scope_id"
            :label="$t('rates:field.name')"
            :errors="errors"
            :options="[{ value: '', text: '' }, ...choices[form.scope]]"
        />
        <SelectField
            v-model="form.mode"
            name="mode"
            :label="$t('rates:surcharge.mode')"
            :errors="errors"
            :options="
                ['percent', 'amount'].map((value) => ({
                    value,
                    text: $t(`rates:surcharge.mode_${value}`),
                }))
            "
        />
        <TextField
            v-model="form.value"
            name="value"
            inputmode="decimal"
            :label="$t('rates:surcharge.value')"
            :errors="errors"
            required
        />
        <CurrencyField
            v-if="form.mode === 'amount'"
            v-model="form.currency"
            name="currency"
            :label="$t('rates:field.currency')"
            :errors="errors"
        />
        <TextField
            v-model="form.valid_from"
            name="valid_from"
            type="date"
            :label="$t('rates:field.valid_from')"
            :errors="errors"
            required
        />
    </FormDialog>
    <FormDialog
        v-model:open="endOpen"
        :title="$t('rates:surcharge.end')"
        :save="$t('rates:end')"
        :processing="endForm.processing"
        @submit="end"
    >
        <TextField
            v-model="endForm.valid_to"
            name="valid_to"
            type="date"
            :label="$t('rates:field.valid_to')"
            :errors="endErrors"
            required
        />
    </FormDialog>
</template>
