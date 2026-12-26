<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import ReportController from '@/actions/Modules/ServiceReports/Http/ReportController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { formatDay } from '@/i18n/formats';
import SentTo from './SentTo.vue';
import type { Sent } from './SentTo.vue';

/** The approved reports of a period to the contacts of their customers, looked through before anything goes out (S-1837). */
const props = defineProps<{ from: string; to: string }>();
const open = defineModel<boolean>('open', { required: true });

type Plan = {
    customers: {
        id: string;
        name: string;
        contacts: string[];
        chosen: string[];
        reports: {
            id: string;
            label: string;
            project: string;
            from: string;
            to: string;
            with_amounts: boolean;
            sent: Sent[];
            chosen: boolean;
        }[];
    }[];
    left_out: { label: string; project: string; reason: string }[];
};

// As the server: more addresses of one customer are refused.
const RECIPIENTS = 5;

const period = reactive({ from: props.from, to: props.to });
const plan = ref<Plan | null>(null);
const loading = ref(false);
const refused = ref<Record<string, string | undefined>>({});
const failed = ref(false);
// What is ticked for each customer.
const choice = ref<Record<string, { recipients: string[]; reports: string[] }>>(
    {},
);
const form = useForm({});

let asked = 0;

async function load(): Promise<void> {
    const mine = ++asked;
    plan.value = null;
    refused.value = {};
    failed.value = false;
    form.clearErrors();
    if (period.from === '' || period.to === '') {
        return;
    }

    loading.value = true;
    try {
        const response = await fetch(
            ReportController.mails.url({
                query: { period_from: period.from, period_to: period.to },
            }),
            {
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            },
        );
        const data = (await response.json()) as Plan & {
            errors?: Record<string, string[]>;
        };
        // Another period was chosen meanwhile.
        if (mine !== asked) {
            return;
        }

        if (response.ok) {
            choice.value = Object.fromEntries(
                data.customers.map((c) => [
                    c.id,
                    {
                        recipients: [...c.chosen],
                        reports: c.reports
                            .filter((r) => r.chosen)
                            .map((r) => r.id),
                    },
                ]),
            );
            plan.value = data;
        } else if (data.errors) {
            refused.value = Object.fromEntries(
                Object.entries(data.errors).map(([key, all]) => [key, all[0]]),
            );
        } else {
            failed.value = true;
        }
    } catch {
        failed.value = mine === asked;
    } finally {
        if (mine === asked) {
            loading.value = false;
        }
    }
}

watch(
    () => [open.value, period.from, period.to],
    () => {
        if (open.value) {
            void load();
        }
    },
    { immediate: true },
);

const mails = computed(() =>
    Object.entries(choice.value)
        .filter(([, c]) => c.recipients.length > 0 && c.reports.length > 0)
        .map(([id, c]) => ({
            company_id: id,
            recipients: c.recipients,
            report_ids: c.reports,
        })),
);
const totals = computed(() => ({
    customers: mails.value.length,
    reports: mails.value.reduce((n, m) => n + m.report_ids.length, 0),
    mails: mails.value.reduce((n, m) => n + m.recipients.length, 0),
}));
const error = computed(
    () => Object.values(form.errors as Record<string, string | undefined>)[0],
);

function send(): void {
    form.transform(() => ({ mails: mails.value })).post(
        ReportController.send.url(),
        { preserveScroll: true, onSuccess: () => (open.value = false) },
    );
}
</script>

