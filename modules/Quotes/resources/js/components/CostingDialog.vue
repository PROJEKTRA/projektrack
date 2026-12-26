<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import FileDrop from '@/components/FileDrop.vue';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { shown } from '../figures';
import type { CostingChange, CostingCheck } from '../types';

/** The prices of a changed costing sheet, first shown, then taken over (S-1849). */
const props = defineProps<{
    quoteId: string;
    currency: string;
    version: number;
}>();
const open = defineModel<boolean>('open', { required: true });

const upload = useForm<{ file: File | null }>({ file: null });
const errors = computed(
    () => upload.errors as Record<string, string | undefined>,
);
const checked = ref<CostingCheck | null>(null);
/** What a person decided for lines changed in the file and in the quote. */
const take = ref<Record<string, string>>({});
const results = useTemplateRef<HTMLElement>('results');

const undecided = computed(() =>
    checked.value?.changes.some((c) => c.both && !take.value[c.key]),
);
const taking = computed(
    () =>
        checked.value?.changes.filter(
            (c) => !c.both || take.value[c.key] === 'file',
        ).length ?? 0,
);
const ready = computed(() => !undecided.value && taking.value > 0);

function forget(): void {
    checked.value = null;
    take.value = {};
    upload.clearErrors();
}
watch(() => upload.file, forget);
watch(open, (now) => {
    if (now) {
        upload.file = null;
        forget();
    }
});

/** The file is read and checked both times. */
function send(preview: boolean): void {
    const sent = upload.file;

    if (!sent) {
        return;
    }
    upload
        .transform(({ file }) => ({
            file,
            preview,
            take: take.value,
            ...(preview ? {} : { seen: checked.value?.seen }),
        }))
        .post(QuoteController.readCosting.url(props.quoteId), {
            preserveScroll: true,
            preserveState: true,
            forceFormData: true,
            onSuccess: async (page) => {
                // Another file was chosen meanwhile: this answer is not about it.
                if (upload.file !== sent) {
                    return;
                }
                if (!preview) {
                    open.value = false;

                    return;
                }
                const first = checked.value === null;
                checked.value =
                    (page.flash as { costing?: CostingCheck }).costing ?? null;
                await nextTick();
                if (first) {
                    results.value?.scrollIntoView?.({ block: 'nearest' });
                }
            },
        });
}

function decide(change: CostingChange, choice: string): void {
    take.value = { ...take.value, [change.key]: choice };
    // The totals follow the choice.
    send(true);
}

const money = (minor: number): string => formatMoney(minor, props.currency);

function amount(field: string, value: string | null): string {
    if (value === null) {
        return t('quotes:costing_read.none');
    }

    return field === 'discount'
        ? `${shown(value)} %`
        : shown(value, field === 'quantity' ? 0 : 2);
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        wide
        :title="$t('quotes:costing_read.title')"
        :description="$t('quotes:costing_read.help')"
        :save="
            ready
                ? $t('quotes:costing_read.run', { count: taking })
                : $t('quotes:costing_read.check')
        "
        :processing="upload.processing"
        @submit="send(!ready)"
    >
        <FileDrop
            v-model="upload.file"
            class="sm:col-span-2"
            name="file"
            accept=".xlsx"
            :label="$t('quotes:costing_read.file')"
            help=".xlsx"
            :error="errors.file ?? errors.quote ?? errors.seen ?? errors.lines"
        />
        <section
            v-if="checked"
            ref="results"
            class="min-w-0 space-y-3 text-sm sm:col-span-2"
            data-test="costing-result"
        >
            <p v-if="checked.changes.length === 0" role="status">
                {{ $t('quotes:costing_read.nothing') }}
            </p>
            <template v-else>
                <p
                    v-if="checked.version > version"
                    data-test="costing-new-version"
                >
                    {{
                        $t('quotes:costing_read.new_version', {
                            version: checked.version,
                        })
                    }}
                </p>
                <p role="status" class="font-medium">
                    {{ $t('quotes:field.net') }}:
                    <bdi>{{ money(checked.net_minor.from) }}</bdi>
                    {{ $t('quotes:costing_read.to') }}
                    <bdi>{{ money(checked.net_minor.to) }}</bdi>
                    · {{ $t('quotes:costing.cost') }}:
                    <bdi>{{ money(checked.cost_minor.from) }}</bdi>
                    {{ $t('quotes:costing_read.to') }}
                    <bdi>{{ money(checked.cost_minor.to) }}</bdi>
                </p>
                <p v-if="checked.cost_missing" data-test="costing-cost-missing">
                    {{ $t('quotes:cost_missing') }}
                </p>
                <ul class="divide-y rounded-lg border">
                    <li
                        v-for="c in checked.changes"
                        :key="c.key"
                        class="space-y-2 px-4 py-3"
                        :data-test="`costing-change-${c.position ?? 'total'}`"
                    >
                        <p class="font-medium">
                            <template v-if="c.position === null">{{
                                $t('quotes:costing.total_discount')
                            }}</template>
                            <template v-else
                                >{{ c.position }}.
                                <bdi>{{ c.description }}</bdi></template
                            >
                        </p>
                        <p v-for="(values, field) in c.fields" :key="field">
                            {{ $t(`quotes:costing.${field}`) }}:
                            <bdi>{{ amount(field, values.from) }}</bdi>
                            {{ $t('quotes:costing_read.to') }}
                            <bdi class="font-medium">{{
                                amount(field, values.to)
                            }}</bdi>
                        </p>
                        <SelectField
                            v-if="c.both"
                            :model-value="take[c.key] ?? ''"
                            :name="`take.${c.key}`"
                            :label="$t('quotes:costing_read.both')"
                            :errors="{}"
                            :options="[
                                ...(take[c.key]
                                    ? []
                                    : [
                                          {
                                              value: '',
                                              text: $t(
                                                  'quotes:costing_read.choose',
                                              ),
                                          },
                                      ]),
                                {
                                    value: 'file',
                                    text: $t('quotes:costing_read.take_file'),
                                },
                                {
                                    value: 'quote',
                                    text: $t('quotes:costing_read.take_quote'),
                                },
                            ]"
                            @update:model-value="decide(c, $event)"
                        />
                    </li>
                </ul>
            </template>
            <div
                v-for="list in [
                    {
                        key: 'unreadable',
                        items: checked.unreadable.map(
                            (u) =>
                                `${$t('quotes:costing_read.row', { row: u.row })}: ${u.description} (${u.fields.map((f) => $t(`quotes:costing.${f === 'discount_ppm' ? 'discount' : f}`)).join(', ')})`,
                        ),
                    },
                    { key: 'extra', items: checked.extra },
                    { key: 'missing', items: checked.missing },
                ].filter((l) => l.items.length > 0)"
                :key="list.key"
                :data-test="`costing-${list.key}`"
            >
                <p :class="list.key === 'unreadable' && 'text-destructive'">
                    {{ $t(`quotes:costing_read.${list.key}`) }}
                </p>
                <ul class="list-disc ps-5">
                    <li v-for="(item, i) in list.items" :key="i">
                        <bdi>{{ item }}</bdi>
                    </li>
                </ul>
            </div>
            <InputError :message="errors.take" />
        </section>
    </FormDialog>
</template>
