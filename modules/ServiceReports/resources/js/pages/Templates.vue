<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import ReportController from '@/actions/Modules/ServiceReports/Http/ReportController';
import ReportTemplateController from '@/actions/Modules/ServiceReports/Http/ReportTemplateController';
import FileDrop from '@/components/FileDrop.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';

type Choice = { value: string; text: string };

const props = defineProps<{
    templates: {
        id: string;
        company: string | null;
        locale: string | null;
        name: string;
        // The virus scan locked it.
        usable: boolean;
        saved_at: string | null;
    }[];
    placeholders: { name: string; meaning: string; required: boolean }[];
    // Customers with a project.
    companies: Choice[];
    languages: Choice[];
    // The language of the company.
    locale: string;
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('service_reports:title'),
                href: ReportController.index(),
            },
            {
                title: t('service_reports:template.title'),
                href: ReportTemplateController.index(),
            },
        ],
    }),
});

const starter = ref(props.locale);
const form = useForm({
    file: null as File | null,
    company_id: '',
    locale: '',
});
const removal = useForm({});
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
// A sample that could not be made comes back to this page.
const refused = computed(
    () =>
        (usePage().props.errors as Record<string, string> | undefined)?.report,
);
const language = (locale: string): string =>
    props.languages.find((l) => l.value === locale)?.text ?? locale;

function save(): void {
    form.transform((data) => ({
        ...data,
        company_id: data.company_id || null,
        locale: data.locale || null,
    })).post(ReportTemplateController.store.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
    });
}

function remove(row: (typeof props.templates)[number]): void {
    if (
        window.confirm(
            t('service_reports:template.remove_question', {
                name: row.name,
                customer:
                    row.company ?? t('service_reports:template.all_customers'),
            }),
        )
    ) {
        removal.delete(ReportTemplateController.destroy.url(row.id), {
            preserveScroll: true,
        });
    }
}
</script>

<template>
    <Head :title="$t('service_reports:template.title')" />

    <div class="space-y-8 px-4 py-6">
        <Heading
            :title="$t('service_reports:template.title')"
            :description="$t('service_reports:template.description')"
        />
        <p class="max-w-prose text-sm" data-test="pdf-note">
            {{ $t('service_reports:template.pdf') }}
        </p>
        <InputError :message="refused" />

        <section v-if="templates.length > 0" class="space-y-3">
            <h2 class="text-lg font-medium">
                {{ $t('service_reports:template.yours') }}
            </h2>
            <ul class="divide-y rounded-lg border">
                <li
                    v-for="row in templates"
                    :key="row.id"
                    class="flex flex-wrap items-center justify-between gap-3 px-3 py-3 text-sm"
                    data-test="template-row"
                >
                    <div class="space-y-1">
                        <p class="font-medium">
                            <bdi>{{
                                row.company ??
                                $t('service_reports:template.all_customers')
                            }}</bdi>,
                            <bdi>{{
                                row.locale
                                    ? language(row.locale)
                                    : $t(
                                          'service_reports:template.all_languages',
                                      )
                            }}</bdi>
                        </p>
                        <p class="text-muted-foreground">
                            <bdi>{{ row.name }}</bdi>
                            <template v-if="row.saved_at">
                                ·
                                <bdi>{{ formatDateTime(row.saved_at) }}</bdi>
                            </template>
                        </p>
                        <p v-if="!row.usable" class="text-destructive">
                            {{ $t('service_reports:template.unusable') }}
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            v-if="row.usable"
                            as="a"
                            size="sm"
                            variant="secondary"
                            :href="ReportTemplateController.sample.url(row.id)"
                            data-test="template-sample"
                            >{{ $t('service_reports:template.sample') }}</Button
                        >
                        <Button
                            size="sm"
                            variant="ghost"
                            :disabled="removal.processing"
                            :aria-label="`${$t('service_reports:template.remove')}: ${row.name}`"
                            data-test="template-remove"
                            @click="remove(row)"
                            >{{ $t('service_reports:template.remove') }}</Button
                        >
                    </div>
                </li>
            </ul>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-medium">
                {{ $t('service_reports:template.start') }}
            </h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{ $t('service_reports:template.start_help') }}
            </p>
            <div class="flex max-w-xl flex-wrap items-end gap-3">
                <SelectField
                    v-model="starter"
                    class="min-w-48 grow"
                    name="starter"
                    :label="$t('service_reports:look.locale')"
                    :errors="{}"
                    :options="languages"
                />
                <Button
                    as="a"
                    variant="secondary"
                    :href="ReportTemplateController.starter.url(starter)"
                    data-test="template-starter"
                    >{{ $t('service_reports:template.starter') }}</Button
                >
            </div>
        </section>

        <form class="space-y-3" @submit.prevent="save">
            <h2 class="text-lg font-medium">
                {{ $t('service_reports:template.upload') }}
            </h2>
            <div class="grid max-w-3xl gap-4 sm:grid-cols-2">
                <FileDrop
                    v-model="form.file"
                    class="sm:col-span-2"
                    name="file"
                    accept=".docx"
                    :label="$t('service_reports:template.file')"
                    :help="$t('service_reports:template.file_help')"
                    :error="errors.file"
                />
                <SelectField
                    v-model="form.company_id"
                    name="company_id"
                    :label="$t('service_reports:document.customer')"
                    :errors="errors"
                    :options="[
                        {
                            value: '',
                            text: $t('service_reports:template.all_customers'),
                        },
                        ...companies,
                    ]"
                />
                <SelectField
                    v-model="form.locale"
                    name="locale"
                    :label="$t('service_reports:look.locale')"
                    :errors="errors"
                    :options="[
                        {
                            value: '',
                            text: $t('service_reports:template.all_languages'),
                        },
                        ...languages,
                    ]"
                />
            </div>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{ $t('service_reports:template.nearest') }}
            </p>
            <Button
                type="submit"
                :disabled="form.processing || !form.file"
                data-test="template-save"
                >{{ $t('service_reports:template.save') }}</Button
            >
        </form>

        <section class="space-y-3">
            <h2 class="text-lg font-medium">
                {{ $t('service_reports:template.placeholders') }}
            </h2>
            <p class="max-w-prose text-sm text-muted-foreground">
                {{ $t('service_reports:template.placeholders_help') }}
            </p>
            <div class="relative max-w-3xl overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-muted-foreground">
                        <tr>
                            <th scope="col" class="px-3 py-2 text-start">
                                {{ $t('service_reports:template.placeholder') }}
                            </th>
                            <th scope="col" class="px-3 py-2 text-start">
                                {{ $t('service_reports:template.meaning') }}
                            </th>
                            <th scope="col" class="px-3 py-2 text-start">
                                {{ $t('service_reports:template.needed') }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="p in placeholders"
                            :key="p.name"
                            class="border-t"
                        >
                            <td class="px-3 py-2 font-mono">
                                <bdi dir="ltr">{{ p.name }}</bdi>
                            </td>
                            <td class="px-3 py-2">{{ p.meaning }}</td>
                            <td class="px-3 py-2">
                                {{
                                    p.required
                                        ? $t('service_reports:template.yes')
                                        : $t('service_reports:template.no')
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
