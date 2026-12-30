<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Inbox } from '@lucide/vue';
import { computed, ref } from 'vue';
import CompanyController from '@/actions/Modules/Crm/Http/CompanyController';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import SettingsController from '@/actions/Modules/ServiceDesk/Http/SettingsController';
import EmptyState from '@/components/EmptyState.vue';
import Heading from '@/components/Heading.vue';
import SavedViews from '@/components/SavedViews.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/i18n/strings';
import type { SavedViewsBar } from '@/types/savedViews';
import DeskStart from '../components/DeskStart.vue';
import DeskTabs from '../components/DeskTabs.vue';
import QueueBar from '../components/QueueBar.vue';
import QueueDialog from '../components/QueueDialog.vue';
import RequestFilters from '../components/RequestFilters.vue';
import RequestTable from '../components/RequestTable.vue';
import type { Choices, Queue, RequestRow, Start } from '../types';

const props = defineProps<{
    /** Nothing new can be sent (S-1998). */
    closed: boolean;
    queues: Queue[];
    /** The one that is open; null for a list by filters. */
    queue: string | null;
    filters: Record<string, string>;
    saved: SavedViewsBar;
    requests: {
        rows: RequestRow[];
        page: number;
        pages: number;
        total: number;
    };
    /** Nobody has asked anything yet. */
    first: boolean;
    /** Back from an absence: what the deputy still has. */
    handedOver: { count: number; names: string[] } | null;
    choices: Choices;
    /** The first steps, for who may set up the service desk. */
    start: Start | null;
    may: {
        settings: boolean;
        types: boolean;
        targets: boolean;
        queues: boolean;
        take: boolean;
    };
}>();

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('servicedesk:module_name'),
                href: DeskController.index(),
            },
        ],
    }),
});

const current = computed(() => props.queues.find((q) => q.key === props.queue));
/** What is shown, as the address says it. */
const address = computed<Record<string, string>>(() =>
    props.queue === null ? props.filters : { queue: props.queue },
);
const to = (page: number) =>
    DeskController.index.url({ query: { ...address.value, page } });

const dialog = ref(false);
const editing = ref<Queue | null>(null);

// Back from an absence: all of them again, or they stay with the deputy (S-1914).
function settle(take: boolean): void {
    router.post(
        DeskController.settle.url(),
        { take },
        { preserveScroll: true },
    );
}

function edit(queue: Queue | null): void {
    editing.value = queue;
    dialog.value = true;
}
</script>

<template>
    <Head :title="$t('servicedesk:module_name')" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <Heading
                :title="$t('servicedesk:module_name')"
                about="request"
                :description="$t('servicedesk:description')"
            />
            <Button v-if="may.take" as-child
                ><Link
                    :href="DeskController.create.url()"
                    data-test="new-request"
                    >{{ $t('servicedesk:enter.title') }}</Link
                ></Button
            >
        </div>
        <p v-if="closed" class="max-w-3xl text-sm" data-test="closed">
            {{ $t('servicedesk:closed') }}
        </p>
        <DeskTabs
            current="requests"
            requests
            :kinds="may.types"
            :targets="may.targets"
            :settings="may.settings"
        />
        <section
            v-if="handedOver"
            class="flex flex-wrap items-center gap-2 rounded-input border px-3 py-2 text-sm"
            :aria-label="$t('servicedesk:cover.back')"
            data-test="handed-over"
        >
            <p class="grow">
                {{
                    $t('servicedesk:cover.offer', {
                        count: handedOver.count,
                        names: handedOver.names.join(', '),
                    })
                }}
            </p>
            <Button size="sm" data-test="take-back" @click="settle(true)">{{
                $t('servicedesk:cover.take')
            }}</Button>
            <Button size="sm" variant="outline" @click="settle(false)">{{
                $t('servicedesk:cover.leave')
            }}</Button>
        </section>
        <!-- Until every step is done or skipped; afterwards it stands on the page of the settings. -->
        <DeskStart
            v-if="
                start &&
                (start.sample === 'there' ||
                    start.steps.some((s) => !s.done && !s.skipped))
            "
            :start="start"
        />
        <QueueBar :queues="queues" :current="queue">
            <template v-if="may.queues">
                <Button
                    v-if="current?.own"
                    size="sm"
                    variant="ghost"
                    data-test="edit-queue"
                    @click="edit(current)"
                    >{{ $t('servicedesk:queues.edit') }}</Button
                >
                <Button
                    size="sm"
                    variant="ghost"
                    data-test="add-queue"
                    @click="edit(null)"
                    >{{ $t('servicedesk:queues.add') }}</Button
                >
            </template>
        </QueueBar>

        <template v-if="!first">
            <SavedViews :saved="saved" :address="filters" />
            <RequestFilters
                :filters="filters"
                :choices="choices"
                :shown="address"
            />
        </template>

        <EmptyState
            v-if="first"
            :icon="Inbox"
            :title="$t('servicedesk:empty.first')"
            :description="`${$t('core:what.request.is')} ${$t('servicedesk:empty.first_hint')}`"
            data-test="first-day"
        >
            <div v-if="may.settings" class="flex flex-wrap gap-2">
                <Button as-child variant="outline"
                    ><Link :href="SettingsController.edit.url()">{{
                        $t('servicedesk:settings.title')
                    }}</Link></Button
                >
                <Button as-child variant="outline"
                    ><Link :href="CompanyController.index.url()">{{
                        $t('servicedesk:empty.customers')
                    }}</Link></Button
                >
            </div>
        </EmptyState>
        <EmptyState
            v-else-if="requests.rows.length === 0"
            :icon="Inbox"
            :title="
                $t(
                    queue === null
                        ? 'servicedesk:find.nothing'
                        : 'servicedesk:empty.queue',
                )
            "
        >
            <Button v-if="queue === null" as-child variant="outline"
                ><Link
                    :href="DeskController.index.url()"
                    data-test="nothing-clear"
                    >{{ $t('core:list.clear') }}</Link
                ></Button
            >
        </EmptyState>
        <section v-else class="space-y-3">
            <RequestTable
                :rows="requests.rows"
                :caption="current?.name ?? $t('servicedesk:find.found')"
                :address="address"
                :take="may.take"
            />
            <nav
                v-if="requests.pages > 1"
                class="flex items-center gap-2 text-sm"
                :aria-label="$t('servicedesk:portal.pages')"
            >
                <Button
                    v-if="requests.page > 1"
                    as-child
                    size="sm"
                    variant="outline"
                    ><Link :href="to(requests.page - 1)">{{
                        $t('servicedesk:portal.back')
                    }}</Link></Button
                >
                <span>{{ requests.page }} / {{ requests.pages }}</span>
                <Button
                    v-if="requests.page < requests.pages"
                    as-child
                    size="sm"
                    variant="outline"
                    ><Link :href="to(requests.page + 1)">{{
                        $t('servicedesk:portal.next')
                    }}</Link></Button
                >
            </nav>
        </section>
    </div>

    <QueueDialog
        v-if="may.queues"
        v-model:open="dialog"
        :queue="editing"
        :choices="choices"
    />
</template>
