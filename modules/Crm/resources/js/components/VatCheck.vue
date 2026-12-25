<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import VatCheckController from '@/actions/Modules/Crm/Http/VatCheckController';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatDateTime } from '@/i18n/formats';

export type VatCheckData = {
    enabled: boolean;
    /** What counts for the number, name and address of today. */
    state: 'valid' | 'differs' | 'invalid' | 'unchecked';
    /** The answer is older than 30 days. */
    old: boolean;
    register: 'vies' | 'bzst' | null;
    /** Name and address are sent as well. */
    qualified: boolean;
    checks: {
        id: string;
        vat_id: string;
        register: 'vies' | 'bzst';
        qualified: boolean;
        valid: boolean;
        about: Record<string, string | null>;
        told: {
            name?: string;
            address?: string;
            matches?: Record<string, string>;
            valid_from?: string;
            valid_to?: string;
            special?: boolean;
        };
        reference: string | null;
        checked_at: string;
        checked_by: string | null;
        answer: string;
        answer_hash: string;
    }[];
};

/** The VAT number of a client at the public register, and the proof (S-1799). */
const props = defineProps<{
    company: string;
    check: VatCheckData;
    manage: boolean;
}>();
const asking = ref(false);

function ask(): void {
    router.post(
        VatCheckController.store.url(props.company),
        {},
        {
            preserveScroll: true,
            onStart: () => (asking.value = true),
            onFinish: () => (asking.value = false),
        },
    );
}
</script>

<template>
    <section class="space-y-3 text-sm" data-test="vat-check">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <h2 class="text-base font-medium">
                {{ $t('crm:vat_check.title') }}
            </h2>
            <Button
                v-if="check.enabled && manage"
                size="sm"
                variant="secondary"
                :disabled="asking"
                data-test="vat-check-now"
                @click="ask"
                >{{ $t('crm:vat_check.now') }}</Button
            >
        </div>
        <p class="flex flex-wrap items-center gap-2">
            <Badge
                :variant="
                    check.state === 'invalid'
                        ? 'destructive'
                        : check.state === 'valid'
                          ? 'default'
                          : 'secondary'
                "
                data-test="vat-check-state"
                >{{ $t(`crm:vat_check.state.${check.state}`) }}</Badge
            >
            <span v-if="check.old" class="text-muted-foreground">{{
                $t('crm:vat_check.old')
            }}</span>
        </p>
        <p v-if="check.enabled && manage" class="text-muted-foreground">
            {{
                $t(
                    check.qualified
                        ? 'crm:vat_check.sends_all'
                        : 'crm:vat_check.sends',
                    {
                        register: $t(
                            `crm:vat_check.register.${check.register}`,
                        ),
                    },
                )
            }}
        </p>
        <ul class="space-y-3">
            <li v-for="c in check.checks" :key="c.id">
                <p>
                    <bdi class="font-medium">{{ c.vat_id }}</bdi>:
                    {{
                        $t(
                            c.valid
                                ? 'crm:vat_check.state.valid'
                                : 'crm:vat_check.state.invalid',
                        )
                    }}
                </p>
                <p class="text-muted-foreground">
                    <bdi>{{ formatDateTime(c.checked_at) }}</bdi><template
                        v-if="c.checked_by"
                        >, <bdi>{{ c.checked_by }}</bdi></template
                    >, {{ $t(`crm:vat_check.register.${c.register}`) }}
                </p>
                <p v-if="c.reference" class="text-muted-foreground">
                    {{ $t('crm:vat_check.reference') }}:
                    <bdi>{{ c.reference }}</bdi>
                </p>
                <p v-if="c.told.valid_from || c.told.valid_to">
                    {{
                        $t('crm:vat_check.days', {
                            from: c.told.valid_from
                                ? formatDate(c.told.valid_from)
                                : '…',
                            to: c.told.valid_to
                                ? formatDate(c.told.valid_to)
                                : '…',
                        })
                    }}
                </p>
                <p v-if="c.told.special">
                    {{ $t('crm:vat_check.outcome.special') }}
                </p>
                <ul
                    v-if="c.told.matches"
                    class="text-muted-foreground"
                    data-test="vat-check-matches"
                >
                    <li v-for="(answer, field) in c.told.matches" :key="field">
                        {{ $t(`crm:vat_check.field.${field}`) }}
                        <template v-if="c.about[field]"
                            >(<bdi>{{ c.about[field] }}</bdi
                            >)</template
                        >: {{ $t(`crm:vat_check.match.${answer}`) }}
                    </li>
                </ul>
                <p
                    v-if="c.told.name || c.told.address"
                    class="text-muted-foreground"
                >
                    {{ $t('crm:vat_check.told') }}:
                    <bdi>{{
                        [c.told.name, c.told.address].filter(Boolean).join(', ')
                    }}</bdi>
                </p>
                <details>
                    <summary class="min-h-10 cursor-pointer py-2">
                        {{ $t('crm:vat_check.answer') }}
                    </summary>
                    <pre
                        dir="ltr"
                        class="overflow-x-auto rounded-md bg-muted p-3 text-xs"
                        >{{ c.answer }}</pre>
                    <p class="text-xs break-all text-muted-foreground">
                        <bdi>{{ `SHA-256: ${c.answer_hash}` }}</bdi>
                    </p>
                </details>
            </li>
        </ul>
    </section>
</template>
