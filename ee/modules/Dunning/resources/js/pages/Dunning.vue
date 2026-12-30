<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import DunningTabs from '../components/DunningTabs.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import DunningController from '@/actions/Modules/Dunning/Http/DunningController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import PdfPreview from '@/components/PdfPreview.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney, formatPlain } from '@/i18n/formats';
import { t } from '@/i18n/strings';

type Row = {
    invoice_id: string;
    number: string;
    company: string;
    due_date: string;
    overdue_days: number;
    open_minor: number;
    currency: string;
    last: { level_no: number; issued_on: string } | null;
    next: number | null;
    next_on: string | null;
    ready: boolean;
    /** Nothing shows that the client got the invoice. */
    undelivered: boolean;
    hold: { reason: string; until: string | null } | null;
};

const props = defineProps<{
    overdue: Row[];
    notices: {
        id: string;
        number: string;
        company: string;
        level_no: number;
        issued_on: string;
        pay_until: string;
        total_minor: number;
        currency: string;
        mails: { recipient: string; status: string }[];
    }[];
    hasLevels: boolean;
    canRun: boolean;
    canManage: boolean;
    canSeeInvoices: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('dunning:title'), href: DunningController.index() },
        ],
    }),
});

/** Most reminders the server issues in one go. */
const AT_ONCE = 100;
const ready = computed(() =>
    props.overdue.filter((r) => r.ready).slice(0, AT_ONCE),
);
const chosen = ref<string[]>([]);
// Never remind of what is no longer on the page.
watch(
    ready,
    (rows) =>
        (chosen.value = chosen.value.filter((id) =>
            rows.some((r) => r.invoice_id === id),
        )),
);
const form = useForm({
    items: [] as { invoice_id: string; level_no: number }[],
    send: false,
});

/** Addresses new for their customers (S-1845): the invoice goes along, so somebody looks at them first. */
const page = usePage();
const fresh = ref<string[]>([]);
const looked = ref(false);
const sending = {
    preserveScroll: true,
    onError: () => {
        const found = (page.flash as { new_recipients?: string[] })
            .new_recipients;

        if (found) {
            looked.value &&= found.every((a) => fresh.value.includes(a));
            fresh.value = found;
        }
    },
    onSuccess: () => {
        fresh.value = [];
        looked.value = false;
    },
};
const confirmed = () => (looked.value ? fresh.value : []);

function issue(send: boolean): void {
    form.items = ready.value
        .filter((r) => chosen.value.includes(r.invoice_id))
        .map((r) => ({ invoice_id: r.invoice_id, level_no: r.next ?? 0 }));
    form.send = send;
    form.transform((data) => ({
        ...data,
        confirmed_recipients: confirmed(),
    })).post(DunningController.issue.url(), sending);
}

const holding = ref<Row | null>(null);
const hold = useForm({ reason: '', until: '' });

function startHold(row: Row): void {
    hold.reset();
    hold.clearErrors();
    holding.value = row;
}

function saveHold(): void {
    if (holding.value) {
        hold.put(DunningController.hold.url(holding.value.invoice_id), {
            preserveScroll: true,
            onSuccess: () => (holding.value = null),
        });
    }
}

const again = useForm({});

function sendAgain(id: string): void {
    again
        .transform(() => ({ confirmed_recipients: confirmed() }))
        .post(DunningController.send.url(id), sending);
}

const newAddress = computed(
    () =>
        errorsOf(form).confirmed_recipients ??
        errorsOf(again).confirmed_recipients,
);
const errorsOf = (f: { errors: unknown }) =>
    f.errors as Record<string, string | undefined>;
</script>

