<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ChevronDown, Settings2, X } from '@lucide/vue';
import { useMediaQuery } from '@vueuse/core';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import SettingsController from '@/actions/App/Http/Controllers/Admin/SettingsController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import InvoiceDesignController from '@/actions/Modules/Invoices/Http/InvoiceDesignController';
import AskSecondLook from '@/components/AskSecondLook.vue';
import FileDrop from '@/components/FileDrop.vue';
import PdfPreview from '@/components/PdfPreview.vue';
import CountryField from '@/components/CountryField.vue';
import FormDialog from '@/components/FormDialog.vue';
import FieldHint from '@/components/FieldHint.vue';
import Heading from '@/components/Heading.vue';
import { showDecimal } from '@/lib/decimal';
import InputError from '@/components/InputError.vue';
import LookChoice from '@/components/LookChoice.vue';
import RegionField from '@/components/RegionField.vue';
import SecondLook from '@/components/SecondLook.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatDay, formatMoney, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';
import { formatHours } from '@/lib/hours';
import { formatMinor } from '@/lib/money';
import { rateClasses } from '@/lib/rateClasses';
import { looked } from '@/lib/secondLook';
import type { Looks } from '@/lib/secondLook';
import type { Thing } from '@/lib/what';
import DraftEditor from '../components/DraftEditor.vue';
import EInvoiceCheck from '../components/EInvoiceCheck.vue';
import TextBlocks from '../components/TextBlocks.vue';
import type { Block } from '../components/TextBlocks.vue';
import type { Line } from '../components/LinesEditor.vue';
import LiveLines from '../components/LiveLines.vue';

type LineRow = {
    position: number;
    description: string;
    minutes: number | null;
    /** Of a copied line of time: the amount is counted from these, not from the rounded quantity (S-1857). */
    billed_minutes?: number | null;
    quantity: string | null;
    unit: string;
    unit_price: string;
    rate_class?: string;
    net_minor: number;
    discount_ppm?: number;
    discount_share_minor?: number;
    /** The line of an expense: added and removed, not edited. */
    expense_id?: string | null;
};
type ShipTo = {
    line1: string;
    line2: string | null;
    postal_code: string | null;
    city: string;
    region: string | null;
    country_code: string;
};
type Ref = { id: string; number: string } | null;
type Group = {
    case: string;
    rate_ppm: number;
    net_minor: number;
    tax_minor: number;
    parts?: { name: string; level: string; tax_minor: number }[];
};
type InvoiceData = {
    id: string;
    kind: string;
    number: string | null;
    company: string;
    status: string;
    currency: string;
    issue_date: string | null;
    due_date: string | null;
    service_from: string;
    service_to: string;
    fiscal_reference: string | null;
    lines: LineRow[];
    groups: Group[];
    /** A down payment, the final invoice that takes it off, and those this one can take or took off (S-1823). */
    advance?: boolean;
    taken_off_by?: { id: string; number: string | null } | null;
    advances?: {
        id: string | null;
        number: string;
        date: string;
        net_minor: number;
        tax_minor: number;
        gross_minor: number;
        open_minor: number;
        taken: boolean;
    }[];
    /** The whole before the down payments; the amounts of the invoice are what is left. */
    total?: {
        groups: Group[];
        net_minor: number | null;
        gross_minor: number | null;
    } | null;
    net_minor: number;
    tax_minor: number;
    gross_minor: number | null;
    open_minor: number;
    overdue_days: number;
    /** What stops the draft, and where it is solved: a page, or its own editor (S-1824). */
    problems: {
        text: string;
        url: string | null;
        edit: boolean;
        field: string;
    }[];
    warnings?: string[];
    recurring: boolean;
    /** Of a draft whether the official rules for e-invoices are asked, of an issued one what they said (S-1838). */
    official_check?: 'on' | 'off' | 'passed' | 'missing' | null;
    notices: string[];
    cancels: Ref;
    cancelled_by: Ref;
    credits: Ref;
    credit_notes: { id: string; number: string }[];
    override_case: string | null;
    seen: string | null;
    /** Why the currency of a draft stays, in words; null while it can be changed. */
    currency_kept: string | null;
    /** Whether the price comes from a quote or a recurring invoice (S-1830). */
    agreed?: boolean;
    /** Who bears the costs of the bank transfer (S-1707). */
    bank_charges?: string | null;
    /** The currency of the client when a free draft is in another one (S-1705). */
    client_currency?: string | null;
    po_number: string | null;
    contract_number?: string | null;
    /** The term of a draft in days, null for the one of the client, and that one. */
    payment_days?: number | null;
    client_payment_days?: number | null;
    intro: string | null;
    closing: string | null;
    internal_note: string | null;
    discount_ppm: number;
    discount_minor: number;
    ship_to: ShipTo | null;
    payments: {
        id: string;
        paid_on: string;
        amount_minor: number;
        note: string | null;
    }[];
};

/** Quantity and price move under the description on a phone, so the totals span fewer columns. */
const wide = useMediaQuery('(min-width: 640px)');

const props = defineProps<{
    textBlocks: Block[];
    catalog: {
        id: string;
        name: string;
        description: string;
        unit: string;
        unit_price: string;
        rate_class: string;
    }[];
    textLocale: string;
    /** The list asked for the mail dialog. */
    sendDialog?: boolean;
    invoice: InvoiceData;
    /** The yes of a second person, from an amount on (S-1891). */
    looks?: Looks;
    today: string;
    currencies: string[];
    country: string;
    confirmed: boolean;
    expenses: {
        id: string;
        date: string;
        person: string;
        description: string;
        net_minor: number;
        currency: string;
    }[];
    hasXml: boolean;
    cases: string[];
    /** Own fields (BL-068): the definitions of a draft, its values, and those sealed on an issued invoice. */
    fields: { key: string; label: string; type: string; options: string[] }[];
    fieldValues: Record<string, string>;
    sealedFields: {
        label: string;
        type: string;
        value: string;
        text: string;
    }[];
    recipients: string[];
    deliveries: {
        kind: string;
        id: string;
        recipient: string;
        status: string;
        at: string | null;
        /** Of a handover by a person: the day and a reference. */
        on: string | null;
        reference: string | null;
        /** Who noted it. */
        by: string | null;
        /** Its text and extra file were deleted after the time of the company (S-1845). */
        cleared?: boolean;
    }[];
    /** How this client gets invoices: email, portal or paper (S-1803). */
    channel: string;
    can: {
        create: boolean;
        finalize: boolean;
        cancel: boolean;
        pay: boolean;
        override: boolean;
        /** The numbering formats and the design of the documents. */
        design?: boolean;
    };
    /** The look this draft can choose (S-1853). */
    look?: InstanceType<typeof LookChoice>['$props']['look'] | null;
}>();

const timeOf = (l: LineRow): number | null =>
    l.minutes ?? l.billed_minutes ?? null;

defineOptions({
    layout: (page: { invoice: InvoiceData }) => ({
        breadcrumbs: [
            { title: t('invoices:title'), href: InvoiceController.index() },
            {
                title: page.invoice.number ?? t('invoices:draft'),
                href: InvoiceController.show(page.invoice.id),
            },
        ],
    }),
});

/** "1.0000" as "1", "1500.0000" as "1500.00". */
function plain(value: string | null, least: number): string {
    const [whole, fraction = ''] = (value ?? '').split('.');
    const short = fraction.replace(/0+$/, '').padEnd(least, '0');

    return short ? `${whole}.${short}` : whole;
}

/** The same in the format of the person, for reading. */
function readable(value: string | null, least: number): string {
    const text = plain(value, least);

    return formatNumber(Number(text), (text.split('.')[1] ?? '').length);
}

/** Sales tax in the United States, value added tax elsewhere. */
const taxOn = (name: string) =>
    name.startsWith('US_')
        ? 'invoices:document_us.tax_on'
        : 'invoices:document.tax_on';

const isDraft = computed(() => props.invoice.status === 'draft');
const cancelLabel = computed(() =>
    props.invoice.kind === 'credit_note'
        ? 'invoices:cancel_credit_note'
        : 'invoices:cancel',
);
const money = (minor: number) => formatMoney(minor, props.invoice.currency);
/** What the lines add up to: with down payments the whole before them (S-1823). */
const whole = computed(() => props.invoice.total ?? props.invoice);
const taken = computed(() =>
    (props.invoice.advances ?? []).filter((a) => a.taken),
);
const dialog = ref<
    | ''
    | 'finalize'
    | 'cancel'
    | 'discard'
    | 'pay'
    | 'fiscal'
    | 'send'
    | 'handover'
    | 'override'
    | 'credit'
    | 'correct'
    | 'currency'
    | 'expenses'
    | 'note'
    | 'taxOut'
>('');
const shown = (name: typeof dialog.value) =>
    computed({
        get: () => dialog.value === name,
        set: (on) => (dialog.value = on ? name : ''),
    });
