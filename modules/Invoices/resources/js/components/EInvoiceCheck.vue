<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { ref } from 'vue';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import { requestJson } from '@/lib/requestJson';

/** Which checks a draft gets as an e-invoice, and all of them at once on request (S-1838). */
const props = defineProps<{ invoiceId: string; official: 'on' | 'off' }>();

interface Result {
    steps: { step: string; state: string }[];
    problems: { code: string; text: string; stops: boolean }[];
}

const result = ref<Result | null>(null);
const error = ref('');
const busy = ref(false);

async function check(): Promise<void> {
    busy.value = true;
    error.value = '';
    result.value = null;
    const answer = await requestJson<Result>(
        'POST',
        InvoiceController.check.url(props.invoiceId),
        {},
    );
    busy.value = false;

    if (answer.ok) {
        result.value = answer.data;
    } else {
        error.value = answer.message ?? t('core:common.error_title');
    }
}
</script>

<template>
    <section
        class="rounded-lg border p-4 text-sm"
        data-test="einvoice-check"
        aria-labelledby="einvoice-check-title"
    >
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <h2 id="einvoice-check-title" class="font-medium">
                    {{ $t('invoices:official.title') }}
                </h2>
                <p class="text-muted-foreground">
                    {{ $t(`invoices:official.before_${official}`) }}
                </p>
            </div>
            <Button
                v-if="official === 'on'"
                variant="outline"
                size="sm"
                data-test="einvoice-check-now"
                :disabled="busy"
                @click="check"
                >{{ $t('invoices:official.now') }}</Button
            >
        </div>
        <div role="status">
            <template v-if="result">
                <dl class="mt-3 grid gap-x-4 gap-y-1 sm:grid-cols-[auto_1fr]">
                    <template v-for="s in result.steps" :key="s.step">
                        <dt class="font-medium">
                            {{ $t(`invoices:official.step.${s.step}`) }}
                        </dt>
                        <dd :data-test="`einvoice-step-${s.step}`">
                            {{ $t(`invoices:official.state.${s.state}`) }}
                        </dd>
                    </template>
                </dl>
                <ul
                    v-if="result.problems.length"
                    class="mt-3 list-disc space-y-1 ps-5"
                >
                    <li
                        v-for="(p, i) in result.problems"
                        :key="i"
                        :class="p.stops ? 'text-destructive' : ''"
                        dir="auto"
                    >
                        {{ p.text }}
                    </li>
                </ul>
            </template>
        </div>
        <p v-if="error" class="mt-3 text-destructive" role="alert">
            {{ error }}
        </p>
    </section>
</template>
