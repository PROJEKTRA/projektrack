<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import CustomerPart from '../components/CustomerPart.vue';
import PlaceFields from '../components/PlaceFields.vue';
import type { PlaceProject } from '../components/PlaceFields.vue';
import type { RequestDetails } from '../types';

const props = defineProps<{
    request: RequestDetails;
    /** Projects of the customer this person may use; only while the request waits for one. */
    projects: PlaceProject[] | null;
}>();

defineOptions({
    layout: (page: { request: RequestDetails }) => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
            {
                title: page.request.number,
                href: DeskController.show(page.request.id),
            },
        ],
    }),
});

const form = useForm({ project_id: '', work_package_id: '', remember: false });

function place(): void {
    form.transform((data) => ({
        ...data,
        work_package_id: data.work_package_id || null,
    })).post(DeskController.place.url(props.request.id));
}

const step = (e: RequestDetails['history'][number]): string => {
    const to = e.data.to;

    return t(`servicedesk:event.${e.kind}`, {
        who: String(e.data.who ?? t('servicedesk:unassigned')),
        status: String(e.data.status ?? ''),
        project: String(e.data.project ?? ''),
        task: String(e.data.task ?? ''),
        to: typeof to === 'string' ? t(`servicedesk:portal.status.${to}`) : '',
        channel:
            typeof e.data.channel === 'string'
                ? t(`servicedesk:channel.${e.data.channel}`)
                : '',
    });
};
</script>

<template>
    <Head :title="`${request.number} ${request.subject}`" />

    <div class="max-w-4xl space-y-6 px-4 py-6">
        <Heading :title="request.number" :description="request.company" />
        <p v-if="request.task" class="text-sm">
            <Link
                class="text-link underline-offset-4 hover:underline"
                :href="IssueController.show.url(request.task.id)"
                data-test="to-task"
                >{{
                    $t('servicedesk:open_task', { task: request.task.key })
                }}</Link
            >
        </p>
        <form
            v-if="projects"
            class="space-y-4 rounded-lg border p-4"
            data-test="place"
            @submit.prevent="place"
        >
            <h2 class="font-medium">{{ $t('servicedesk:place') }}</h2>
            <p v-if="projects.length === 0" class="text-sm">
                {{ $t('servicedesk:place_none') }}
            </p>
            <template v-else>
                <div class="grid gap-4 sm:grid-cols-2">
                    <PlaceFields
                        v-model:project="form.project_id"
                        v-model:package="form.work_package_id"
                        :projects="projects"
                        :errors="form.errors"
                        :none="$t('servicedesk:choose')"
                    />
                </div>
                <label class="flex items-center gap-2 text-sm"
                    ><input
                        v-model="form.remember"
                        type="checkbox"
                        name="remember"
                    />{{ $t('servicedesk:place_remember') }}</label
                >
                <Button
                    type="submit"
                    :disabled="form.processing || form.project_id === ''"
                    >{{ $t('servicedesk:place') }}</Button
                >
            </template>
        </form>

        <CustomerPart :request="request" here />

        <section class="space-y-3">
            <h2 class="font-medium">{{ $t('servicedesk:history') }}</h2>
            <ol class="space-y-2 text-sm" data-test="history">
                <li v-for="e in request.history" :key="e.id">
                    <bdi class="text-muted-foreground">{{
                        formatDateTime(e.at)
                    }}</bdi>
                    · {{ step(e) }}
                    <template v-if="e.by">
                        (<bdi>{{ e.by }}</bdi
                        >)</template
                    >
                </li>
            </ol>
        </section>
    </div>
</template>