const [
    finalizing,
    cancelling,
    discarding,
    paying,
    fiscalOpen,
    sending,
    handingOver,
    overriding,
    crediting,
    correcting,
    currencyOpen,
    expensesOpen,
    taxOutOpen,
    noteOpen,
] = (
    [
        'finalize',
        'cancel',
        'discard',
        'pay',
        'fiscal',
        'send',
        'handover',
        'override',
        'credit',
        'correct',
        'currency',
        'expenses',
        'taxOut',
        'note',
    ] as const
).map(shown);

/** The editor of a draft: everything that can change on it, saved in one go. */
const edit = useForm({
    service_from: '',
    service_to: '',
    lines: [] as Line[],
    intro: '',
    closing: '',
    discount: '',
    po_number: '',
    contract_number: '',
    payment_days: '' as string | number,
    bank_charges: '',
    fiscal_reference: '',
    other_place: false,
    ship_to: {} as ShipTo,
    values: {} as Record<string, string>,
    down_payments: [] as string[],
});
const action = useForm({ seen: null as string | null });

const DAY = 86_400_000;
/** The term of the draft, else of the client. */
const termDays = computed(() =>
    edit.payment_days === ''
        ? (props.invoice.client_payment_days ?? 0)
        : Number(edit.payment_days),
);
/** The due day if it is issued today (the day of issue counts); picking a day sets the number of days. */
const dueDay = computed({
    get: (): string | number | null =>
        // Any whole number, also while a year is being typed, so the field never overwrites itself.
        Number.isInteger(termDays.value) &&
        Math.abs(termDays.value) <= 4_000_000
            ? new Date(Date.parse(props.today) + termDays.value * DAY)
                  .toISOString()
                  .slice(0, 10)
            : '',
    set: (day) => {
        edit.payment_days = day
            ? Math.round(
                  (Date.parse(String(day)) - Date.parse(props.today)) / DAY,
              )
            : '';
    },
});

const lookUrl = InvoiceController.askLook.url(props.invoice.id);
const asked = () => (dialog.value = '');
/** What the server said of an act that needs the yes of a second person (S-1891). */
const lookError = (form: { errors: object }): string | undefined =>
    (form.errors as Record<string, string | undefined>).second_look;

/** A credit note somebody said yes to opens as it was asked for. */
function fillCredit(): void {
    const yes = props.looks?.answers.find(
        (a) => a.action === 'credit' && a.current && a.status === 'approved',
    );
    if (yes) {
        credit.lines = { ...yes.details.lines };
        credit.reason = yes.details.reason ?? '';
    }
}

/** Issuing and cancelling ask for the password first, then come back here. */
function guarded(
    name: 'finalize' | 'cancel' | 'fiscal' | 'credit' | 'correct',
): void {
    // The number of a draft asks for no password (S-1712): the issue that seals it does.
    if (props.confirmed || (name === 'fiscal' && isDraft.value)) {
        if (name === 'fiscal') {
            fiscal.fiscal_reference = props.invoice.fiscal_reference ?? '';
        }
        if (name === 'credit') {
            fillCredit();
        }
        dialog.value = name;
    } else {
        router.visit(InvoiceController.confirm.url(props.invoice.id));
    }
}

function saveFiscal(): void {
    const route = isDraft.value
        ? InvoiceController.draftFiscal
        : InvoiceController.fiscal;
    fiscal.put(route.url(props.invoice.id), close);
}

const pay = useForm({ amount: '', paid_on: props.today, note: '' });

/** Most customers pay what is open: it stands there and can be changed. */
function openPay(): void {
    const { open_minor: open, currency } = props.invoice;
    pay.amount = open ? formatMinor(open, currency) : '';
    dialog.value = 'pay';
}

const override = useForm({
    case: props.invoice.override_case ?? '',
    reason: '',
});
const credit = useForm({ lines: {} as Record<string, string>, reason: '' });
/** Taking a credit note back needs a reason of its own (BL-036). */
const takeBack = useForm({ reason: '' });
const takeBackErrors = computed(
    () => takeBack.errors as Record<string, string | undefined>,
);
const overrideErrors = computed(
    () => override.errors as Record<string, string | undefined>,
);
const creditErrors = computed(
    () => credit.errors as Record<string, string | undefined>,
);
const send = useForm({
    recipients: [...props.recipients],
    other: '',
    cc: '',
    bcc: '',
    subject: '',
    message: '',
    attachment: null as File | null,
    confirmed_recipients: [] as string[],
});
const sendErrors = computed(
    () => send.errors as Record<string, string | undefined>,
);
const typed = (text: string): string[] => text.split(/[\s,;]+/).filter(Boolean);

/** Nothing of an earlier or abandoned mail is sent again. */
function openSend(): void {
    Object.assign(send, {
        recipients: [...props.recipients],
        other: '',
        cc: '',
        bcc: '',
        subject: '',
        message: '',
        attachment: null,
    });
    checked.value = false;
    send.clearErrors();
    dialog.value = 'send';
}

// The list asked to send it (S-1742), in the way of the client; the address is cleaned so a reload does not open it again.
function openAsked(): void {
    if (!props.sendDialog) {
        return;
    }

    if (byHand.includes(props.channel)) {
        openHandover();
    } else {
        openSend();
    }

    router.replace({
        url: InvoiceController.show.url(props.invoice.id),
        props: (current) => ({ ...current, sendDialog: false }),
        preserveState: true,
        preserveScroll: true,
    });
}

// An address that is new for the customer was looked at (S-1845); another one is asked for again.
const checked = ref(false);
const addresses = computed(() => [
    ...send.recipients,
    ...[send.other, send.cc, send.bcc].flatMap(typed),
]);
watch(
    () => addresses.value.join(),
    () => {
        checked.value = false;
        send.clearErrors('confirmed_recipients' as never);
    },
);

function sendMail(): void {
    send.transform(({ other, ...d }) => ({
        ...d,
        recipients: [...d.recipients, ...typed(other)],
        cc: typed(d.cc),
        bcc: typed(d.bcc),
        confirmed_recipients: checked.value ? addresses.value : [],
    })).post(InvoiceController.send.url(props.invoice.id), {
        ...close,
        forceFormData: true,
    });
}

const byHand = ['portal', 'paper'];
const mails = computed(() =>
    props.deliveries.filter((d) => !byHand.includes(d.kind)),
);
const handovers = computed(() =>
    props.deliveries.filter((d) => byHand.includes(d.kind)),
);
/** Also a customer who gets mails can have one invoice on paper. */
const handWay = computed(() =>
    props.channel === 'portal' ? 'portal' : 'paper',
);
const handover = useForm({ channel: '', delivered_on: '', reference: '' });
const handoverErrors = computed(
    () => handover.errors as Record<string, string | undefined>,
);

function openHandover(): void {
    Object.assign(handover, {
        channel: handWay.value,
        delivered_on: props.today,
        reference: '',
    });
    handover.clearErrors();
    dialog.value = 'handover';
}
openAsked();

/** The first message of a list field or of one of its entries. */
const listError = (name: string): string | undefined =>
    Object.entries(sendErrors.value).find(
        ([key]) => key === name || key.startsWith(`${name}.`),
    )?.[1];

const fiscal = useForm({ fiscal_reference: '', reason: '' });
const editErrors = computed(
    () => edit.errors as Record<string, string | undefined>,
);
const payErrors = computed(
    () => pay.errors as Record<string, string | undefined>,
);
const fiscalErrors = computed(
    () => fiscal.errors as Record<string, string | undefined>,
);
const actionError = computed(
    () => (action.errors as Record<string, string | undefined>).invoice,
);
const close = { preserveScroll: true, onSuccess: () => (dialog.value = '') };
/** Copy and correct open the new draft; a refusal is shown here. */
const copy = useForm({});
const copyError = computed(
    () => (copy.errors as Record<string, string | undefined>).invoice,
);
const correct = useForm({});
const correctError = computed(
    () => (correct.errors as Record<string, string | undefined>).invoice,
);
const currency = useForm({ currency: props.invoice.currency });
const currencyErrors = computed(
    () => currency.errors as Record<string, string | undefined>,
);
const canCopy = computed(
    () => props.can.create && props.invoice.kind === 'invoice',
);

function copyInvoice(): void {
    copy.post(InvoiceController.copy.url(props.invoice.id));
}

type Sums = { currency: string; net_minor: number; gross_minor: number | null };
/** What the conversion would do, asked before it is done (S-1830). */
const conversion = ref<{
    currency: string;
    rate: { from: string; to: string; rate: string; date: string } | null;
    restored: number;
    converted: number;
    before: Sums;
    after: Sums;
} | null>(null);
const currencyButton =
    useTemplateRef<InstanceType<typeof Button>>('currencyButton');

function openCurrency(to: string = props.invoice.currency): void {
    currency.currency = to;
    currency.clearErrors();
    dialog.value = 'currency';
}

