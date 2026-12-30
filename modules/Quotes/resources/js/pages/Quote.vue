<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import ProjectController from '@/actions/Modules/Projects/Http/ProjectController';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import PdfPreview from '@/components/PdfPreview.vue';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import LookChoice from '@/components/LookChoice.vue';
import SecondLook from '@/components/SecondLook.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay, formatMoney } from '@/i18n/formats';
import { formatDecimal } from '@/lib/decimal';
import { looked } from '@/lib/secondLook';
import type { Looks } from '@/lib/secondLook';
import { t } from '@/i18n/strings';
import CostingDialog from '../components/CostingDialog.vue';
import QuoteFiles from '../components/QuoteFiles.vue';
import QuoteForm from '../components/QuoteForm.vue';
import { marginPercent, shown } from '../figures';
import type { CatalogChoice, Role, Version } from '../types';

type QuoteData = {
    id: string;
    number: string;
    title: string;
    currency: string;
    company: string;
    project: { id: string; number: string; name: string } | null;
    invoice_id: string | null;
    invoiced: boolean;
    versions: { version: number; status: string }[];
};

const props = defineProps<{
    quote: QuoteData;
    version: Version;
    /** The yes of a second person the draft needs from an amount on (S-1890). */
    looks?: Looks;
    roles: Role[];
    /** Quotes a draft can start from; null where nobody writes drafts. */
    past?: { value: string; text: string }[] | null;
    textBlocks?: {
        id: string;
        kind: string;
        locale: string;
        name: string;
        body: string;
    }[];
    textLocale?: string | null;
    /** The look this draft can choose (S-1853). */
    look?: InstanceType<typeof LookChoice>['$props']['look'] | null;
    /** Items of the catalogue a line of a draft can be taken from. */
    catalog?: CatalogChoice[];
    /** Customers a copy can be for; empty for who writes no quotes. */
    companies: { value: string; text: string }[];
    recipients: string[];
    deliveries: {
        id: string;
        recipient: string;
        kind: string;
        status: string;
        at: string | null;
    }[];
    today: string;
    /** The own fields of projects the user is asked for when the project starts (BL-104). */
    projectFields: {
        id: string;
        name: string;
        type: string;
        options: string[];
        required: boolean;
    }[];
    /** A link just made; shown once. */
    link: string | null;
    /** The last day the link works. */
    linkUntil: string | null;
    hasLinks: boolean;
    /** The policy for external sharing is on: a link names its recipient. */
    linkNeedsRecipient: boolean;
    can: {
        create: boolean;
        send: boolean;
        convert: boolean;
        invoice: boolean;
        /** A part before the work is done (S-1823). */
        down_payment?: boolean;
        costs: boolean;
        contacts: boolean;
        /** May make the order confirmation (S-1731). */
        confirm?: boolean;
    };
    confirmation?: { number: string; issued_on: string } | null;
    /** What was delivered and what is left of the accepted lines (S-1731). */
    deliveryNotes?: {
        id: string;
        number: string;
        issued_on: string;
        cancelled: boolean;
    }[];
    toDeliver?: {
        position: number;
        description: string;
        unit: string;
        remaining: string;
    }[];
}>();

defineOptions({
    layout: (page: { quote: QuoteData }) => ({
        breadcrumbs: [
            { title: t('quotes:title'), href: QuoteController.index() },
            {
                title: page.quote.number,
                href: QuoteController.show(page.quote.id),
            },
        ],
    }),
});

const money = (minor: number): string =>
    formatMoney(minor, props.quote.currency);
const latest = computed(
    () => props.quote.versions[props.quote.versions.length - 1].version,
);
const isLatest = computed(() => props.version.version === latest.value);
const accepted = computed(() =>
    props.quote.versions.some((v) => v.status === 'accepted'),
);
/** The newest version the customer got, the only one to decide on. */
const lastSent = computed(() =>
    props.quote.versions.filter((v) => v.status !== 'draft').at(-1),
);
const decidable = computed(
    () =>
        lastSent.value?.version === props.version.version &&
        ['sent', 'expired'].includes(props.version.status),
);
const open = computed(() => isLatest.value && props.version.status === 'sent');
const draft = computed(
    () => isLatest.value && props.version.status === 'draft',
);
const extras = computed(() =>
    props.version.lines.filter((l) => l.choice !== 'included'),
);
const query = computed(() => ({
    query: { version: String(props.version.version) },
}));

const editing = ref(false);
const readingCosting = ref(false);
const editButton = useTemplateRef<{ $el: HTMLElement }>('editButton');

async function closeEditor(): Promise<void> {
    editing.value = false;
    // Back to where the editor was opened.
    await nextTick();
    editButton.value?.$el.focus?.();
}
type Dialog =
    | 'send'
    | 'decide'
    | 'project'
    | 'discard'
    | 'duplicate'
    | 'invoice'
    | 'advance';
const dialog = ref<'' | Dialog>('');
const visible = (name: Dialog) =>
    computed({
        get: () => dialog.value === name,
        set: (on: boolean) => (dialog.value = on ? name : ''),
    });
const sending = visible('send');
const deciding = visible('decide');
const making = visible('project');
const discarding = visible('discard');
const duplicating = visible('duplicate');
// A delivery note offers what is left of each line; zero leaves a line out (S-1731).
const delivering = ref(false);
const delivery = useForm({ quantities: {} as Record<number, string> });

