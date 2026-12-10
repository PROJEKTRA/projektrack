<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import FormDialog from '@/components/FormDialog.vue';
import Heading from '@/components/Heading.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';

const props = defineProps<{
    quotes: {
        data: {
            id: string;
            number: string;
            title: string;
            company: string;
            currency: string;
            version: number;
            status: string;
            valid_until: string;
            net_minor: number;
        }[];
        prev_page_url: string | null;
        next_page_url: string | null;
    };
    companies: { value: string; text: string }[];
    canCreate: boolean;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('quotes:title'), href: QuoteController.index() },
        ],
    }),
});

const open = ref(false);
const form = useForm({
    company_id: props.companies[0]?.value ?? '',
    title: '',
});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
</script>

<template>
    <Head :title="$t('quotes:title')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('quotes:title')"
                :description="$t('quotes:description')"
            />
            <Button
                v-if="canCreate"
                data-test="new-quote"
                @click="open = true"
                >{{ $t('quotes:new') }}</Button
            >
        </div>
        <p v-if="quotes.data.length === 0" class="text-muted-foreground">
            {{ $t('quotes:empty') }}
        </p>
        <div v-else class="overflow-x-auto rounded-lg border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-muted-foreground">
                    <tr>
                        <th
                            v-for="c in [
                                'number',
                                'title',
                                'company',
                                'status',
                                'valid_until',
                                'net',
                            ]"
                            :key="c"
                            scope="col"
                            class="px-4 py-2 text-start font-medium"
                        >
                            {{ $t(`quotes:field.${c}`) }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="q in quotes.data" :key="q.id" class="border-t">
                        <td class="px-4 py-2 whitespace-nowrap">
                            <Link
                                :href="QuoteController.show(q.id)"
                                class="text-primary underline-offset-4 hover:underline"
                                ><bdi
                                    >{{ q.number }}
                                    {{
                                        $t('quotes:version', {
                                            version: q.version,
                                        })
                                    }}</bdi
                                ></Link
                            >
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ q.title }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ q.company }}</bdi>
                        </td>
                        <td class="px-4 py-2">
                            <Badge variant="secondary">{{
                                $t(`quotes:status.${q.status}`)
                            }}</Badge>
                        </td>
                        <td class="px-4 py-2">
                            <bdi>{{ formatDay(q.valid_until) }}</bdi>
                        </td>
                        <td class="px-4 py-2 tabular-nums">
                            <bdi>{{
                                formatMoney(q.net_minor, q.currency)
                            }}</bdi>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div
            v-if="quotes.prev_page_url || quotes.next_page_url"
            class="flex gap-2"
        >
            <Button v-if="quotes.prev_page_url" as-child variant="secondary"
                ><Link :href="quotes.prev_page_url">{{
                    $t('quotes:previous')
                }}</Link></Button
            >
            <Button v-if="quotes.next_page_url" as-child variant="secondary"
                ><Link :href="quotes.next_page_url">{{
                    $t('quotes:next')
                }}</Link></Button
            >
        </div>
    </div>

    <FormDialog
        v-model:open="open"
        :title="$t('quotes:new')"
        :save="$t('quotes:create')"
        :processing="form.processing"
        @submit="form.post(QuoteController.store.url())"
    >
        <SelectField
            v-model="form.company_id"
            name="company_id"
            :label="$t('quotes:field.company')"
            :errors="errors"
            :options="companies"
        />
        <TextField
            v-model="form.title"
            name="title"
            :maxlength="191"
            :label="$t('quotes:field.title')"
            :errors="errors"
            required
        />
    </FormDialog>
</template>