watch([currencyOpen, () => currency.currency], async ([open, to]) => {
    conversion.value = null;

    if (!open || props.invoice.currency_kept || to === props.invoice.currency) {
        return;
    }

    currency.clearErrors();
    const answer = await requestJson<NonNullable<typeof conversion.value>>(
        'POST',
        InvoiceController.currencyPreview.url(props.invoice.id),
        { currency: to },
    );

    // Another currency was chosen while this one was asked for.
    if (!currencyOpen.value || currency.currency !== to) {
        return;
    }

    if (answer.ok) {
        conversion.value = answer.data;
    } else {
        currency.setError(
            'currency',
            answer.message ?? t('core:common.error_title'),
        );
    }
});
// The button that opened the dialog may be gone after the conversion; this one stays.
watch(currencyOpen, (open) => {
    if (!open) {
        setTimeout(() => (currencyButton.value?.$el as HTMLElement)?.focus());
    }
});

const total = (s: Sums) =>
    formatMoney(s.gross_minor ?? s.net_minor, s.currency);

function changeCurrency(): void {
    if (!props.invoice.currency_kept) {
        currency.put(InvoiceController.currency.url(props.invoice.id), close);
    }
}

const note = useForm({ internal_note: '' });

function openNote(): void {
    note.internal_note = props.invoice.internal_note ?? '';
    note.clearErrors();
    dialog.value = 'note';
}

/** The filled in fields, of a draft as entered and of an issued invoice as sealed. */
const filledFields = computed(() =>
    isDraft.value
        ? props.fields
              .map((f) => {
                  const value = props.fieldValues[f.key] ?? '';

                  return {
                      label: f.label,
                      value:
                          value && f.type === 'date'
                              ? formatDay(value)
                              : f.type === 'number'
                                ? showDecimal(value)
                                : value,
                  };
              })
              .filter((f) => f.value !== '')
        : props.sealedFields.map((f) => ({ label: f.label, value: f.text })),
);

/** Most expenses the server adds in one go. */
const AT_ONCE = 200;
const adding = useForm({ ids: [] as string[], rate_class: 'standard' });
const addingErrors = computed(
    () => adding.errors as Record<string, string | undefined>,
);

function openExpenses(): void {
    adding.ids = props.expenses.slice(0, AT_ONCE).map((e) => e.id);
    adding.clearErrors();
    dialog.value = 'expenses';
}

function removeExpense(id: string): void {
    router.delete(InvoiceController.removeExpense.url([props.invoice.id, id]), {
        preserveScroll: true,
    });
}

const percent = (ppm?: number): string => (ppm ? String(ppm / 10000) : '');

function openEdit(): void {
    edit.service_from = props.invoice.service_from;
    edit.service_to = props.invoice.service_to;
    edit.lines = props.invoice.lines
        .filter((l) => l.minutes === null && !l.expense_id)
        .map((l) => ({
            description: l.description,
            quantity: plain(l.quantity, 0) ?? '1',
            unit: l.unit,
            unit_price: l.unit_price,
            rate_class: l.rate_class ?? 'standard',
            discount: percent(l.discount_ppm),
        }));
    edit.intro = props.invoice.intro ?? '';
    edit.closing = props.invoice.closing ?? '';
    edit.discount = percent(props.invoice.discount_ppm);
    edit.po_number = props.invoice.po_number ?? '';
    edit.contract_number = props.invoice.contract_number ?? '';
    // A number, as the number field gives it back: else an unchanged term looks changed.
    edit.payment_days = props.invoice.payment_days ?? '';
    edit.bank_charges = props.invoice.bank_charges ?? '';
    edit.fiscal_reference = props.invoice.fiscal_reference ?? '';
    edit.other_place = props.invoice.ship_to !== null;
    edit.ship_to = {
        line1: '',
        line2: null,
        postal_code: null,
        city: '',
        region: null,
        country_code: props.country,
        ...props.invoice.ship_to,
    };
    edit.values = Object.fromEntries(
        props.fields.map((f) => [f.key, props.fieldValues[f.key] ?? '']),
    );
    edit.down_payments = taken.value.map((a) => a.id ?? '');
    edit.clearErrors();
    opened = JSON.stringify(edit.data());
    editing.value = true;
}

/** The editor stands in the page in place of the draft (S-1742). */
const editing = ref(false);
/** What the editor held when it was opened, to know whether something was typed. */
let opened = '';
const unsaved = (): boolean =>
    editing.value && JSON.stringify(edit.data()) !== opened;
const editButton = useTemplateRef<{ $el: HTMLElement }>('editButton');

async function closeEditor(): Promise<void> {
    editing.value = false;
    // Back to where the editor was opened.
    await nextTick();
    editButton.value?.$el.focus?.();
}

/** What the editor sends, to save the draft and to preview it. */
function editorInput({ other_place, ...d }: ReturnType<typeof edit.data>) {
    return {
        ...d,
        po_number: d.po_number || null,
        contract_number: d.contract_number || null,
        payment_days: d.payment_days === '' ? null : d.payment_days,
        bank_charges: d.bank_charges || null,
        // Only when it was changed here, so a number entered meanwhile is not overwritten.
        fiscal_reference:
            props.can.finalize &&
            d.fiscal_reference !== (props.invoice.fiscal_reference ?? '')
                ? d.fiscal_reference
                : undefined,
        ship_to: other_place ? d.ship_to : null,
        values: props.fields.length ? d.values : undefined,
        // Without a down payment to choose nothing is said about them.
        down_payments: props.invoice.advances?.length
            ? d.down_payments
            : undefined,
    };
}

const previewInput = computed(() => editorInput(edit.data()));

function saveEdit(then: () => unknown = closeEditor): void {
    edit.transform(editorInput).put(
        InvoiceController.update.url(props.invoice.id),
        {
            preserveScroll: true,
            onSuccess: async () => {
                // The page holds the saved draft only after it was drawn again.
                await nextTick();
                then();
            },
        },
    );
}

/** "Finish" saves what was typed, then issues as the button of the draft does (S-1742). */
function finishEdit(): void {
    const issue = () => {
        // While something is missing, the page of the draft lists it and nothing is asked.
        if (
            props.invoice.problems.length > 0 ||
            !looked(props.looks, 'finalize')
        ) {
            void closeEditor();
        } else {
            editing.value = false;
            guarded('finalize');
        }
    };

    if (unsaved()) {
        saveEdit(issue);
    } else {
        issue();
    }
}
</script>

