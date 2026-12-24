<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import InboundTabs from '../components/InboundTabs.vue';
import ManualInvoice from '../components/ManualInvoice.vue';
import MarkPaid from '../components/MarkPaid.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import IncomingInvoiceController from '@/actions/Modules/EinvoiceInbound/Http/IncomingInvoiceController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';

const props = defineProps<{
    invoices: {
        id: string;
        number: string;
        supplier: string;
        kind: string;
        issue_date: string;
        due_date: string | null;
        currency: string;
        gross_minor: number;
        status: string;
        problems: number;
        by_hand: boolean;
        /** Null for what needs no payment. */
        payment: 'open' | 'paid' | null;
        paid_on: string | null;
    }[];
    /** Only what is still to be paid is listed. */
    open: boolean;
    canPay: boolean;
    today: string;
    currency: string;
    canReceive: boolean;
    canManageMailbox: boolean;
    mailboxFails: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('einvoice_inbound:title'),
                href: IncomingInvoiceController.index(),
            },
        ],
    }),
});

const form = useForm({ file: null as File | null });

// Several at once, so that old bills are cleared in one step (S-1754). Only what is listed and open counts.
const payable = computed(() =>
    props.invoices.filter((i) => i.payment === 'open').map((i) => i.id),
);
const picked = ref<string[]>([]);
const chosen = computed(() =>
    picked.value.filter((id) => payable.value.includes(id)),
);
const all = computed({
    get: () =>
        payable.value.length > 0 &&
        chosen.value.length === payable.value.length,
    set: (on) => (picked.value = on ? payable.value : []),
});

// The server chooses them, so old ones beyond the newest page are found too.
function onlyOpen(on: boolean): void {
    router.get(IncomingInvoiceController.index.url(), on ? { open: 1 } : {}, {
        preserveScroll: true,
        preserveState: true,
    });
}
</script>

<template>
    <Head :title="$t('einvoice_inbound:title')" />

    <div class="space-y-6 px-4 py-6">
        <Heading
            :title="$t('einvoice_inbound:title')"
            :description="$t('einvoice_inbound:description')"
        />
        <InboundTabs current="invoices" :can-manage="canManageMailbox" />
        <p
            v-if="mailboxFails"
            class="rounded-lg border border-destructive p-4 text-sm"
            role="alert"
        >
            {{ $t('einvoice_inbound:mailbox.fails') }}
        </p>
        <form
            v-if="canReceive"
            class="grid max-w-xl gap-1.5 rounded-lg border p-4"
            @submit.prevent="form.post(IncomingInvoiceController.store.url())"
        >
            <Label for="einvoice-file">{{ $t('einvoice_inbound:file') }}</Label>
            <div class="flex flex-wrap items-center gap-2">
                <input
                    id="einvoice-file"
                    type="file"
                    name="file"
                    accept="application/pdf,text/xml,application/xml,.xml,.pdf"
                    class="block text-sm file:me-3 file:rounded-md file:border file:border-input file:bg-transparent file:px-3 file:py-1.5 file:text-foreground"
                    @change="
                        form.file =
                            ($event.target as HTMLInputElement).files?.[0] ??
                            null
                    "
                />
                <Button
                    type="submit"
                    :disabled="!form.file || form.processing"
                    data-test="upload-einvoice"
                    >{{ $t('einvoice_inbound:upload') }}</Button
                >
            </div>
            <p class="text-sm text-muted-foreground">
                {{ $t('einvoice_inbound:file_help') }}
            </p>
            <InputError :message="form.errors.file" />
        </form>
        <ManualInvoice v-if="canReceive" :currency="currency" />

        <div
            v-if="invoices.length || open"
            class="flex flex-wrap items-center gap-4"
        >
            <label class="flex min-h-10 items-center gap-2 text-sm"
                ><input
                    type="checkbox"
                    class="size-4"
                    :checked="open"
                    data-test="only-open"
                    @change="
                        onlyOpen(($event.target as HTMLInputElement).checked)
                    "
                />{{ $t('einvoice_inbound:pay.only_open') }}</label
            >
            <MarkPaid
                v-if="canPay"
                :ids="chosen"
                :today="today"
                @paid="picked = []"
            />
        </div>
        <p v-if="invoices.length === 0" class="text-muted-foreground">
            {{
                open
                    ? $t('einvoice_inbound:pay.none_open')
                    : $t('einvoice_inbound:empty')
            }}
        </p>
        <div v-else class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th v-if="canPay" scope="col" class="w-0 px-1">
                            <label
                                class="flex size-10 items-center justify-center"
                                ><input
                                    v-model="all"
                                    type="checkbox"
                                    class="size-4"
                                    :disabled="payable.length === 0"
                                    :aria-label="
                                        $t('einvoice_inbound:pay.choose_all')
                                    "
                                    data-test="choose-all"
                            /></label>
                        </th>
                        <th
                            v-for="c in [
                                'number',
                                'supplier',
                                'issue_date',
                                'due_date',
                                'gross',
                                'status',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-3 py-2 text-start font-medium"
                        >
                            {{ $t(`einvoice_inbound:field.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="i in invoices" :key="i.id" class="border-t">
                        <td v-if="canPay" class="px-1">
                            <label
                                v-if="i.payment === 'open'"
                                class="flex size-10 items-center justify-center"
                                ><input
                                    v-model="picked"
                                    type="checkbox"
                                    class="size-4"
                                    :value="i.id"
                                    :aria-label="
                                        $t('einvoice_inbound:pay.choose', {
                                            number: i.number,
                                        })
                                    "
                                    data-test="choose"
                            /></label>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <Link
                                class="inline-flex min-h-6 items-center text-primary underline-offset-4 hover:underline pointer-coarse:min-h-10"
                                :href="IncomingInvoiceController.show.url(i.id)"
                                ><bdi>{{ i.number }}</bdi></Link
                            >
                            <span
                                v-if="i.kind === 'credit_note'"
                                class="block text-muted-foreground"
                                >{{
                                    $t('einvoice_inbound:kind.credit_note')
                                }}</span
                            >
                        </td>
                        <td class="px-3 py-2">
                            <bdi>{{ i.supplier }}</bdi>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <bdi>{{ formatDay(i.issue_date) }}</bdi>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap">
                            <bdi v-if="i.due_date">{{
                                formatDay(i.due_date)
                            }}</bdi>
                        </td>
                        <td class="px-3 py-2 whitespace-nowrap tabular-nums">
                            <bdi>{{
                                formatMoney(i.gross_minor, i.currency)
                            }}</bdi>
                        </td>
                        <td class="px-3 py-2">
                            <Badge
                                class="me-1"
                                :variant="
                                    i.status === 'received'
                                        ? 'default'
                                        : 'secondary'
                                "
                                >{{
                                    $t(`einvoice_inbound:status.${i.status}`)
                                }}</Badge
                            >
                            <Badge
                                v-if="i.by_hand"
                                class="me-1"
                                variant="outline"
                                >{{
                                    $t('einvoice_inbound:manual.badge')
                                }}</Badge
                            >
                            <Badge
                                v-if="i.payment"
                                class="me-1"
                                :variant="
                                    i.payment === 'paid'
                                        ? 'secondary'
                                        : 'outline'
                                "
                                >{{
                                    $t(
                                        `einvoice_inbound:payment.${i.payment}`,
                                        {
                                            date: i.paid_on
                                                ? formatDay(i.paid_on)
                                                : '',
                                        },
                                    )
                                }}</Badge
                            >
                            <Badge v-if="i.problems" variant="outline">{{
                                $t('einvoice_inbound:problems')
                            }}</Badge>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