function openDelivery(): void {
    delivery.quantities = Object.fromEntries(
        (props.toDeliver ?? []).map((l) => [l.position, l.remaining]),
    );
    delivery.clearErrors();
    delivering.value = true;
}

function makeDelivery(): void {
    delivery.post(QuoteController.deliver.url(props.quote.id), {
        preserveScroll: true,
        onSuccess: () => (delivering.value = false),
    });
}

const deliveryErrors = computed(
    () => delivery.errors as Record<string, string | undefined>,
);

// A wrong delivery note is taken back with a reason; its quantities are open again.
const takingBack = ref<{ id: string; number: string } | null>(null);
const takeBack = useForm({ reason: '' });
const takeBackErrors = computed(
    () => takeBack.errors as Record<string, string | undefined>,
);

function askTakeBack(note: { id: string; number: string }): void {
    takeBack.reset();
    takeBack.clearErrors();
    takingBack.value = note;
}

function cancelDelivery(): void {
    if (takingBack.value) {
        takeBack.post(
            QuoteController.cancelDelivery.url({
                quote: props.quote.id,
                note: takingBack.value.id,
            }),
            {
                preserveScroll: true,
                onSuccess: () => (takingBack.value = null),
            },
        );
    }
}

// The order confirmation is made once and never changes, so it asks before (S-1731).
const confirming = ref(false);
const confirmForm = useForm({});

function makeConfirmation(): void {
    confirmForm.post(QuoteController.confirm.url(props.quote.id), {
        preserveScroll: true,
        onSuccess: () => (confirming.value = false),
    });
}

const duplicate = useForm({ company_id: '' });

function duplicateNow(): void {
    duplicate.post(QuoteController.duplicate.url(props.quote.id), close);
}
const close = {
    onSuccess: () => {
        dialog.value = '';
        // A later acceptance never makes an invoice by accident.
        alsoInvoice.value = false;
    },
};

// Nobody is ticked: whoever gets the mail can accept the quote.
const send = useForm({
    recipients: [] as string[],
    other: '',
    cc: '',
    bcc: '',
    subject: '',
    message: '',
    save_contacts: false,
    seen: '',
});

/** Addresses typed into one field, separated by comma, semicolon or space. */
const typed = (text: string): string[] => text.split(/[\s,;]+/).filter(Boolean);

// What the person sees when the dialog opens is what they send or decide on; a page read anew behind it does not
// change that (S-1946). After a refusal over a change, the dialog shows the quote as it is now.
watch(dialog, (name) => {
    if (name === 'send') {
        send.seen = props.version.seen;
    } else if (name === 'decide') {
        decision.version = props.version.version;
    }
});

function sendNow(): void {
    send.transform(({ other, cc, bcc, ...data }) => ({
        ...data,
        recipients: [...data.recipients, ...typed(other)],
        cc: typed(cc),
        bcc: typed(bcc),
    })).post(QuoteController.send.url(props.quote.id), {
        ...close,
        onError: async (errors: Record<string, string>) => {
            if (errors.quote) {
                await nextTick();
                send.seen = props.version.seen;
            }
        },
    });
}

/** The first message of a list field, whichever entry it is about. */
const listError = (form: { errors: unknown }, field: string) =>
    Object.entries(errorsOf(form)).find(([key]) => key.startsWith(field))?.[1];

/** An alternative takes the place of an item, so only one per item. */
function take(position: number, on: boolean): void {
    const at = (p: number) =>
        props.version.lines.find((l) => l.position === p)?.replaces;
    decision.positions = decision.positions.filter(
        (p) => p !== position && !(on && at(p) && at(p) === at(position)),
    );

    if (on) {
        decision.positions.push(position);
    }
}

// BL-127: while the policy for external sharing is on, the address comes first.
const linking = useForm({ recipient: '' });
const naming = ref(false);

function makeLink(): void {
    linking.post(QuoteController.link.url(props.quote.id), {
        preserveScroll: true,
        onSuccess: () => (naming.value = false),
    });
}

function askLink(): void {
    if (!props.linkNeedsRecipient) {
        makeLink();

        return;
    }

    linking.reset();
    linking.clearErrors();
    naming.value = true;
}

const ending = useForm({});
const discard = useForm({});
const decision = useForm({
    version: 0,
    decision: 'accept',
    decided_on: props.today,
    name: '',
    note: '',
    positions: [] as number[],
    // Only used with "Also create the invoice draft": the day of service stated on the draft.
    service_from: props.today,
    service_to: props.today,
});
const project = useForm({
    name: props.quote.title,
    start_date: props.today,
    fields: Object.fromEntries(props.projectFields.map((f) => [f.id, ''])),
});
// The acceptance and the invoice draft in one step (S-1720).
const alsoInvoice = ref(false);
const invoicing = visible('invoice');
const invoice = useForm({
    service_from: props.today,
    service_to: props.today,
});
const advancing = visible('advance');
const advance = useForm({ how: 'percent', percent: '30', amount: '' });
function errorsOf(form: { errors: unknown }) {
    return form.errors as Record<string, string | undefined>;
}
</script>

