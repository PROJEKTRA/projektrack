<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
// The look of quotes or of service reports: the same as invoices, or its own (S-1704).
import { useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';
import InvoiceDesignController from '@/actions/Modules/Invoices/Http/InvoiceDesignController';
import { Button } from '@/components/ui/button';
import LookFields from './LookFields.vue';

type Look = {
    color: string | null;
    font: string | null;
    size: string | null;
    logo_position: string | null;
    logo_size: string | null;
};

const props = defineProps<{
    type: 'quotes' | 'reports';
    look: Look & {
        same: boolean;
        header_line?: string | null;
        footer_line?: string | null;
    };
    /** What it looks like as long as it follows invoices: where an own look starts from. */
    invoice: Look;
    choices: {
        font: string[];
        size: string[];
        logo_position: string[];
        logo_size: string[];
    };
}>();

const from = props.look.same ? props.invoice : props.look;
const form = useForm({
    same: props.look.same,
    color: from.color ?? '',
    font: from.font ?? '',
    size: from.size ?? '',
    logo_position: from.logo_position ?? '',
    logo_size: from.logo_size ?? '',
    // Never copied from invoices: left empty they keep following them.
    header_line: props.look.header_line ?? '',
    footer_line: props.look.footer_line ?? '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
// The page keeps this form when the invoice look changes: while it follows
// invoices, an own look still starts from what they look like now.
watch(
    () => props.invoice,
    (invoice) => {
        if (props.look.same && form.same) {
            form.color = invoice.color ?? '';
            form.font = invoice.font ?? '';
            form.size = invoice.size ?? '';
            form.logo_position = invoice.logo_position ?? '';
            form.logo_size = invoice.logo_size ?? '';
        }
    },
);

function save(): void {
    form.transform((data) => ({
        document: props.type,
        same: data.same,
        color: data.color || null,
        font: data.font || null,
        size: data.size || null,
        logo_position: data.logo_position || null,
        logo_size: data.logo_size || null,
        header_line: data.header_line || null,
        footer_line: data.footer_line || null,
    })).put(InvoiceDesignController.update.url(), { preserveScroll: true });
}
</script>

<template>
    <section class="space-y-4" :data-test="`look-${type}`">
        <label class="flex min-h-10 items-center gap-2 text-sm">
            <input v-model="form.same" type="checkbox" data-test="look-same" />
            {{ $t('invoices:design.look_same') }}
        </label>
        <p class="text-sm text-muted-foreground">
            {{ $t('invoices:design.look_help') }}
        </p>
        <template v-if="!form.same">
            <LookFields
                :id="type"
                v-model="form"
                :errors="errors"
                :choices="choices"
            />
        </template>
        <Button
            type="button"
            class="min-h-10"
            :disabled="form.processing"
            data-test="save-look"
            @click="save"
            >{{ $t('core:common.save') }}</Button
        >
    </section>
</template>