<template>
    <Head :title="invoice.number ?? $t('invoices:draft')" />

    <div v-if="!(editing && isDraft)" class="space-y-8 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <Heading
                    :title="`${$t(`invoices:document.${invoice.advance && invoice.kind === 'invoice' ? 'down_payment' : invoice.kind}`)} ${invoice.number ?? ''}`"
                    :about="
                        (invoice.advance && invoice.kind === 'invoice'
                            ? 'down_payment'
                            : invoice.kind) as Thing
                    "
                    :description="invoice.company"
                />
                <p
                    v-if="invoice.gross_minor !== null"
                    class="mb-2 text-2xl font-semibold tabular-nums"
                    data-test="invoice-total"
                >
                    <bdi>{{ money(invoice.gross_minor) }}</bdi>
                </p>
                <!-- The currency of a draft stands beside its amounts, not in a menu (S-1705). -->
                <div
                    v-if="isDraft && can.create"
                    class="mb-2 flex flex-wrap items-center gap-2 text-sm"
                >
                    <Button
                        ref="currencyButton"
                        variant="outline"
                        size="sm"
                        data-test="currency"
                        @click="openCurrency()"
                        ><bdi
                            >{{ $t('invoices:field.currency') }}:
                            {{ invoice.currency }}</bdi
                        ></Button
                    >
                    <template v-if="invoice.client_currency">
                        <span
                            id="currency-notice"
                            role="status"
                            data-test="currency-notice"
                            >{{
                                $t('invoices:currency_client', {
                                    client: invoice.client_currency,
                                    draft: invoice.currency,
                                })
                            }}</span
                        >
                        <Button
                            variant="secondary"
                            size="sm"
                            data-test="currency-convert"
                            aria-describedby="currency-notice"
                            @click="openCurrency(invoice.client_currency)"
                            >{{
                                $t('invoices:currency_convert', {
                                    client: invoice.client_currency,
                                })
                            }}</Button
                        >
                    </template>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <Badge variant="secondary">{{
                        $t(`invoices:status.${invoice.status}`)
                    }}</Badge>
                    <bdi v-if="invoice.due_date && invoice.open_minor"
                        >{{ $t('invoices:field.due_date') }}:
                        {{ formatDay(invoice.due_date) }}</bdi
                    >
                    <span
                        v-if="invoice.overdue_days"
                        class="text-destructive"
                        >{{
                            $t('invoices:overdue', {
                                days: invoice.overdue_days,
                            })
                        }}</span
                    >
                    <span v-if="invoice.taken_off_by" data-test="taken-off-by"
                        >{{ $t('invoices:down_payment.taken_by') }}
                        <Link
                            class="underline"
                            :href="
                                InvoiceController.show(invoice.taken_off_by.id)
                            "
                            ><bdi>{{
                                invoice.taken_off_by.number ??
                                $t('invoices:down_payment.draft')
                            }}</bdi></Link
                        ></span
                    >
                    <Link
                        v-if="invoice.cancels"
                        class="underline"
                        :href="InvoiceController.show(invoice.cancels.id)"
                        >{{
                            $t('invoices:cancels', {
                                number: invoice.cancels.number,
                            })
                        }}</Link
                    >
                    <Link
                        v-if="invoice.cancelled_by"
                        class="underline"
                        :href="InvoiceController.show(invoice.cancelled_by.id)"
                        >{{
                            $t('invoices:cancelled_by', {
                                number: invoice.cancelled_by.number,
                            })
                        }}</Link
                    >
                    <Badge v-if="invoice.override_case" variant="outline">{{
                        $t('invoices:override.badge')
                    }}</Badge>
                    <Link
                        v-if="invoice.credits"
                        class="underline"
                        :href="InvoiceController.show(invoice.credits.id)"
                        >{{
                            $t('invoices:credit.of', {
                                number: invoice.credits.number,
                            })
                        }}</Link
                    >
                    <Link
                        v-for="n in invoice.credit_notes"
                        :key="n.id"
                        class="underline"
                        :href="InvoiceController.show(n.id)"
                        >{{
                            $t('invoices:credit.by', { number: n.number })
                        }}</Link
                    >
                    <bdi v-for="f in filledFields" :key="f.label"
                        >{{ f.label }}: {{ f.value }}</bdi
                    >
                    <bdi v-if="invoice.bank_charges">{{
                        $t(
                            `invoices:document.bank_charges.${invoice.bank_charges}`,
                        )
                    }}</bdi>
                    <bdi v-if="invoice.po_number"
                        >{{ $t('invoices:document.po_number') }}:
                        {{ invoice.po_number }}</bdi
                    >
                    <bdi v-if="invoice.ship_to"
                        >{{ $t('invoices:document.ship_to') }}:
                        {{
                            [
                                invoice.ship_to.line1,
                                invoice.ship_to.city,
                                invoice.ship_to.region,
                            ]
                                .filter(Boolean)
                                .join(', ')
                        }}</bdi
                    >
                    <bdi v-if="invoice.fiscal_reference"
                        >{{ $t('invoices:fiscal') }}:
                        {{ invoice.fiscal_reference }}</bdi
                    >
                </div>
            </div>
            <div class="flex flex-wrap gap-2">
                <template v-if="isDraft">
                    <DropdownMenu
                        v-if="
                            can.create ||
                            (can.override && cases.length) ||
                            canCopy
                        "
                    >
                        <DropdownMenuTrigger as-child>
                            <Button variant="ghost" data-test="draft-more"
                                >{{ $t('core:common.more') }}
                                <ChevronDown aria-hidden="true"
                            /></Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end">
                            <DropdownMenuItem
                                v-if="can.override && cases.length"
                                data-test="override"
                                @select="dialog = 'override'"
                                >{{
                                    $t('invoices:override.title')
                                }}</DropdownMenuItem
                            >
                            <DropdownMenuItem
                                v-if="can.create && invoice.tax_minor"
                                data-test="tax-out"
                                @select="taxOutOpen = true"
                                >{{
                                    $t('invoices:tax_out.title')
                                }}</DropdownMenuItem
                            >
                            <DropdownMenuItem
                                v-if="canCopy"
                                data-test="copy-invoice"
                                :disabled="copy.processing"
                                @select="copyInvoice"
                                >{{ $t('invoices:copy') }}</DropdownMenuItem
                            >
                            <DropdownMenuItem
                                v-if="can.create"
                                class="text-destructive"
                                data-test="discard-invoice"
                                @select="dialog = 'discard'"
                                >{{ $t('invoices:discard') }}</DropdownMenuItem
                            >
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <Button
                        v-if="can.finalize"
                        variant="ghost"
                        data-test="draft-fiscal"
                        @click="guarded('fiscal')"
                        >{{ $t('invoices:fiscal') }}</Button
                    >
                    <Button
                        v-if="can.create && expenses.length"
                        variant="ghost"
                        data-test="add-expenses"
                        @click="openExpenses"
                        >{{ $t('invoices:expenses.add') }}</Button
                    >
                    <Button
                        v-if="can.create"
                        ref="editButton"
                        variant="secondary"
                        data-test="edit-invoice"
                        @click="openEdit"
                        >{{ $t('invoices:edit') }}</Button
                    >
                    <!-- The draft as the document it would become, under a mark; nothing is stored. -->
                    <PdfPreview
                        v-if="can.create && invoice.gross_minor !== null"
                        :url="InvoiceController.draftPreview.url(invoice.id)"
                        :name="$t('invoices:document.invoice')"
                        ><Button variant="ghost" data-test="draft-preview">{{
                            $t('invoices:draft.preview')
                        }}</Button></PdfPreview
                    >
                    <Button
                        v-if="can.finalize && looked(looks, 'finalize')"
                        data-test="finalize"
                        :disabled="invoice.problems.length > 0"
                        @click="guarded('finalize')"
                        >{{ $t('invoices:finalize') }}</Button
                    >
                </template>
                <template v-else>
                    <Button as-child variant="secondary"
                        ><a
                            :href="InvoiceController.pdf.url(invoice.id)"
                            download
                            >{{ $t('invoices:pdf') }}</a
                        ></Button
                    >
                    <PdfPreview
                        :url="InvoiceController.pdf.url(invoice.id)"
                        :name="`${$t(`invoices:document.${invoice.kind}`)} ${invoice.number ?? ''}`"
                        ><Button variant="ghost" data-test="preview">{{
                            $t('core:preview.open')
                        }}</Button></PdfPreview
                    >
                    <Button v-if="hasXml" as-child variant="ghost"
                        ><a
                            :href="InvoiceController.xml.url(invoice.id)"
                            download
                            >{{ $t('invoices:xml') }}</a
                        ></Button
                    >
                    <Button as-child variant="ghost"
                        ><a
                            :href="InvoiceController.docx.url(invoice.id)"
                            data-test="docx"
                            download
                            >{{ $t('invoices:docx') }}</a
                        ></Button
                    >
                    <Button
                        v-if="can.finalize"
                        :variant="channel === 'email' ? 'ghost' : 'secondary'"
                        data-test="hand-over"
                        @click="openHandover"
                        >{{ $t(`invoices:handover.${handWay}`) }}</Button
                    >
                    <Button
                        v-if="can.finalize"
                        :variant="channel === 'email' ? 'secondary' : 'ghost'"
                        data-test="send"
                        @click="openSend"
                        >{{ $t('invoices:send.title') }}</Button
                    >
                    <Button
                        v-if="can.finalize"
                        variant="ghost"
                        @click="guarded('fiscal')"
                        >{{ $t('invoices:fiscal') }}</Button
                    >
                    <Button
                        v-if="
                            can.cancel &&
                            invoice.kind === 'invoice' &&
                            invoice.status !== 'cancelled'
                        "
                        variant="ghost"
                        data-test="credit"
                        @click="guarded('credit')"
                        >{{ $t('invoices:credit.title') }}</Button
                    >
                    <Button
                        v-if="
                            can.cancel &&
                            ['invoice', 'credit_note'].includes(invoice.kind) &&
                            invoice.status !== 'cancelled'
                        "
                        variant="ghost"
                        data-test="cancel-invoice"
                        @click="guarded('cancel')"
                        >{{ $t(cancelLabel) }}</Button
                    >
                    <Button
                        v-if="
                            can.cancel &&
                            can.create &&
                            invoice.kind === 'invoice' &&
                            invoice.status !== 'cancelled'
                        "
                        variant="ghost"
                        data-test="correct-invoice"
                        @click="guarded('correct')"
                        >{{ $t('invoices:correct') }}</Button
                    >
                    <div
                        v-if="
                            can.cancel &&
                            can.create &&
                            invoice.kind === 'invoice' &&
                            invoice.status !== 'cancelled'
                        "
                        class="flex items-center"
                    >
                        <FieldHint
                            id="cancel-hint"
                            :label="$t('invoices:cancel')"
                            :text="$t('core:what.hint.cancel')"
                        />
                    </div>
                    <Button
                        v-if="canCopy"
                        variant="ghost"
                        data-test="copy-invoice"
                        :disabled="copy.processing"
                        @click="copyInvoice"
                        >{{ $t('invoices:copy') }}</Button
                    >
                    <Button
                        v-if="
                            can.pay &&
                            [
                                'open',
                                'partially_paid',
                                'paid',
                                'credited',
                            ].includes(invoice.status)
                        "
                        data-test="pay"
                        @click="openPay"
                        >{{ $t('invoices:pay') }}</Button
                    >
                </template>
            </div>
        </div>

        <p v-if="copyError" class="text-sm text-destructive" role="alert">
            {{ copyError }}
        </p>

        <div
            v-if="invoice.problems.length"
            class="rounded-lg border border-destructive p-4 text-sm"
            role="status"
        >
            <p class="font-medium">{{ $t('invoices:missing') }}</p>
            <ul class="list-disc ps-5">
                <li v-for="p in invoice.problems" :key="p.text">
                    {{ p.text }}
                    <Link
                        v-if="p.url"
                        :href="p.url"
                        class="inline-flex min-h-6 items-center underline pointer-coarse:min-h-10"
                        data-test="problem-link"
                        >{{ $t('invoices:solve') }}</Link
                    >
                    <button
                        v-else-if="p.edit && can.create"
                        type="button"
                        class="inline-flex min-h-6 items-center underline pointer-coarse:min-h-10"
                        data-test="problem-edit"
                        @click="
                            p.field === 'draft.currency'
                                ? openCurrency()
                                : openEdit()
                        "
                    >
                        {{ $t('invoices:solve') }}
                    </button>
                </li>
            </ul>
        </div>

        <SecondLook
            v-if="looks"
            :looks="looks"
            action="finalize"
            :ask="can.finalize ? lookUrl : null"
            :seen="invoice.seen"
            :answer="
                (look) =>
                    InvoiceController.decideLook.url({
                        invoice: invoice.id,
                        look,
                    })
            "
        >
            <template #details="{ answer }">
                <ul v-if="answer.details.lines" class="list-disc ps-5">
                    <li v-for="(net, at) in answer.details.lines" :key="at">
                        {{
                            invoice.lines.find((l) => l.position === Number(at))
                                ?.description
                        }}:
                        <bdi>{{ showDecimal(net) }} {{ answer.currency }}</bdi>
                    </li>
                </ul>
                <p v-if="answer.details.before">
                    {{
                        $t('invoices:field.credited_before', {
                            amount: `${showDecimal(answer.details.before)} ${answer.currency}`,
                        })
                    }}
                </p>
                <p v-if="answer.details.reason" dir="auto">
                    {{ $t('invoices:field.why') }}: {{ answer.details.reason }}
                </p>
            </template>
        </SecondLook>
        <EInvoiceCheck
            v-if="
                invoice.official_check === 'on' ||
                invoice.official_check === 'off'
            "
            :key="invoice.seen ?? ''"
            :invoice-id="invoice.id"
            :official="invoice.official_check"
        />
        <p
            v-else-if="invoice.official_check"
            class="rounded-lg border p-4 text-sm"
            data-test="official-check"
        >
            {{ $t(`invoices:official.${invoice.official_check}`) }}
        </p>

        <LookChoice v-if="look" :key="look.value" :look="look" />

        <div
            v-if="invoice.internal_note || can.create"
            class="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-dashed p-4 text-sm"
        >
            <div>
                <p class="font-medium">{{ $t('invoices:texts.note') }}</p>
                <p class="text-muted-foreground">
                    {{ $t('invoices:texts.note_hint') }}
                </p>
                <p
                    v-if="invoice.internal_note"
                    class="mt-2 whitespace-pre-line"
                    dir="auto"
                    data-test="internal-note"
                >
                    {{ invoice.internal_note }}
                </p>
            </div>
            <Button
                v-if="can.create"
                variant="ghost"
                data-test="edit-note"
                @click="openNote"
                >{{ $t('invoices:texts.title_note') }}</Button
            >
        </div>

        <div
            v-if="invoice.warnings?.length || invoice.client_currency"
            class="rounded-lg border p-4 text-sm"
            role="status"
            data-test="warnings"
        >
            <p class="font-medium">{{ $t('invoices:check') }}</p>
            <ul class="list-disc ps-5">
                <li v-for="w in invoice.warnings" :key="w">{{ w }}</li>
                <li v-if="invoice.client_currency">
                    {{
                        $t('invoices:currency_client', {
                            client: invoice.client_currency,
                            draft: invoice.currency,
                        })
                    }}
                </li>
            </ul>
        </div>

        <div class="relative overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t('invoices:field.description') }}
                        </th>
                        <th
                            v-for="c in ['quantity', 'unit_price', 'net']"
                            :key="c"
                            scope="col"
                            :class="[
                                'px-4 py-2 text-end font-medium',
                                c !== 'net' && 'hidden sm:table-cell',
                            ]"
                        >
                            {{ $t(`invoices:field.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="l in invoice.lines"
                        :key="l.position"
                        class="border-t"
                    >
                        <td class="px-4 py-2">
                            <bdi>{{ l.description }}</bdi>
                            <span
                                v-if="l.discount_ppm"
                                class="text-muted-foreground"
                            >
                                ({{
                                    $t('invoices:document.line_discount', {
                                        percent: formatNumber(
                                            l.discount_ppm / 10000,
                                        ),
                                    })
                                }})
                            </span>
                            <span
                                class="block text-xs text-muted-foreground tabular-nums sm:hidden"
                                ><bdi
                                    >{{
                                        timeOf(l) !== null
                                            ? formatHours(timeOf(l) ?? 0)
                                            : readable(l.quantity, 0)
                                    }}
                                    {{ $t(`invoices:unit.${l.unit}`) }}
                                    {{ `(${readable(l.unit_price, 2)})` }}</bdi
                                ></span
                            >
                            <Button
                                v-if="isDraft && can.create && l.expense_id"
                                size="icon"
                                variant="ghost"
                                :aria-label="`${$t('invoices:expenses.remove')}: ${l.description}`"
                                data-test="remove-expense"
                                @click="removeExpense(l.expense_id)"
                                ><X class="size-4"
                            /></Button>
                        </td>
                        <td
                            class="hidden px-4 py-2 text-end tabular-nums sm:table-cell"
                        >
                            <bdi
                                >{{
                                    timeOf(l) !== null
                                        ? formatHours(timeOf(l) ?? 0)
                                        : readable(l.quantity, 0)
                                }}
                                {{ $t(`invoices:unit.${l.unit}`) }}</bdi
                            >
                        </td>
                        <td
                            class="hidden px-4 py-2 text-end tabular-nums sm:table-cell"
                        >
                            <bdi>{{ readable(l.unit_price, 2) }}</bdi>
                        </td>
                        <td class="px-4 py-2 text-end tabular-nums">
                            <bdi>{{ money(l.net_minor) }}</bdi>
                        </td>
                    </tr>
                </tbody>
                <tfoot class="border-t">
                    <tr v-if="invoice.discount_minor">
                        <td :colspan="wide ? 3 : 1" class="px-4 py-1 text-end">
                            {{
                                $t('invoices:document.discount', {
                                    percent: formatNumber(
                                        invoice.discount_ppm / 10000,
                                    ),
                                })
                            }}
                        </td>
                        <td class="px-4 py-1 text-end tabular-nums">
                            <bdi>{{ money(-invoice.discount_minor) }}</bdi>
                        </td>
                    </tr>
                    <tr>
                        <td :colspan="wide ? 3 : 1" class="px-4 py-1 text-end">
                            {{ $t('invoices:field.net') }}
                        </td>
                        <td class="px-4 py-1 text-end tabular-nums">
                            <bdi>{{ money(whole.net_minor ?? 0) }}</bdi>
                        </td>
                    </tr>
                    <tr
                        v-for="g in whole.groups"
                        :key="`${g.case}-${g.rate_ppm}`"
                    >
                        <td :colspan="wide ? 3 : 1" class="px-4 py-1 text-end">
                            {{
                                $t(taxOn(g.case), {
                                    rate: formatNumber(g.rate_ppm / 10000),
                                    net: money(g.net_minor),
                                })
                            }}
                        </td>
                        <td class="px-4 py-1 text-end tabular-nums">
                            <bdi>{{ money(g.tax_minor) }}</bdi>
                            <span
                                v-for="p in (g.parts?.length ?? 0) > 1
                                    ? g.parts
                                    : []"
                                :key="`${p.level}-${p.name}`"
                                class="block text-xs text-muted-foreground"
                                ><bdi
                                    >{{ p.name }}: {{ money(p.tax_minor) }}</bdi
                                ></span
                            >
                        </td>
                    </tr>
                    <tr v-if="whole.gross_minor !== null" class="font-medium">
                        <td :colspan="wide ? 3 : 1" class="px-4 py-2 text-end">
                            {{
                                $t(
                                    invoice.total
                                        ? 'invoices:document.whole_total'
                                        : 'invoices:field.gross',
                                )
                            }}
                        </td>
                        <td
                            class="px-4 py-2 text-end tabular-nums"
                            :data-test="invoice.total ? 'whole' : 'gross'"
                        >
                            <bdi>{{ money(whole.gross_minor) }}</bdi>
                        </td>
                    </tr>
                    <template v-if="invoice.total">
                        <tr
                            v-for="a in taken"
                            :key="a.number"
                            data-test="less-down-payment"
                        >
                            <td
                                :colspan="wide ? 3 : 1"
                                class="px-4 py-1 text-end"
                            >
                                {{
                                    $t('invoices:document.advance_less', {
                                        number: a.number,
                                        date: formatDay(a.date),
                                    })
                                }}
                                <span
                                    v-if="a.tax_minor"
                                    class="block text-xs text-muted-foreground"
                                    >{{
                                        $t('invoices:document.advance_tax', {
                                            net: money(a.net_minor),
                                            tax: money(a.tax_minor),
                                        })
                                    }}</span
                                >
                            </td>
                            <td class="px-4 py-1 text-end tabular-nums">
                                <bdi>{{ money(-a.gross_minor) }}</bdi>
                            </td>
                        </tr>
                        <tr
                            v-if="invoice.gross_minor !== null"
                            class="font-medium"
                        >
                            <td
                                :colspan="wide ? 3 : 1"
                                class="px-4 py-2 text-end"
                            >
                                {{ $t('invoices:document.to_pay') }}
                            </td>
                            <td
                                class="px-4 py-2 text-end tabular-nums"
                                data-test="gross"
                            >
                                <bdi>{{ money(invoice.gross_minor) }}</bdi>
                            </td>
                        </tr>
                    </template>
                </tfoot>
            </table>
        </div>
        <p v-for="n in invoice.notices" :key="n" class="text-sm">{{ n }}</p>

        <section
            v-if="handovers.length"
            class="space-y-2"
            data-test="handovers"
        >
            <h2 class="font-medium">{{ $t('invoices:handover.history') }}</h2>
            <ul class="text-sm">
                <li v-for="d in handovers" :key="d.id">
                    {{
                        $t(`invoices:handover.done_${d.kind}`, {
                            date: d.on ? formatDay(d.on) : '',
                        })
                    }}
                    <bdi v-if="d.reference">{{ d.reference }}</bdi>
                    <bdi v-if="d.by" class="text-muted-foreground">{{
                        d.by
                    }}</bdi>
                </li>
            </ul>
        </section>

        <section v-if="mails.length" class="space-y-2">
            <h2 class="font-medium">{{ $t('invoices:send.history') }}</h2>
            <ul class="text-sm">
                <li v-for="d in mails" :key="d.id">
                    <bdi
                        >{{
                            `${d.recipient} (${$t(`invoices:send.status_${d.status}`)})`
                        }}
                        <span
                            v-if="d.kind !== 'to'"
                            class="text-muted-foreground"
                        >
                            {{ d.kind.toUpperCase() }}
                        </span>
                        <span v-if="d.cleared" class="text-muted-foreground">
                            {{ $t('invoices:send.cleared') }}
                        </span>
                        <Button
                            v-if="
                                can.finalize &&
                                d.status === 'failed' &&
                                !d.cleared
                            "
                            variant="ghost"
                            data-test="retry-send"
                            @click="
                                router.post(
                                    InvoiceController.retry.url({
                                        invoice: invoice.id,
                                        delivery: d.id,
                                    }),
                                    {},
                                    { preserveScroll: true },
                                )
                            "
                            >{{ $t('invoices:send.retry') }}</Button
                        ></bdi
                    >
                </li>
            </ul>
        </section>

        <section v-if="invoice.payments.length" class="space-y-2">
            <h2 class="font-medium">{{ $t('invoices:payments') }}</h2>
            <ul class="text-sm">
                <li v-for="p in invoice.payments" :key="p.id">
                    <bdi
                        >{{ formatDay(p.paid_on) }}: {{ money(p.amount_minor) }}
                        {{ p.note }}</bdi
                    >
                </li>
            </ul>
        </section>
    </div>
    <!-- The draft editor: a page of its own, saved in one go (S-1742). -->
    <DraftEditor
        v-else
        :title="$t('invoices:editor.title')"
        :steps="[$t('invoices:live.edit'), $t('invoices:draft.preview')]"
        :finish="can.finalize"
        :processing="edit.processing"
        :unsaved="unsaved"
        @save="saveEdit()"
        @finish="finishEdit"
        @close="closeEditor"
    >
        <section class="grid gap-x-6 gap-y-5 sm:grid-cols-2">
            <h2 class="text-base font-medium sm:col-span-2">
                {{ $t('invoices:editor.section_recipient') }}
            </h2>
            <p class="font-medium sm:col-span-2">
                <bdi>{{ invoice.company }}</bdi>
            </p>
            <!-- A down payment has no service yet: its days stay as they are. -->
            <TextField
                v-if="!invoice.advance"
                v-model="edit.service_from"
                name="service_from"
                type="date"
                :label="$t('invoices:field.from')"
                :errors="editErrors"
                required
            />
            <TextField
                v-if="!invoice.advance"
                v-model="edit.service_to"
                name="service_to"
                type="date"
                :label="$t('invoices:field.to')"
                :errors="editErrors"
                required
            />
            <TextField
                v-model="edit.payment_days"
                name="payment_days"
                type="number"
                inputmode="numeric"
                :label="$t('invoices:field.payment_days')"
                :errors="editErrors"
            />
            <TextField
                v-model="dueDay"
                name="due_date"
                type="date"
                :label="$t('invoices:editor.due_date')"
                :errors="editErrors"
            />
            <p class="text-xs text-muted-foreground sm:col-span-2">
                {{
                    $t('invoices:editor.payment_days_hint', {
                        days: invoice.client_payment_days ?? 0,
                    })
                }}
            </p>
            <!-- The number is given at issue. New tab: what is typed here stays. -->
            <div
                class="flex min-h-10 flex-wrap items-center gap-2 text-sm sm:col-span-2"
                data-test="draft-number"
            >
                <span
                    >{{ $t('invoices:field.number') }}:
                    <span class="text-muted-foreground">{{
                        $t('invoices:editor.number_later')
                    }}</span></span
                >
                <template v-if="can.design">
                    <a
                        :href="`${SettingsController.index.url()}#settings-invoices`"
                        target="_blank"
                        rel="noopener"
                        class="inline-flex size-10 items-center justify-center rounded-md hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring focus-visible:outline-hidden"
                        :aria-label="$t('invoices:editor.number_settings')"
                        data-test="number-settings"
                        ><Settings2 class="size-4" aria-hidden="true"
                    /></a>
                    <a
                        :href="InvoiceDesignController.edit.url()"
                        target="_blank"
                        rel="noopener"
                        class="ms-auto inline-flex min-h-10 items-center underline"
                        data-test="editor-design"
                        >{{ $t('invoices:design.open') }}</a
                    >
                </template>
            </div>
        </section>
        <section class="grid gap-x-6 gap-y-5 border-t pt-6 sm:grid-cols-2">
            <h2 class="text-base font-medium sm:col-span-2">
                {{ $t('invoices:editor.section_lines') }}
            </h2>
            <LiveLines
                v-model="edit.lines"
                :url="InvoiceController.liveTotals.url(invoice.id)"
                :body="previewInput"
                :currency="invoice.currency"
                :errors="editErrors"
                :catalog="catalog"
            />
        </section>
        <section
            v-if="invoice.advances?.length"
            class="border-t pt-6"
            data-test="down-payments"
        >
            <fieldset class="space-y-1">
                <legend class="mb-2 text-base font-medium">
                    {{ $t('invoices:down_payment.take_off') }}
                </legend>
                <label
                    v-for="a in invoice.advances"
                    :key="a.number"
                    class="flex min-h-11 flex-wrap items-center gap-x-2 text-sm"
                    ><input
                        v-model="edit.down_payments"
                        type="checkbox"
                        :value="a.id"
                    /><bdi>{{ a.number }}</bdi
                    ><bdi>{{ formatDay(a.date) }}</bdi
                    ><bdi class="tabular-nums">{{ money(a.gross_minor) }}</bdi
                    ><span v-if="a.open_minor" class="text-destructive">{{
                        $t('invoices:down_payment.open', {
                            amount: money(a.open_minor),
                        })
                    }}</span></label
                >
                <InputError :message="editErrors.down_payments" />
            </fieldset>
        </section>
        <section class="grid gap-x-6 gap-y-5 border-t pt-6 sm:grid-cols-2">
            <h2 class="text-base font-medium sm:col-span-2">
                {{ $t('invoices:texts.title') }}
            </h2>
            <p class="text-xs text-muted-foreground sm:col-span-2">
                {{ $t('invoices:texts.hint') }}
            </p>
            <TextareaField
                v-model="edit.intro"
                name="intro"
                :maxlength="5000"
                :label="$t('invoices:texts.intro')"
                :errors="editErrors"
            />
            <TextBlocks
                v-model="edit.intro"
                :blocks="textBlocks"
                kind="intro"
                :locale="textLocale"
            />
            <TextareaField
                v-model="edit.closing"
                name="closing"
                :maxlength="5000"
                :label="$t('invoices:texts.closing')"
                :errors="editErrors"
            />
            <TextBlocks
                v-model="edit.closing"
                :blocks="textBlocks"
                kind="closing"
                :locale="textLocale"
            />
        </section>
        <section class="grid gap-x-6 gap-y-5 border-t pt-6 sm:grid-cols-2">
            <h2 class="text-base font-medium sm:col-span-2">
                {{ $t('invoices:editor.section_discount') }}
            </h2>
            <TextField
                v-model="edit.discount"
                name="discount"
                inputmode="decimal"
                :label="$t('invoices:field.discount')"
                :errors="editErrors"
            />
            <p class="text-xs text-muted-foreground sm:col-span-2">
                {{ $t('invoices:discount.hint') }}
            </p>
            <h3 class="border-t pt-4 text-sm font-semibold sm:col-span-2">
                {{ $t('invoices:references.title') }}
            </h3>
            <TextField
                v-model="edit.po_number"
                name="po_number"
                :maxlength="60"
                :label="$t('invoices:document.po_number')"
                :errors="editErrors"
            />
            <TextField
                v-model="edit.contract_number"
                name="contract_number"
                :maxlength="60"
                :label="$t('invoices:document.contract_number')"
                :errors="editErrors"
            />
            <SelectField
                v-model="edit.bank_charges"
                name="bank_charges"
                :label="$t('invoices:field.bank_charges')"
                :errors="editErrors"
                :options="
                    ['', 'payer', 'shared', 'payee'].map((value) => ({
                        value,
                        text: $t(`invoices:bank_charges.${value || 'none'}`),
                    }))
                "
            />
            <TextField
                v-if="can.finalize"
                v-model="edit.fiscal_reference"
                name="fiscal_reference"
                :maxlength="120"
                :label="$t('invoices:fiscal')"
                :errors="editErrors"
            />
            <label
                class="flex min-h-10 items-center gap-2 text-sm sm:col-span-2"
                ><input v-model="edit.other_place" type="checkbox" />{{
                    $t('invoices:references.other_place')
                }}</label
            >
            <template v-if="edit.other_place">
                <TextField
                    v-model="edit.ship_to.line1"
                    name="ship_to.line1"
                    :label="$t('crm:field.line1')"
                    :errors="editErrors"
                    required
                />
                <TextField
                    v-model="edit.ship_to.line2"
                    name="ship_to.line2"
                    :label="$t('crm:field.line2')"
                    :errors="editErrors"
                />
                <TextField
                    v-model="edit.ship_to.postal_code"
                    name="ship_to.postal_code"
                    :label="$t('crm:field.postal_code')"
                    :errors="editErrors"
                />
                <TextField
                    v-model="edit.ship_to.city"
                    name="ship_to.city"
                    :label="$t('crm:field.city')"
                    :errors="editErrors"
                    required
                />
                <RegionField
                    v-model="edit.ship_to.region"
                    name="ship_to.region"
                    :label="$t('crm:field.region')"
                    :errors="editErrors"
                    :country="edit.ship_to.country_code"
                />
                <CountryField
                    v-model="edit.ship_to.country_code"
                    name="ship_to.country_code"
                    :label="$t('crm:field.country')"
                    :errors="editErrors"
                />
            </template>
            <template v-if="fields.length">
                <h3 class="border-t pt-4 text-sm font-semibold sm:col-span-2">
                    {{ $t('invoices:fields.title') }}
                </h3>
                <template v-for="field in fields" :key="field.key">
                    <SelectField
                        v-if="field.type === 'select'"
                        v-model="edit.values[field.key]"
                        :name="`values.${field.key}`"
                        :label="field.label"
                        :options="[
                            { value: '', text: '-' },
                            ...field.options.map((o) => ({
                                value: o,
                                text: o,
                            })),
                        ]"
                        :errors="editErrors"
                    />
                    <TextField
                        v-else
                        v-model="edit.values[field.key]"
                        :name="`values.${field.key}`"
                        :decimal="field.type === 'number'"
                        :label="field.label"
                        :type="field.type === 'date' ? 'date' : 'text'"
                        :maxlength="200"
                        :errors="editErrors"
                    />
                </template>
            </template>
        </section>
        <!-- The draft as it would print, from what is typed here; nothing is saved (S-1703). -->
        <template v-if="invoice.kind === 'invoice'" #preview>
            <PdfPreview
                :url="InvoiceController.livePreview.url(invoice.id)"
                :body="previewInput"
                :name="$t('invoices:draft.preview')"
            />
        </template>
    </DraftEditor>

    <FormDialog
        v-model:open="finalizing"
        :title="$t('invoices:finalize')"
        :description="$t('invoices:finalize_confirm')"
        :save="$t('invoices:finalize')"
        :processing="action.processing"
        @submit="
            action
                .transform(() => ({ seen: invoice.seen }))
                .post(InvoiceController.finalize.url(invoice.id), close)
        "
        ><p v-if="actionError" class="text-sm text-destructive sm:col-span-2">
            {{ actionError }}
        </p></FormDialog
    >
    <FormDialog
        v-model:open="cancelling"
        :title="$t(cancelLabel)"
        :description="
            $t(
                invoice.kind === 'credit_note'
                    ? 'invoices:cancel_credit_note_confirm'
                    : 'invoices:cancel_confirm',
            )
        "
        :save="$t(cancelLabel)"
        :processing="action.processing || takeBack.processing"
        @submit="
            invoice.kind === 'credit_note'
                ? takeBack.post(InvoiceController.cancel.url(invoice.id), close)
                : action.post(InvoiceController.cancel.url(invoice.id), close)
        "
        ><TextField
            v-if="invoice.kind === 'credit_note'"
            v-model="takeBack.reason"
            name="reason"
            :label="$t('invoices:field.why')"
            :errors="takeBackErrors"
            required /><AskSecondLook
            :error="lookError(takeBack) ?? lookError(action)"
            :url="lookUrl"
            :data="{ action: 'cancel', reason: takeBack.reason || null }"
            @asked="asked"
    /></FormDialog>
    <FormDialog
        v-model:open="correcting"
        :title="$t('invoices:correct')"
        :description="$t('invoices:correct_confirm')"
        :save="$t('invoices:correct')"
        :processing="correct.processing"
        @submit="correct.post(InvoiceController.correct.url(invoice.id), close)"
        ><p v-if="correctError" class="text-sm text-destructive sm:col-span-2">
            {{ correctError }}
        </p>
        <AskSecondLook
            :error="lookError(correct)"
            :url="lookUrl"
            :data="{ action: 'cancel', reason: null }"
            @asked="asked"
    /></FormDialog>
    <FormDialog
        v-model:open="currencyOpen"
        :title="$t('invoices:field.currency')"
        :description="invoice.currency_kept ?? $t('invoices:currency_help')"
        :save="
            invoice.currency_kept
                ? ''
                : currency.currency === invoice.currency
                  ? $t('invoices:save')
                  : $t('invoices:currency_convert', {
                        client: currency.currency,
                    })
        "
        :processing="currency.processing"
        @submit="changeCurrency"
    >
        <SelectField
            v-if="!invoice.currency_kept"
            v-model="currency.currency"
            name="currency"
            :label="$t('invoices:field.currency')"
            :errors="currencyErrors"
            :options="currencies.map((value) => ({ value, text: value }))"
        />
        <p
            v-if="invoice.agreed"
            class="text-sm sm:col-span-2"
            data-test="agreed"
        >
            {{ $t('invoices:currency_agreed') }}
        </p>
        <div
            v-if="conversion"
            class="space-y-1 text-sm sm:col-span-2"
            role="status"
            data-test="conversion"
        >
            <p>
                {{
                    conversion.rate
                        ? $t('invoices:currency_rate', {
                              ...conversion.rate,
                              rate: showDecimal(conversion.rate.rate),
                              date: formatDay(conversion.rate.date),
                          })
                        : $t('invoices:currency_no_rate')
                }}
            </p>
            <p v-if="conversion.restored && conversion.converted">
                {{
                    $t('invoices:currency_restored', {
                        count: conversion.restored,
                    })
                }}
            </p>
            <dl class="grid grid-cols-[auto_1fr] gap-x-4 tabular-nums">
                <dt>{{ $t('invoices:currency_now') }}</dt>
                <dd>
                    <bdi>{{ total(conversion.before) }}</bdi>
                </dd>
                <dt>{{ $t('invoices:currency_then') }}</dt>
                <dd class="font-medium">
                    <bdi>{{ total(conversion.after) }}</bdi>
                </dd>
            </dl>
        </div>
    </FormDialog>
    <FormDialog
        v-model:open="discarding"
        :title="$t('invoices:discard')"
        :description="
            $t('invoices:discard_confirm') +
            (invoice.recurring
                ? ` ${$t('invoices:recurring.discard_warning')}`
                : '')
        "
        :save="$t('invoices:discard')"
        :processing="action.processing"
        @submit="
            action.delete(InvoiceController.discard.url(invoice.id), close)
        "
    />
    <FormDialog
        v-model:open="paying"
        :title="$t('invoices:pay')"
        :save="$t('invoices:save')"
        :processing="pay.processing"
        @submit="pay.post(InvoiceController.pay.url(invoice.id), close)"
    >
        <TextField
            v-model="pay.amount"
            name="amount"
            decimal
            :label="$t('invoices:field.amount')"
            :errors="payErrors"
            required
        />
        <TextField
            v-model="pay.paid_on"
            name="paid_on"
            type="date"
            :label="$t('invoices:field.paid_on')"
            :errors="payErrors"
            required
        />
        <TextField
            v-model="pay.note"
            name="note"
            :label="$t('invoices:field.note')"
            :errors="payErrors"
        />
    </FormDialog>
    <FormDialog
        v-model:open="overriding"
        :title="$t('invoices:override.title')"
        :description="$t('invoices:override.description')"
        :save="$t('invoices:save')"
        :processing="override.processing"
        @submit="
            override
                .transform((d) => ({ ...d, case: d.case || null }))
                .put(InvoiceController.taxCase.url(invoice.id), close)
        "
    >
        <SelectField
            v-model="override.case"
            name="case"
            :label="$t('invoices:override.title')"
            :errors="overrideErrors"
            :options="[
                { value: '', text: t('invoices:case.rules') },
                ...cases.map((value) => ({
                    value,
                    text: t(`invoices:case.${value.toLowerCase()}`),
                })),
            ]"
        />
        <TextField
            v-model="override.reason"
            name="reason"
            :label="$t('invoices:field.why')"
            :errors="overrideErrors"
            required
        />
    </FormDialog>
    <FormDialog
        v-model:open="crediting"
        :title="$t('invoices:credit.title')"
        :description="$t('invoices:credit.description')"
        :save="$t('invoices:credit.title')"
        :processing="credit.processing"
        @submit="credit.post(InvoiceController.credit.url(invoice.id), close)"
    >
        <TextField
            v-for="l in invoice.lines"
            :key="l.position"
            :model-value="credit.lines[l.position] ?? ''"
            :name="`lines.${l.position}`"
            inputmode="decimal"
            :label="`${l.description} (${money(l.net_minor - (l.discount_share_minor ?? 0))})`"
            :errors="creditErrors"
            @update:model-value="
                credit.lines[l.position] = String($event ?? '')
            "
        />
        <TextField
            v-model="credit.reason"
            name="reason"
            :label="$t('invoices:field.why')"
            :errors="creditErrors"
            required
        />
        <AskSecondLook
            :error="lookError(credit)"
            :url="lookUrl"
            :data="{
                action: 'credit',
                lines: credit.lines,
                reason: credit.reason,
            }"
            @asked="asked"
        />
    </FormDialog>
    <FormDialog
        v-model:open="handingOver"
        :title="$t(`invoices:handover.${handWay}`)"
        :description="
            $t(`invoices:handover.help_${handWay}`) +
            (hasXml ? ` ${$t('invoices:handover.help_xml')}` : '')
        "
        :save="$t('invoices:handover.save')"
        :processing="handover.processing"
        @submit="
            handover.post(
                InvoiceController.handOver.url(props.invoice.id),
                close,
            )
        "
    >
        <TextField
            v-model="handover.delivered_on"
            name="delivered_on"
            :label="$t('invoices:handover.day')"
            :errors="handoverErrors"
            type="date"
            required
        />
        <TextField
            v-model="handover.reference"
            name="reference"
            :label="$t(`invoices:handover.reference_${handWay}`)"
            :errors="handoverErrors"
            :maxlength="120"
        />
    </FormDialog>

    <FormDialog
        v-model:open="sending"
        :title="$t('invoices:send.title')"
        :description="$t('invoices:send.description')"
        :save="$t('invoices:send.title')"
        :processing="send.processing"
        @submit="sendMail"
    >
        <label
            v-for="r in recipients"
            :key="r"
            class="flex items-center gap-2 text-sm sm:col-span-2"
            ><input
                v-model="send.recipients"
                type="checkbox"
                :value="r"
            /><bdi>{{ r }}</bdi></label
        >
        <p
            v-if="recipients.length === 0"
            class="text-sm text-muted-foreground sm:col-span-2"
        >
            {{ $t('invoices:send.none') }}
        </p>
        <TextField
            v-model="send.other"
            class="sm:col-span-2"
            name="recipients_other"
            :label="$t('invoices:send.other')"
            :errors="sendErrors"
        />
        <InputError class="sm:col-span-2" :message="listError('recipients')" />
        <TextField
            v-model="send.cc"
            name="cc"
            :label="$t('invoices:send.cc')"
            :errors="sendErrors"
        />
        <TextField
            v-model="send.bcc"
            name="bcc"
            :label="$t('invoices:send.bcc')"
            :errors="sendErrors"
        />
        <div
            v-if="sendErrors.confirmed_recipients || checked"
            class="space-y-2 rounded-lg border p-3 sm:col-span-2"
            data-test="new-address"
        >
            <InputError :message="sendErrors.confirmed_recipients" />
            <label class="flex min-h-11 items-center gap-2 text-sm"
                ><input
                    v-model="checked"
                    type="checkbox"
                    data-test="address-checked"
                />{{ $t('invoices:send.address_checked') }}</label
            >
        </div>
        <InputError
            class="sm:col-span-2"
            :message="listError('cc') ?? listError('bcc')"
        />
        <TextField
            v-model="send.subject"
            class="sm:col-span-2"
            name="subject"
            :maxlength="150"
            :label="$t('invoices:send.own_subject')"
            :errors="sendErrors"
        />
        <TextareaField
            v-model="send.message"
            class="sm:col-span-2"
            name="message"
            :maxlength="5000"
            :label="$t('invoices:send.own_message')"
            :errors="sendErrors"
        />
        <FileDrop
            v-model="send.attachment"
            class="sm:col-span-2"
            name="attachment"
            accept=".pdf,.png,.jpg,.jpeg,.csv,.xlsx,.docx"
            :label="$t('invoices:send.attachment')"
            :help="
                $t('core:file.kinds', {
                    kinds: 'PDF, PNG, JPG, CSV, XLSX, DOCX',
                })
            "
            :error="sendErrors.attachment"
        />
    </FormDialog>
    <FormDialog
        v-model:open="expensesOpen"
        :title="$t('invoices:expenses.title')"
        :description="$t('invoices:expenses.description')"
        :save="$t('invoices:expenses.add')"
        :processing="adding.processing"
        @submit="
            adding.post(InvoiceController.addExpenses.url(invoice.id), close)
        "
    >
        <p
            v-if="expenses.length > AT_ONCE"
            class="text-sm text-muted-foreground sm:col-span-2"
        >
            {{ $t('invoices:expenses.more', { count: AT_ONCE }) }}
        </p>
        <label
            v-for="e in expenses"
            :key="e.id"
            class="flex items-center gap-2 text-sm sm:col-span-2"
            ><input v-model="adding.ids" type="checkbox" :value="e.id" /><bdi
                >{{ e.description }}, {{ e.person }},
                {{ formatMoney(e.net_minor, e.currency) }}</bdi
            ></label
        >
        <SelectField
            v-model="adding.rate_class"
            name="rate_class"
            :label="$t('invoices:field.rate_class')"
            :errors="addingErrors"
            :options="rateClasses()"
        />
        <p class="text-sm text-muted-foreground sm:col-span-2">
            {{ $t('invoices:expenses.rate_class_help') }}
        </p>
        <p
            v-if="addingErrors.ids ?? addingErrors.invoice"
            class="text-sm text-destructive sm:col-span-2"
            role="alert"
        >
            {{ addingErrors.ids ?? addingErrors.invoice }}
        </p>
    </FormDialog>
    <FormDialog
        v-model:open="taxOutOpen"
        :title="$t('invoices:tax_out.title')"
        :description="$t('invoices:tax_out.description')"
        :save="$t('invoices:tax_out.do')"
        :processing="action.processing"
        @submit="action.post(InvoiceController.taxOut.url(invoice.id), close)"
    />
    <FormDialog
        v-model:open="noteOpen"
        :title="$t('invoices:texts.note')"
        :description="$t('invoices:texts.note_hint')"
        :save="$t('invoices:save')"
        :processing="note.processing"
        @submit="note.put(InvoiceController.note.url(invoice.id), close)"
    >
        <TextareaField
            v-model="note.internal_note"
            name="internal_note"
            :maxlength="5000"
            :label="$t('invoices:texts.note')"
            :errors="note.errors"
        />
        <TextBlocks
            v-if="isDraft && can.create"
            v-model="note.internal_note"
            :blocks="textBlocks"
            kind="note"
            :locale="textLocale"
        />
    </FormDialog>
    <FormDialog
        v-model:open="fiscalOpen"
        :title="$t('invoices:fiscal')"
        :description="isDraft ? undefined : $t('invoices:fiscal_after_issue')"
        :save="$t('invoices:save')"
        :processing="fiscal.processing"
        @submit="saveFiscal"
    >
        <TextField
            v-model="fiscal.fiscal_reference"
            name="fiscal_reference"
            :label="$t('invoices:fiscal')"
            :errors="fiscalErrors"
            :required="!isDraft"
        />
        <TextField
            v-if="invoice.fiscal_reference && !isDraft"
            v-model="fiscal.reason"
            name="reason"
            :label="$t('invoices:field.reason')"
            :errors="fiscalErrors"
            required
        />
    </FormDialog>
</template>
