<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { FileText } from '@lucide/vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import CountryField from '@/components/CountryField.vue';
import RegionField from '@/components/RegionField.vue';
import FormDialog from '@/components/FormDialog.vue';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import ListFilters from '@/components/ListFilters.vue';
import SavedViews from '@/components/SavedViews.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDay, formatMoney } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import type { SavedViewsBar } from '@/types/savedViews';

const props = defineProps<{
    /** What the list is filtered by. */
    filters: Record<string, string>;
    saved: SavedViewsBar;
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
    /** Defaults for somebody who is no customer yet; null without the right. */
    prospect: {
        country: string;
        locale: string;
        locales: { value: string; text: string }[];
    } | null;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: t('quotes:title'), href: QuoteController.index() },
        ],
    }),
});

const open = ref(false);
// No customer is preselected, so a wrong one is not kept by accident.
const form = useForm({
    company_id: '',
    title: '',
});
const isNew = ref(false);
const person = ref({
    name: '',
    email: '',
    contact_name: '',
    business: '1',
    country_code: props.prospect?.country ?? '',
    vat_id: '',
    line1: '',
    postal_code: '',
    city: '',
    region: '',
    document_locale: props.prospect?.locale ?? '',
});

// A state belongs to its country.
watch(
    () => person.value.country_code,
    () => (person.value.region = ''),
);

function create(): void {
    form.transform((data) =>
        isNew.value ? { title: data.title, prospect: person.value } : data,
    ).post(QuoteController.store.url());
}
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
</script>

<template>
    <Head :title="$t('quotes:title')" />

    <div class="space-y-6 px-4 py-6">
        <div
            class="flex flex-wrap items-start justify-between gap-4 [&>header]:mb-0"
        >
            <Heading
                :title="$t('quotes:title')"
                about="quote"
                :description="$t('quotes:description')"
            />
            <Button
                v-if="canCreate"
                data-test="new-quote"
                @click="open = true"
                >{{ $t('quotes:new') }}</Button
            >
        </div>
        <SavedViews :saved="saved" :address="filters" />
        <ListFilters
            validity
            :empty="quotes.data.length === 0"
            :url="QuoteController.index.url()"
            :export-url="QuoteController.exportMethod.url()"
            :filters="filters"
            :companies="companies"
            :statuses="
                ['draft', 'sent', 'expired', 'accepted', 'declined'].map(
                    (value) => ({ value, text: $t(`quotes:status.${value}`) }),
                )
            "
            :sorts="[
                { value: '', text: $t('quotes:field.number') },
                { value: 'net', text: $t('quotes:field.net') },
                { value: 'valid_until', text: $t('quotes:field.valid_until') },
            ]"
        />
        <EmptyState
            v-if="quotes.data.length === 0"
            :icon="FileText"
            :title="
                Object.keys(filters).length
                    ? $t('core:list.no_match')
                    : $t('quotes:empty')
            "
            :description="
                Object.keys(filters).length
                    ? undefined
                    : $t('core:what.quote.is')
            "
        >
            <Button
                v-if="canCreate && !Object.keys(filters).length"
                data-test="new-quote-empty"
                @click="open = true"
                >{{ $t('quotes:new') }}</Button
            >
        </EmptyState>
        <div v-else class="relative overflow-x-auto rounded-lg border">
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
                                class="text-link underline-offset-4 hover:underline"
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
        @submit="create"
    >
        <Button
            v-if="prospect"
            type="button"
            variant="outline"
            class="justify-self-start"
            data-test="toggle-prospect"
            @click="isNew = !isNew"
            >{{
                $t(isNew ? 'quotes:prospect.existing' : 'quotes:prospect.new')
            }}</Button
        >
        <SelectField
            v-if="!isNew"
            v-model="form.company_id"
            name="company_id"
            :label="$t('quotes:field.company')"
            :hint="prospect ? $t('core:what.hint.client') : undefined"
            :errors="errors"
            :options="[
                { value: '', text: $t('quotes:prospect.choose') },
                ...companies,
            ]"
        />
        <template v-else-if="prospect">
            <TextField
                v-model="person.name"
                name="prospect.name"
                :maxlength="191"
                :label="$t('quotes:prospect.name')"
                :hint="$t('core:what.hint.client')"
                :errors="errors"
                required
            />
            <TextField
                v-model="person.email"
                name="prospect.email"
                type="email"
                :maxlength="191"
                :label="$t('quotes:prospect.email')"
                :errors="errors"
                required
            />
            <TextField
                v-model="person.contact_name"
                name="prospect.contact_name"
                :maxlength="120"
                :label="$t('quotes:prospect.contact_name')"
                :errors="errors"
            />
            <SelectField
                v-model="person.business"
                name="prospect.business"
                :label="$t('quotes:prospect.type')"
                :errors="errors"
                :options="[
                    { value: '1', text: $t('quotes:prospect.business') },
                    { value: '0', text: $t('quotes:prospect.private') },
                ]"
            />
            <CountryField
                v-model="person.country_code"
                name="prospect.country_code"
                :label="$t('quotes:prospect.country')"
                :errors="errors"
            />
            <TextField
                v-if="person.business === '1'"
                v-model="person.vat_id"
                name="prospect.vat_id"
                :maxlength="20"
                :label="$t('quotes:prospect.vat_id')"
                :errors="errors"
            />
            <TextField
                v-model="person.line1"
                name="prospect.line1"
                :maxlength="191"
                :label="$t('quotes:prospect.line1')"
                :errors="errors"
                required
            />
            <TextField
                v-model="person.postal_code"
                name="prospect.postal_code"
                :maxlength="20"
                :label="$t('quotes:prospect.postal_code')"
                :errors="errors"
            />
            <TextField
                v-model="person.city"
                name="prospect.city"
                :maxlength="120"
                :label="$t('quotes:prospect.city')"
                :errors="errors"
                required
            />
            <RegionField
                v-if="person.country_code === 'US'"
                v-model="person.region"
                name="prospect.region"
                :label="$t('quotes:prospect.region')"
                :errors="errors"
                :country="person.country_code"
            />
            <SelectField
                v-model="person.document_locale"
                name="prospect.document_locale"
                :label="$t('quotes:prospect.locale')"
                :errors="errors"
                :options="prospect.locales"
            />
        </template>
        <TextField
            v-model="form.title"
            name="title"
            :maxlength="191"
            :label="$t('quotes:field.title')"
            :errors="errors"
            :required="!isNew"
        />
    </FormDialog>
</template>