<template>
    <FormDialog
        v-model:open="open"
        :title="$t('service_reports:send.title')"
        :description="$t('service_reports:send.description')"
        :save="$t('service_reports:send.send')"
        :processing="form.processing || loading || mails.length === 0"
        wide
        @submit="send"
    >
        <TextField
            v-model="period.from"
            name="period_from"
            type="date"
            :label="$t('service_reports:field.from')"
            :errors="refused"
            required
        />
        <TextField
            v-model="period.to"
            name="period_to"
            type="date"
            :label="$t('service_reports:field.to')"
            :errors="refused"
            required
        />
        <p v-if="loading" class="text-sm sm:col-span-2" role="status">
            {{ $t('service_reports:figures.loading') }}
        </p>
        <InputError
            v-if="failed"
            class="sm:col-span-2"
            :message="$t('core:common.error_title')"
        />
        <template v-if="plan">
            <p
                v-if="plan.customers.length === 0"
                class="text-sm sm:col-span-2"
                data-test="send-none"
            >
                {{ $t('service_reports:send.none') }}
            </p>
            <section
                v-for="c in plan.customers"
                :key="c.id"
                class="grid gap-x-6 gap-y-3 rounded-lg border p-4 sm:col-span-2 md:grid-cols-2"
                :aria-label="c.name"
                :data-test="`customer-${c.id}`"
            >
                <h3 class="font-medium md:col-span-2">
                    <bdi>{{ c.name }}</bdi>
                </h3>
                <fieldset class="min-w-0">
                    <legend class="text-sm text-muted-foreground">
                        {{ $t('service_reports:send.reports') }}
                    </legend>
                    <label
                        v-for="r in c.reports"
                        :key="r.id"
                        class="flex min-h-10 items-start gap-3 py-2 text-sm"
                        ><input
                            v-model="choice[c.id].reports"
                            type="checkbox"
                            class="size-5 shrink-0"
                            :value="r.id"
                            :data-test="`report-${r.id}`" /><span
                            class="min-w-0"
                            ><bdi class="font-mono text-xs">{{ r.label }}</bdi>
                            <bdi class="block">{{ r.project }}</bdi>
                            <span class="block text-xs text-muted-foreground"
                                ><bdi
                                    >{{ formatDay(r.from) }} -
                                    {{ formatDay(r.to) }}</bdi
                                ><template v-if="r.with_amounts"
                                    >,
                                    {{
                                        $t('service_reports:send.with_amounts')
                                    }}</template
                                ></span
                            ><SentTo :sent="r.sent" /></span
                    ></label>
                </fieldset>
                <fieldset class="min-w-0">
                    <legend class="text-sm text-muted-foreground">
                        {{ $t('service_reports:send.recipients') }}
                    </legend>
                    <label
                        v-for="address in c.contacts"
                        :key="address"
                        class="flex min-h-10 items-center gap-3 text-sm"
                        ><input
                            v-model="choice[c.id].recipients"
                            type="checkbox"
                            class="size-5 shrink-0"
                            :value="address"
                            :disabled="
                                choice[c.id].recipients.length >= RECIPIENTS &&
                                !choice[c.id].recipients.includes(address)
                            "
                            :data-test="`contact-${address}`"
                        /><bdi class="min-w-0 break-all">{{
                            address
                        }}</bdi></label
                    >
                    <p
                        v-if="
                            choice[c.id].reports.length > 0 &&
                            choice[c.id].recipients.length === 0
                        "
                        class="text-xs text-destructive"
                        data-test="no-recipient"
                    >
                        {{ $t('service_reports:send.no_recipient') }}
                    </p>
                </fieldset>
            </section>
            <section
                v-if="plan.left_out.length > 0"
                class="text-sm sm:col-span-2"
                data-test="not-sent"
            >
                <h3 class="font-medium">
                    {{ $t('service_reports:send.left_out') }}
                </h3>
                <ul class="mt-1 space-y-1 text-muted-foreground">
                    <li v-for="l in plan.left_out" :key="l.label">
                        <bdi class="font-mono text-xs">{{
                            l.label
                        }}</bdi><template v-if="l.project">
                            <bdi>{{ l.project }}</bdi></template
                        >:
                        {{ $t(`service_reports:send.reason.${l.reason}`) }}
                    </li>
                </ul>
            </section>
            <p
                v-if="mails.length > 0"
                class="text-sm sm:col-span-2"
                data-test="send-summary"
            >
                {{ $t('service_reports:send.summary', totals) }}
            </p>
        </template>
        <InputError class="sm:col-span-2" :message="error" />
    </FormDialog>
</template>