<template>
    <Head :title="quote.number" />

    <!-- The draft editor: a page of its own, as on an invoice (S-1703). -->
    <QuoteForm
        v-if="editing"
        :quote-id="quote.id"
        :title="quote.title"
        :version="version"
        :roles="roles"
        :costs="can.costs"
        :past="past ?? null"
        :text-blocks="textBlocks"
        :text-locale="textLocale ?? undefined"
        :catalog="catalog"
        @close="closeEditor"
    />

    <div v-else class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <Heading
                    :title="quote.title"
                    about="quote"
                    :description="`${quote.number} v${version.version}, ${quote.company}`"
                />
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <Badge variant="secondary" data-test="quote-status">{{
                        $t(`quotes:status.${version.status}`)
                    }}</Badge>
                    <span
                        >{{ $t('quotes:field.valid_until') }}
                        <bdi>{{ formatDay(version.valid_until) }}</bdi></span
                    >
                    <Link
                        v-if="quote.project"
                        :href="ProjectController.show(quote.project.id)"
                        class="text-link underline-offset-4 hover:underline"
                        >{{
                            $t('quotes:project_of', {
                                number: quote.project.number,
                            })
                        }}</Link
                    >
                    <Link
                        v-if="quote.invoice_id"
                        :href="InvoiceController.show(quote.invoice_id)"
                        class="text-link underline-offset-4 hover:underline"
                        data-test="quote-invoice-link"
                        >{{ $t('quotes:invoice.open') }}</Link
                    >
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button as-child variant="secondary"
                    ><a :href="QuoteController.pdf.url(quote.id, query)">{{
                        $t('quotes:download.pdf')
                    }}</a></Button
                >
                <PdfPreview
                    :url="QuoteController.pdf.url(quote.id, query)"
                    :name="`${$t('quotes:document.quote')} ${quote.number}`"
                    ><Button variant="ghost" data-test="preview">{{
                        $t('core:preview.open')
                    }}</Button></PdfPreview
                >
                <Button
                    v-if="version.status !== 'draft'"
                    as-child
                    variant="secondary"
                    ><a :href="QuoteController.docx.url(quote.id, query)">{{
                        $t('quotes:download.docx')
                    }}</a></Button
                >
                <Button v-if="can.costs" as-child variant="secondary"
                    ><a :href="QuoteController.costing.url(quote.id, query)">{{
                        $t('quotes:download.costing')
                    }}</a></Button
                >
                <Button
                    v-if="can.create && isLatest && !accepted"
                    ref="editButton"
                    variant="secondary"
                    data-test="edit-quote"
                    @click="editing = true"
                    >{{
                        version.status === 'draft'
                            ? $t('quotes:edit')
                            : $t('quotes:edit_sent')
                    }}</Button
                >
                <Button
                    v-if="can.create"
                    variant="secondary"
                    data-test="duplicate-quote"
                    @click="duplicating = true"
                    >{{ $t('quotes:duplicate') }}</Button
                >
                <Button
                    v-if="can.create && isLatest && version.status === 'draft'"
                    variant="ghost"
                    @click="discarding = true"
                    >{{ $t('quotes:discard') }}</Button
                >
                <Button
                    v-if="can.send && open"
                    variant="secondary"
                    :disabled="linking.processing"
                    data-test="copy-link"
                    @click="askLink"
                    >{{ $t('quotes:link') }}</Button
                >
                <Button
                    v-if="hasLinks"
                    variant="ghost"
                    :disabled="ending.processing"
                    data-test="end-links"
                    @click="
                        ending.delete(QuoteController.endLinks.url(quote.id), {
                            preserveScroll: true,
                        })
                    "
                    >{{ $t('quotes:end_links') }}</Button
                >
                <Button
                    v-if="can.send && !accepted && decidable"
                    variant="secondary"
                    data-test="decide-quote"
                    @click="deciding = true"
                    >{{ $t('quotes:decide') }}</Button
                >
                <Button
                    v-if="
                        can.send && (open || (draft && looked(looks, 'send')))
                    "
                    :disabled="version.problems.length > 0"
                    data-test="send-quote"
                    @click="sending = true"
                    >{{ $t('quotes:send') }}</Button
                >
                <Button
                    v-if="
                        can.convert &&
                        version.status === 'accepted' &&
                        !quote.project
                    "
                    :variant="
                        can.invoice && !quote.invoiced ? 'secondary' : 'default'
                    "
                    data-test="quote-project"
                    @click="making = true"
                    >{{ $t('quotes:project') }}</Button
                >
                <Button
                    v-if="
                        can.invoice &&
                        version.status === 'accepted' &&
                        !quote.invoiced
                    "
                    data-test="quote-invoice"
                    @click="invoicing = true"
                    >{{ $t('quotes:invoice.create') }}</Button
                >
                <Button
                    v-if="
                        can.down_payment &&
                        version.status === 'accepted' &&
                        !quote.invoiced
                    "
                    variant="secondary"
                    data-test="quote-down-payment"
                    @click="advancing = true"
                    >{{ $t('quotes:down_payment.create') }}</Button
                >
                <template v-if="version.status === 'accepted'">
                    <Button v-if="confirmation" as-child variant="secondary"
                        ><a
                            :href="
                                QuoteController.confirmationPdf.url(quote.id)
                            "
                            data-test="confirmation-pdf"
                            download
                            >{{
                                $t('quotes:confirmation.download', {
                                    number: confirmation.number,
                                })
                            }}</a
                        ></Button
                    >
                    <template v-else>
                        <Button as-child variant="ghost"
                            ><a
                                :href="
                                    QuoteController.confirmationPdf.url(
                                        quote.id,
                                    )
                                "
                                data-test="confirmation-preview"
                                download
                                >{{ $t('quotes:confirmation.preview') }}</a
                            ></Button
                        >
                        <Button
                            v-if="can.confirm"
                            variant="secondary"
                            data-test="quote-confirm"
                            @click="confirming = true"
                            >{{ $t('quotes:confirmation.make') }}</Button
                        >
                    </template>
                </template>
            </div>
        </div>

        <section
            v-if="deliveryNotes?.length || toDeliver?.length"
            class="space-y-2"
            data-test="deliveries"
        >
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-lg font-semibold">
                    {{ $t('quotes:delivery.title') }}
                </h2>
                <Button
                    v-if="can.confirm && toDeliver?.length"
                    size="sm"
                    variant="secondary"
                    data-test="make-delivery"
                    @click="openDelivery"
                    >{{ $t('quotes:delivery.make') }}</Button
                >
            </div>
            <ul v-if="deliveryNotes?.length" class="space-y-1 text-sm">
                <li v-for="n in deliveryNotes" :key="n.id">
                    <a
                        :href="
                            QuoteController.deliveryPdf.url({
                                quote: quote.id,
                                note: n.id,
                            })
                        "
                        class="inline-flex min-h-6 items-center underline underline-offset-4 pointer-coarse:min-h-10"
                        :data-test="`delivery-${n.number}`"
                        download
                        ><bdi>{{ n.number }}</bdi></a
                    >
                    <bdi class="ms-2 text-muted-foreground"
                        >· {{ formatDay(n.issued_on) }}</bdi
                    >
                    <span v-if="n.cancelled" class="text-muted-foreground"
                        >· {{ $t('quotes:delivery.cancelled') }}</span
                    >
                    <Button
                        v-else-if="can.confirm"
                        size="sm"
                        variant="ghost"
                        :data-test="`delivery-cancel-${n.number}`"
                        :aria-label="`${$t('quotes:delivery.cancel')}: ${n.number}`"
                        @click="askTakeBack(n)"
                        >{{ $t('quotes:delivery.cancel') }}</Button
                    >
                </li>
            </ul>
        </section>

        <SecondLook
            v-if="looks && isLatest"
            :looks="looks"
            action="send"
            :ask="can.send ? QuoteController.askLook.url(quote.id) : null"
            :seen="version.seen"
            :answer="
                (look) =>
                    QuoteController.decideLook.url({ quote: quote.id, look })
            "
        />
        <InputError :message="errorsOf(linking).quote" />
        <div v-if="link" class="space-y-2 rounded-lg border p-4 text-sm">
            <p>{{ $t('quotes:link_shown') }}</p>
            <p v-if="linkUntil">
                {{ $t('quotes:link_until', { date: formatDay(linkUntil) }) }}
            </p>
            <p class="font-mono break-all select-all" data-test="quote-link">
                <bdi>{{ link }}</bdi>
            </p>
        </div>
        <nav
            v-if="quote.versions.length > 1"
            class="flex flex-wrap gap-2"
            :aria-label="$t('quotes:field.version')"
        >
            <Button
                v-for="v in quote.versions"
                :key="v.version"
                as-child
                size="sm"
                :variant="v.version === version.version ? 'secondary' : 'ghost'"
                ><Link
                    :href="
                        QuoteController.show(quote.id, {
                            query: { version: String(v.version) },
                        })
                    "
                    :aria-current="
                        v.version === version.version ? 'page' : undefined
                    "
                    >{{ $t('quotes:version', { version: v.version }) }}
                    {{ $t(`quotes:status.${v.status}`) }}</Link
                ></Button
            >
        </nav>

        <div
            v-if="version.problems.length"
            class="space-y-1 rounded-lg border border-destructive/50 p-4 text-sm"
        >
            <p class="font-medium">{{ $t('quotes:problems') }}</p>
            <ul class="list-disc ps-5">
                <li v-for="p in version.problems" :key="p">{{ p }}</li>
            </ul>
        </div>
        <p
            v-if="version.tax_changes"
            class="rounded-lg border border-warning/50 p-4 text-sm"
            data-test="tax-changes"
        >
            {{ $t('quotes:tax_changes') }}
        </p>
        <p v-if="version.decided_on" class="text-sm">
            {{
                $t(`quotes:${version.status}`, {
                    date: formatDay(version.decided_on),
                    name: version.decided_name ?? quote.company,
                })
            }}
            <span v-if="version.online">{{
                version.online.recipient
                    ? $t('quotes:online.mailed', {
                          recipient: version.online.recipient,
                      })
                    : $t('quotes:online.handed', {
                          name: version.online.name,
                      })
            }}</span>
            <span v-if="version.decision_note" class="text-muted-foreground"
                ><bdi>{{ version.decision_note }}</bdi></span
            >
        </p>
        <p v-if="version.buyer" class="text-sm" data-test="quote-buyer">
            {{ $t('quotes:buyer') }}
            <bdi>{{ version.buyer.name }}</bdi>,
            <bdi>{{ version.buyer.address }}</bdi>
        </p>
        <p v-if="version.intro" class="text-sm whitespace-pre-line">
            <bdi>{{ version.intro }}</bdi>
        </p>

        <LookChoice v-if="look" :key="look.value" :look="look" />

        <section class="space-y-3">
            <h2 class="font-medium">{{ $t('quotes:lines') }}</h2>
            <div
                v-if="version.lines.length === 0"
                class="space-y-3 rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground"
                data-test="no-lines"
            >
                <p>{{ $t('quotes:no_lines') }}</p>
                <Button
                    v-if="can.create && isLatest && version.status === 'draft'"
                    data-test="add-lines"
                    @click="editing = true"
                    >{{ $t('quotes:add_lines') }}</Button
                >
            </div>
            <div v-else class="relative overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th
                                v-for="c in [
                                    'position',
                                    'description',
                                    'quantity',
                                    'unit_price',
                                    'discount',
                                    'sales',
                                    ...(can.costs ? ['cost', 'margin'] : []),
                                ]"
                                :key="c"
                                scope="col"
                                class="px-4 py-2 text-start font-medium"
                            >
                                {{ $t(`quotes:costing.${c}`) }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="l in version.lines"
                            :key="l.id"
                            class="border-t"
                        >
                            <td class="px-4 py-2">{{ l.position }}</td>
                            <td class="px-4 py-2">
                                <bdi>{{ l.description }}</bdi>
                                <Badge
                                    v-if="l.choice !== 'included'"
                                    class="ms-2"
                                    variant="outline"
                                    >{{
                                        l.chosen
                                            ? $t('quotes:took')
                                            : $t(`quotes:choice.${l.choice}`)
                                    }}</Badge
                                >
                                <span
                                    v-if="l.replaces"
                                    class="block text-muted-foreground"
                                    >{{
                                        $t('quotes:replaces', {
                                            position: l.replaces,
                                        })
                                    }}</span
                                >
                            </td>
                            <td
                                class="px-4 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{ shown(l.quantity) }}</bdi>
                                {{ $t(`invoices:unit.${l.unit}`) }}
                            </td>
                            <td class="px-4 py-2 tabular-nums">
                                <bdi>{{ shown(l.unit_price, 2) }}</bdi>
                            </td>
                            <td class="px-4 py-2 tabular-nums">
                                <bdi v-if="l.discount !== '0'"
                                    >{{ shown(l.discount) }} %</bdi
                                >
                            </td>
                            <td
                                class="px-4 py-2 whitespace-nowrap tabular-nums"
                            >
                                <bdi>{{ money(l.net_minor) }}</bdi>
                            </td>
                            <template v-if="can.costs">
                                <td
                                    class="px-4 py-2 whitespace-nowrap tabular-nums"
                                >
                                    <bdi v-if="l.cost_minor != null">{{
                                        money(l.cost_minor)
                                    }}</bdi>
                                </td>
                                <td
                                    class="px-4 py-2 whitespace-nowrap tabular-nums"
                                >
                                    <bdi v-if="l.cost_minor != null">{{
                                        money(l.net_minor - l.cost_minor)
                                    }}</bdi>
                                </td>
                            </template>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="flex flex-wrap gap-6">
            <dl
                class="grid grid-cols-[auto_auto] gap-x-6 gap-y-1 text-sm tabular-nums"
                data-test="quote-totals"
            >
                <template v-if="version.discount_minor">
                    <dt>{{ $t('quotes:costing.subtotal') }}</dt>
                    <dd class="text-end">
                        <bdi>{{ money(version.subtotal_minor) }}</bdi>
                    </dd>
                    <dt>
                        {{ $t('quotes:costing.total_discount') }}
                        <bdi>{{ shown(version.discount) }} %</bdi>
                    </dt>
                    <dd class="text-end">
                        <bdi>{{ money(-version.discount_minor) }}</bdi>
                    </dd>
                </template>
                <dt class="font-medium">{{ $t('quotes:field.net') }}</dt>
                <dd class="text-end font-medium">
                    <bdi>{{ money(version.net_minor) }}</bdi>
                </dd>
                <template v-if="version.gross_minor !== null">
                    <dt>{{ $t('quotes:tax') }}</dt>
                    <dd class="text-end" data-test="quote-tax">
                        <bdi>{{
                            money(version.gross_minor - version.net_minor)
                        }}</bdi>
                    </dd>
                    <dt>{{ $t('quotes:gross') }}</dt>
                    <dd class="text-end">
                        <bdi>{{ money(version.gross_minor) }}</bdi>
                    </dd>
                </template>
            </dl>
            <section
                v-if="
                    version.cost_minor !== undefined &&
                    version.margin_minor !== undefined
                "
                class="space-y-1 rounded-lg border p-4 text-sm"
                data-test="quote-costing"
            >
                <h2 class="font-medium">
                    {{ $t('quotes:costing.title') }}
                </h2>
                <dl
                    class="grid grid-cols-[auto_auto] gap-x-6 gap-y-1 tabular-nums"
                >
                    <dt>{{ $t('quotes:costing.cost') }}</dt>
                    <dd class="text-end">
                        <bdi>{{ money(version.cost_minor) }}</bdi>
                    </dd>
                    <dt>{{ $t('quotes:costing.margin') }}</dt>
                    <dd class="text-end">
                        <bdi>{{ money(version.margin_minor) }}</bdi>
                        <bdi class="ms-2 text-muted-foreground">{{
                            marginPercent(
                                version.margin_minor,
                                version.net_minor,
                            )
                        }}</bdi>
                    </dd>
                </dl>
                <p v-if="version.cost_missing" class="text-destructive">
                    {{ $t('quotes:cost_missing') }}
                </p>
                <template v-if="can.create && isLatest && !accepted">
                    <Button
                        variant="link"
                        class="h-auto p-0"
                        data-test="read-costing"
                        @click="readingCosting = true"
                        >{{ $t('quotes:costing_read.open') }}</Button
                    >
                    <CostingDialog
                        v-model:open="readingCosting"
                        :quote-id="quote.id"
                        :currency="quote.currency"
                        :version="version.version"
                    />
                </template>
            </section>
        </div>
        <p v-if="version.closing" class="text-sm whitespace-pre-line">
            <bdi>{{ version.closing }}</bdi>
        </p>
        <QuoteFiles
            v-if="version.files.length || (can.create && draft)"
            :quote-id="quote.id"
            :files="version.files"
            :draft="can.create && draft"
            :next="can.create && open"
        />
        <section v-if="deliveries.length" class="space-y-2 text-sm">
            <h2 class="font-medium">{{ $t('quotes:deliveries') }}</h2>
            <ul>
                <li v-for="d in deliveries" :key="d.id">
                    <bdi>{{ d.recipient }}</bdi><template
                        v-if="d.kind !== 'to'"
                    >
                        ({{ $t(`quotes:delivery_kind.${d.kind}`) }})</template
                    >, {{ $t(`quotes:delivery.${d.status}`)
                    }}<template v-if="d.at"
                        >, <bdi>{{ formatDateTime(d.at) }}</bdi></template
                    >
                </li>
            </ul>
        </section>
    </div>

    <FormDialog
        v-model:open="naming"
        :title="$t('quotes:link')"
        :description="$t('core:external_sharing.copy_recipient_hint')"
        :save="$t('quotes:link')"
        :processing="linking.processing"
        @submit="makeLink"
    >
        <TextField
            v-model="linking.recipient"
            class="sm:col-span-2"
            name="recipient"
            type="email"
            required
            :label="$t('core:external_sharing.copy_recipient')"
            :errors="linking.errors"
        />
    </FormDialog>

    <FormDialog
        v-model:open="sending"
        :title="$t('quotes:send')"
        :description="$t('quotes:send_description')"
        :save="$t('quotes:send')"
        :processing="send.processing"
        @submit="sendNow"
    >
        <div
            v-if="errorsOf(send).quote"
            class="space-y-1 rounded-lg border p-3 text-sm sm:col-span-2"
            data-test="send-changed"
        >
            <InputError :message="errorsOf(send).quote" />
            <template v-if="version.buyer">
                <p>
                    <bdi>{{ version.buyer.name }}</bdi>
                </p>
                <p>
                    <bdi>{{ version.buyer.address }}</bdi>
                </p>
            </template>
            <p v-if="version.gross_minor !== null">
                {{ $t('quotes:tax') }}
                <bdi>{{ money(version.gross_minor - version.net_minor) }}</bdi>,
                {{ $t('quotes:gross') }}
                <bdi>{{ money(version.gross_minor) }}</bdi>
            </p>
        </div>
        <p v-if="recipients.length === 0" class="text-sm sm:col-span-2">
            {{ $t('quotes:recipients_none') }}
        </p>
        <fieldset v-else class="space-y-2 sm:col-span-2">
            <legend class="text-sm font-medium">
                {{ $t('quotes:recipients') }}
            </legend>
            <label
                v-for="r in recipients"
                :key="r"
                class="flex items-center gap-2 text-sm"
                ><input
                    v-model="send.recipients"
                    type="checkbox"
                    :value="r"
                /><bdi>{{ r }}</bdi></label
            >
        </fieldset>
        <InputError
            class="sm:col-span-2"
            :message="listError(send, 'recipients')"
        />
        <TextField
            v-model="send.other"
            class="sm:col-span-2"
            name="recipients_other"
            :label="$t('quotes:send_form.other')"
            :errors="errorsOf(send)"
        />
        <label
            v-if="can.contacts && send.other"
            class="flex items-center gap-2 text-sm sm:col-span-2"
            ><input v-model="send.save_contacts" type="checkbox" />{{
                $t('quotes:send_form.save_contacts')
            }}</label
        >
        <TextField
            v-model="send.cc"
            name="cc"
            :label="$t('quotes:send_form.cc')"
            :errors="errorsOf(send)"
        />
        <TextField
            v-model="send.bcc"
            name="bcc"
            :label="$t('quotes:send_form.bcc')"
            :errors="errorsOf(send)"
        />
        <InputError
            class="sm:col-span-2"
            :message="listError(send, 'cc') ?? listError(send, 'bcc')"
        />
        <TextField
            v-model="send.subject"
            class="sm:col-span-2"
            name="subject"
            :maxlength="150"
            :label="$t('quotes:send_form.subject')"
            :errors="errorsOf(send)"
        />
        <div class="space-y-1 sm:col-span-2">
            <label class="text-sm font-medium" for="send-message">{{
                $t('quotes:send_form.message')
            }}</label>
            <textarea
                id="send-message"
                v-model="send.message"
                name="message"
                rows="4"
                maxlength="5000"
                class="w-full rounded-input border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
            ></textarea>
            <p class="text-xs text-muted-foreground">
                {{
                    $t('quotes:send_form.placeholders', {
                        list: '{number}, {title}, {seller}',
                    })
                }}
            </p>
            <InputError :message="errorsOf(send).message" />
        </div>
        <InputError
            class="sm:col-span-2"
            :message="errorsOf(send).second_look"
        />
    </FormDialog>

    <FormDialog
        v-model:open="deciding"
        :title="$t('quotes:decide')"
        :description="$t('quotes:decide_description')"
        :save="$t('quotes:save')"
        :processing="decision.processing"
        @submit="
            decision.post(
                alsoInvoice && decision.decision === 'accept'
                    ? QuoteController.acceptInvoice.url(quote.id)
                    : QuoteController.decide.url(quote.id),
                close,
            )
        "
    >
        <SelectField
            v-model="decision.decision"
            name="decision"
            :label="$t('quotes:field.decision')"
            :errors="errorsOf(decision)"
            :options="[
                { value: 'accept', text: $t('quotes:status.accepted') },
                { value: 'decline', text: $t('quotes:status.declined') },
            ]"
        />
        <TextField
            v-model="decision.decided_on"
            name="decided_on"
            type="date"
            :label="$t('quotes:field.decided_on')"
            :errors="errorsOf(decision)"
            required
        />
        <TextField
            v-model="decision.name"
            name="name"
            :maxlength="191"
            :label="$t('quotes:field.name')"
            :errors="errorsOf(decision)"
            :required="alsoInvoice && decision.decision === 'accept'"
        />
        <TextField
            v-model="decision.note"
            name="note"
            :maxlength="500"
            :label="$t('quotes:field.note')"
            :errors="errorsOf(decision)"
        />
        <fieldset
            v-if="extras.length && decision.decision === 'accept'"
            class="space-y-2 sm:col-span-2"
        >
            <legend class="text-sm font-medium">
                {{ $t('quotes:took_help') }}
            </legend>
            <label
                v-for="l in extras"
                :key="l.id"
                class="flex items-center gap-2 text-sm"
                ><input
                    type="checkbox"
                    :checked="decision.positions.includes(l.position)"
                    @change="
                        take(
                            l.position,
                            ($event.target as HTMLInputElement).checked,
                        )
                    "
                /><bdi>{{ l.description }}, {{ money(l.net_minor) }}</bdi
                ><span v-if="l.replaces" class="text-muted-foreground">{{
                    $t('quotes:replaces', { position: l.replaces })
                }}</span></label
            >
        </fieldset>
        <InputError
            class="sm:col-span-2"
            :message="listError(decision, 'positions')"
        />
        <label
            v-if="can.invoice && decision.decision === 'accept'"
            class="flex items-start gap-2 text-sm sm:col-span-2"
            ><input
                v-model="alsoInvoice"
                type="checkbox"
                class="mt-1"
                data-test="also-invoice"
            /><span
                >{{ $t('quotes:invoice.also') }}
                <span class="block text-muted-foreground">{{
                    $t('quotes:invoice.also_help')
                }}</span></span
            ></label
        >
        <template v-if="alsoInvoice && decision.decision === 'accept'">
            <TextField
                v-model="decision.service_from"
                name="service_from"
                type="date"
                :label="$t('quotes:invoice.from')"
                :errors="errorsOf(decision)"
                required
            />
            <TextField
                v-model="decision.service_to"
                name="service_to"
                type="date"
                :label="$t('quotes:invoice.to')"
                :errors="errorsOf(decision)"
                required
            />
        </template>
        <InputError class="sm:col-span-2" :message="errorsOf(decision).quote" />
    </FormDialog>

    <FormDialog
        v-model:open="invoicing"
        :title="$t('quotes:invoice.create')"
        :description="
            quote.project
                ? $t('quotes:invoice.confirm_project')
                : $t('quotes:invoice.confirm')
        "
        :save="$t('quotes:invoice.create')"
        :processing="invoice.processing"
        @submit="invoice.post(QuoteController.invoice.url(quote.id))"
    >
        <TextField
            v-model="invoice.service_from"
            name="service_from"
            type="date"
            :label="$t('quotes:invoice.from')"
            :errors="errorsOf(invoice)"
            required
        />
        <TextField
            v-model="invoice.service_to"
            name="service_to"
            type="date"
            :label="$t('quotes:invoice.to')"
            :errors="errorsOf(invoice)"
            required
        />
        <InputError class="sm:col-span-2" :message="errorsOf(invoice).quote" />
    </FormDialog>
    <FormDialog
        v-model:open="advancing"
        :title="$t('quotes:down_payment.create')"
        :description="
            $t('quotes:down_payment.confirm', {
                amount: money(version.net_minor),
            })
        "
        :save="$t('invoices:create')"
        :processing="advance.processing"
        @submit="
            advance
                .transform(({ how, percent, amount }) =>
                    how === 'percent' ? { percent } : { amount },
                )
                .post(QuoteController.downPayment.url(quote.id))
        "
    >
        <SelectField
            v-model="advance.how"
            name="how"
            :label="$t('invoices:down_payment.how')"
            :errors="errorsOf(advance)"
            :options="
                ['percent', 'amount'].map((value) => ({
                    value,
                    text: $t(`invoices:down_payment.${value}`),
                }))
            "
        />
        <TextField
            v-if="advance.how === 'percent'"
            v-model="advance.percent"
            name="percent"
            inputmode="decimal"
            :label="$t('invoices:down_payment.percent')"
            :errors="errorsOf(advance)"
            required
        />
        <TextField
            v-else
            v-model="advance.amount"
            name="amount"
            inputmode="decimal"
            :label="$t('invoices:down_payment.amount')"
            :errors="errorsOf(advance)"
            required
        />
        <InputError
            class="sm:col-span-2"
            :message="errorsOf(advance).quote ?? errorsOf(advance).down_payment"
        />
    </FormDialog>
    <FormDialog
        :open="takingBack !== null"
        :title="`${$t('quotes:delivery.cancel')}: ${takingBack?.number ?? ''}`"
        :save="$t('quotes:delivery.cancel')"
        :processing="takeBack.processing"
        @update:open="(open: boolean) => !open && (takingBack = null)"
        @submit="cancelDelivery"
    >
        <TextField
            v-model="takeBack.reason"
            class="sm:col-span-2"
            name="reason"
            :maxlength="500"
            :label="$t('quotes:delivery.reason')"
            :errors="takeBackErrors"
            required
        />
        <InputError class="sm:col-span-2" :message="takeBackErrors.quote" />
    </FormDialog>
    <FormDialog
        v-model:open="delivering"
        :title="$t('quotes:delivery.make')"
        :save="$t('quotes:delivery.make')"
        :processing="delivery.processing"
        @submit="makeDelivery"
    >
        <TextField
            v-for="l in toDeliver"
            :key="l.position"
            v-model="delivery.quantities[l.position]"
            class="sm:col-span-2"
            :name="`quantities.${l.position}`"
            :label="`${l.position}. ${l.description} (${$t('quotes:delivery.left', { quantity: formatDecimal(l.remaining) })} ${$t(`invoices:unit.${l.unit}`)})`"
            :errors="deliveryErrors"
            inputmode="decimal"
        />
        <InputError
            class="sm:col-span-2"
            :message="deliveryErrors.quantities ?? deliveryErrors.quote"
        />
    </FormDialog>
    <FormDialog
        v-model:open="confirming"
        :title="$t('quotes:confirmation.make')"
        :description="$t('quotes:confirmation.once')"
        :save="$t('quotes:confirmation.make')"
        :processing="confirmForm.processing"
        @submit="makeConfirmation"
    >
        <InputError
            class="sm:col-span-2"
            :message="(confirmForm.errors as Record<string, string>).quote"
        />
    </FormDialog>
    <FormDialog
        v-model:open="making"
        :title="$t('quotes:project')"
        :description="$t('quotes:project_description')"
        :save="$t('quotes:project')"
        :processing="project.processing"
        @submit="project.post(QuoteController.project.url(quote.id))"
    >
        <TextField
            v-model="project.name"
            name="name"
            :maxlength="191"
            :label="$t('quotes:field.project_name')"
            :errors="errorsOf(project)"
            required
        />
        <TextField
            v-model="project.start_date"
            name="start_date"
            type="date"
            :label="$t('quotes:field.start_date')"
            :errors="errorsOf(project)"
            required
        />
        <template v-for="field in projectFields" :key="field.id">
            <SelectField
                v-if="field.type === 'select'"
                v-model="project.fields[field.id]"
                :name="`fields.${field.id}`"
                :label="field.name"
                :errors="errorsOf(project)"
                :options="[
                    { value: '', text: t('projects:choose') },
                    ...field.options.map((value) => ({ value, text: value })),
                ]"
            />
            <TextField
                v-else
                v-model="project.fields[field.id]"
                :name="`fields.${field.id}`"
                :type="field.type === 'date' ? 'date' : 'text'"
                :decimal="field.type === 'number'"
                :label="field.name"
                :maxlength="255"
                :errors="errorsOf(project)"
                :required="field.required"
            />
        </template>
        <InputError class="sm:col-span-2" :message="errorsOf(project).quote" />
        <InputError class="sm:col-span-2" :message="errorsOf(project).fields" />
    </FormDialog>

    <FormDialog
        v-model:open="duplicating"
        :title="$t('quotes:duplicate')"
        :description="$t('quotes:duplicate_description')"
        :save="$t('quotes:duplicate')"
        :processing="duplicate.processing"
        @submit="duplicateNow"
    >
        <SelectField
            v-model="duplicate.company_id"
            name="company_id"
            :label="$t('quotes:field.company')"
            :errors="errorsOf(duplicate)"
            :options="[
                { value: '', text: quote.company },
                ...companies.filter((c) => c.text !== quote.company),
            ]"
        />
    </FormDialog>

    <FormDialog
        v-model:open="discarding"
        :title="$t('quotes:discard')"
        :description="
            latest === 1
                ? $t('quotes:discard_description')
                : $t('quotes:discard_version_description')
        "
        :save="$t('quotes:discard')"
        :processing="discard.processing"
        @submit="discard.delete(QuoteController.discard.url(quote.id))"
    >
        <InputError class="sm:col-span-2" :message="errorsOf(discard).quote" />
    </FormDialog>
</template>