<template>
    <Head :title="$t('dunning:title')" />

    <div class="space-y-8 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('dunning:title')"
                about="reminder"
                :description="$t('dunning:description')"
            />
        </div>
        <DunningTabs current="notices" :can-manage="canManage" />
        <p v-if="!hasLevels" class="text-sm" role="status">
            {{ $t('dunning:no_levels') }}
        </p>

        <div
            v-if="fresh.length"
            class="max-w-2xl space-y-2 rounded-lg border p-3"
            data-test="new-address"
        >
            <InputError :message="newAddress" />
            <label class="flex min-h-11 items-center gap-2 text-sm"
                ><input
                    v-model="looked"
                    type="checkbox"
                    data-test="address-checked"
                /><span
                    >{{ $t('dunning:addresses_checked') }}
                    <bdi v-for="a in fresh" :key="a" class="block">{{
                        a
                    }}</bdi></span
                ></label
            >
        </div>

        <section class="space-y-4">
            <h2 class="font-medium">{{ $t('dunning:overdue') }}</h2>
            <p v-if="overdue.length === 0" class="text-muted-foreground">
                {{ $t('dunning:empty') }} {{ $t('core:what.reminder.is') }}
            </p>
            <div v-else class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th v-if="canRun" class="px-3 py-2">
                                <span class="sr-only">{{
                                    $t('dunning:select')
                                }}</span>
                            </th>
                            <th
                                v-for="c in [
                                    'number',
                                    'company',
                                    'due_date',
                                    'open',
                                    'last',
                                    'next',
                                ]"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`dunning:field.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="r in overdue"
                            :key="r.invoice_id"
                            class="border-t"
                        >
                            <td v-if="canRun" class="px-3 py-2 text-center">
                                <input
                                    v-model="chosen"
                                    type="checkbox"
                                    :value="r.invoice_id"
                                    :disabled="!ready.includes(r)"
                                    :aria-label="`${$t('dunning:select')}: ${r.number}`"
                                />
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap">
                                <Link
                                    v-if="canSeeInvoices"
                                    class="text-link underline-offset-4 hover:underline"
                                    :href="
                                        InvoiceController.show.url(r.invoice_id)
                                    "
                                    ><bdi>{{ r.number }}</bdi></Link
                                >
                                <bdi v-else>{{ r.number }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ r.company }}</bdi>
                            </td>
                            <td class="px-3 py-2 whitespace-nowrap">
                                <bdi>{{ formatDay(r.due_date) }}</bdi>
                                <span class="block text-muted-foreground">{{
                                    $t('dunning:days_overdue', {
                                        count: r.overdue_days,
                                    })
                                }}</span>
                                <Badge
                                    v-if="r.undelivered"
                                    variant="secondary"
                                    class="mt-1 whitespace-normal"
                                    data-test="undelivered"
                                    >{{ $t('dunning:undelivered') }}</Badge
                                >
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{
                                    formatMoney(r.open_minor, r.currency)
                                }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                {{
                                    r.last
                                        ? $t('dunning:level_on', {
                                              level: r.last.level_no,
                                              date: formatDay(r.last.issued_on),
                                          })
                                        : ''
                                }}
                            </td>
                            <td class="space-y-1 px-3 py-2">
                                <template v-if="r.hold">
                                    <Badge variant="secondary">{{
                                        r.hold.until
                                            ? $t('dunning:held_until', {
                                                  date: formatDay(r.hold.until),
                                              })
                                            : $t('dunning:held')
                                    }}</Badge>
                                    <bdi class="block text-muted-foreground">{{
                                        r.hold.reason
                                    }}</bdi>
                                    <Button
                                        v-if="canRun"
                                        size="sm"
                                        variant="ghost"
                                        @click="
                                            router.delete(
                                                DunningController.release.url(
                                                    r.invoice_id,
                                                ),
                                                { preserveScroll: true },
                                            )
                                        "
                                        >{{ $t('dunning:release') }}</Button
                                    >
                                </template>
                                <template v-else>
                                    <span v-if="r.next && r.next_on">{{
                                        $t('dunning:level_on', {
                                            level: r.next,
                                            date: formatDay(r.next_on),
                                        })
                                    }}</span>
                                    <span
                                        v-else-if="hasLevels"
                                        class="text-muted-foreground"
                                        >{{ $t('dunning:last_level') }}</span
                                    >
                                    <Button
                                        v-if="canRun"
                                        size="sm"
                                        variant="ghost"
                                        :aria-label="`${$t('dunning:hold')}: ${r.number}`"
                                        @click="startHold(r)"
                                        >{{ $t('dunning:hold') }}</Button
                                    >
                                </template>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="canRun && ready.length" class="flex flex-wrap gap-2">
                <Button
                    :disabled="chosen.length === 0 || form.processing"
                    data-test="issue-send"
                    @click="issue(true)"
                    >{{ $t('dunning:issue_send') }}</Button
                >
                <Button
                    variant="secondary"
                    :disabled="chosen.length === 0 || form.processing"
                    data-test="issue"
                    @click="issue(false)"
                    >{{ $t('dunning:issue') }}</Button
                >
                <InputError
                    class="w-full"
                    :message="Object.values(errorsOf(form))[0]"
                />
            </div>
        </section>

        <section v-if="notices.length" class="space-y-4">
            <h2 class="font-medium">{{ $t('dunning:issued') }}</h2>
            <div class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in [
                                    'issued_on',
                                    'number',
                                    'company',
                                    'level',
                                    'total',
                                    'pay_until',
                                    'mails',
                                ]"
                                :key="c"
                                scope="col"
                                class="px-3 py-2 text-start font-medium"
                            >
                                {{ $t(`dunning:field.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="n in notices" :key="n.id" class="border-t">
                            <td class="px-3 py-2">
                                <bdi>{{ formatDay(n.issued_on) }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <a
                                    class="text-link underline-offset-4 hover:underline"
                                    :href="DunningController.pdf.url(n.id)"
                                    ><bdi>{{ n.number }}</bdi></a
                                >
                                <PdfPreview
                                    :url="DunningController.pdf.url(n.id)"
                                    :name="`${$t('dunning:title')} ${n.number}`"
                                    ><Button size="sm" variant="ghost">{{
                                        $t('core:preview.open')
                                    }}</Button></PdfPreview
                                >
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ n.company }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                {{ formatPlain(n.level_no) }}
                            </td>
                            <td
                                class="px-3 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{
                                    formatMoney(n.total_minor, n.currency)
                                }}</bdi>
                            </td>
                            <td class="px-3 py-2">
                                <bdi>{{ formatDay(n.pay_until) }}</bdi>
                            </td>
                            <td class="space-y-1 px-3 py-2">
                                <span
                                    v-for="(m, i) in n.mails"
                                    :key="i"
                                    class="block"
                                    ><bdi>{{ m.recipient }}</bdi
                                    >{{ ' '
                                    }}<Badge variant="secondary">{{
                                        $t(`dunning:mail.${m.status}`)
                                    }}</Badge></span
                                >
                                <Button
                                    v-if="canRun"
                                    size="sm"
                                    variant="ghost"
                                    :disabled="again.processing"
                                    :aria-label="`${$t('dunning:send')}: ${n.number}`"
                                    :data-test="`send-${n.number}`"
                                    @click="sendAgain(n.id)"
                                    >{{ $t('dunning:send') }}</Button
                                >
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <InputError :message="errorsOf(again).items" />
        </section>
    </div>

    <FormDialog
        :open="holding !== null"
        :title="$t('dunning:hold')"
        :description="$t('dunning:hold_description')"
        :save="$t('dunning:hold')"
        :processing="hold.processing"
        @update:open="holding = null"
        @submit="saveHold"
    >
        <TextField
            v-model="hold.reason"
            class="sm:col-span-2"
            name="reason"
            :maxlength="500"
            :label="$t('dunning:field.reason')"
            :errors="errorsOf(hold)"
            required
        />
        <TextField
            v-model="hold.until"
            name="until"
            type="date"
            :label="$t('dunning:field.until')"
            :errors="errorsOf(hold)"
        />
    </FormDialog>
</template>
