<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import DeskController from '@/actions/Modules/ServiceDesk/Http/DeskController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { formatHours } from '@/lib/hours';
import { useShortcuts } from '@/lib/shortcuts';
import BookTime from '../components/BookTime.vue';
import ClockPart from '../components/ClockPart.vue';
import ContractHours from '../components/ContractHours.vue';
import CustomerPart from '../components/CustomerPart.vue';
import PlaceFields from '../components/PlaceFields.vue';
import type { PlaceProject } from '../components/PlaceFields.vue';
import QueueNav from '../components/QueueNav.vue';
import SortBox from '../components/SortBox.vue';
import type { QueuePlace, RequestDetails } from '../types';

const props = defineProps<{
    request: RequestDetails;
    /** Projects of the customer this person may use; only while the request waits for one. */
    projects: PlaceProject[] | null;
    /** The queue the person came from, with the way on through it. */
    queue: QueuePlace | null;
    /** Contacts of the customer, while the request belongs to none. */
    contacts: { id: string; name: string }[] | null;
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

const stay = { preserveScroll: true };
const refused = ref<string | undefined>();
const said = {
    ...stay,
    onError: (e: Record<string, string>) =>
        (refused.value = Object.values(e)[0]),
    onSuccess: () => (refused.value = undefined),
};

function take(): void {
    router.post(DeskController.take.url(props.request.id), {}, said);
}

function move(to: string): void {
    router.post(
        IssueController.move.url(props.request.task?.id ?? ''),
        { status: to },
        said,
    );
}

const contact = useForm({ contact_id: '' });
const note = useForm({ body: '' });

function keepNote(): void {
    note.post(IssueController.comment.url(props.request.task?.id ?? ''), {
        ...stay,
        onSuccess: () => note.reset(),
    });
}

useShortcuts({
    t: {
        text: 'servicedesk:keys.take',
        on: () => props.request.may.take,
        run: take,
    },
    m: {
        text: 'servicedesk:keys.note',
        on: () => props.request.may.note,
        run: () =>
            document.querySelector<HTMLElement>('textarea[name=note]')?.focus(),
    },
    o: {
        text: 'servicedesk:keys.task',
        on: () => props.request.task !== null,
        run: () =>
            router.visit(
                IssueController.show.url(props.request.task?.id ?? ''),
            ),
    },
});

const step = (e: RequestDetails['history'][number]): string => {
    const to = e.data.to;

    return t(`servicedesk:event.${e.kind}`, {
        who: String(e.data.who ?? t('servicedesk:unassigned')),
        status: String(e.data.status ?? ''),
        project: String(e.data.project ?? ''),
        receiver:
            typeof e.data.queue === 'string'
                ? t('servicedesk:auto.to_queue', { name: e.data.queue })
                : String(e.data.who ?? ''),
        for: String(e.data.for ?? ''),
        what: [
            e.data.kind,
            e.data.queue,
            typeof e.data.priority === 'string'
                ? t(`work:priority.${e.data.priority}`)
                : null,
        ]
            .filter((part) => typeof part === 'string')
            .join(', '),
        rule: String(e.data.rule ?? ''),
        score: Number(e.data.score ?? 0),
        way:
            typeof e.data.way === 'string'
                ? t(`servicedesk:auto.way.${e.data.way}`)
                : '',
        task: String(e.data.task ?? ''),
        to: typeof to === 'string' ? t(`servicedesk:portal.status.${to}`) : '',
        channel:
            typeof e.data.channel === 'string'
                ? t(`servicedesk:channel.${e.data.channel}`)
                : '',
        target:
            typeof e.data.target === 'string'
                ? t(`servicedesk:clock.${e.data.target}`)
                : '',
        used: formatHours(Number(e.data.used ?? 0)),
        of: formatHours(Number(e.data.of ?? 0)),
        from:
            typeof e.data.from === 'string'
                ? t(`servicedesk:clock.from.${e.data.from}`, {
                      number: String(e.data.contract ?? ''),
                  })
                : '',
    });
};
</script>

<template>
    <Head :title="`${request.number} ${request.subject}`" />

    <div class="max-w-4xl space-y-6 px-4 py-6">
        <QueueNav v-if="queue" :queue="queue" />
        <Heading :title="request.number" :description="request.company" />
        <p
            v-if="request.said_solved_at"
            class="rounded-lg bg-primary/10 p-4 text-sm"
            role="status"
            data-test="said-solved"
        >
            {{
                $t('servicedesk:said_solved', {
                    at: formatDateTime(request.said_solved_at),
                })
            }}
        </p>
        <p v-if="request.follows" class="text-sm" data-test="follows">
            {{ $t('servicedesk:follows') }}
            <Link
                v-if="request.follows.id"
                class="text-link underline-offset-4 hover:underline"
                :href="DeskController.show.url(request.follows.id)"
                ><bdi>{{ request.follows.number }}</bdi></Link
            >
            <bdi v-else>{{ request.follows.number }}</bdi>
        </p>
        <section
            v-if="request.ratings.length > 0"
            class="space-y-2 rounded-lg border p-4 text-sm"
            :aria-label="$t('servicedesk:rating.title')"
            data-test="ratings"
        >
            <h2 class="font-medium">{{ $t('servicedesk:rating.title') }}</h2>
            <div v-for="r in request.ratings" :key="r.closed_at">
                <p v-if="r.score">
                    {{
                        $t('servicedesk:rating.answered', {
                            score: r.score,
                            at: formatDateTime(r.answered_at!),
                        })
                    }}
                </p>
                <p v-else class="text-muted-foreground">
                    {{ $t(`servicedesk:rating.${r.state}`) }}
                </p>
                <p
                    v-if="r.comment"
                    class="break-words whitespace-pre-wrap"
                    dir="auto"
                >
                    {{ r.comment }}
                </p>
            </div>
            <p class="text-muted-foreground">
                {{ $t('servicedesk:rating.hint') }}
            </p>
        </section>
        <section
            v-if="request.task"
            class="space-y-3 text-sm"
            :aria-label="$t('servicedesk:field.task')"
        >
            <dl class="flex flex-wrap gap-x-6 gap-y-2">
                <div
                    v-for="[key, value] in [
                        [
                            'assignee',
                            request.task.assignee ??
                                $t('servicedesk:unassigned'),
                        ],
                        ['state', request.task.status],
                        ['priority', $t(`work:priority.${request.priority}`)],
                    ]"
                    :key="key"
                >
                    <dt class="text-muted-foreground">
                        {{ $t(`servicedesk:field.${key}`) }}
                    </dt>
                    <dd :data-test="`task-${key}`">
                        <bdi>{{ value }}</bdi>
                    </dd>
                </div>
            </dl>
            <p v-if="request.cover" data-test="cover">
                {{
                    $t('servicedesk:cover.now', {
                        deputy: request.cover.deputy,
                        until: formatDay(request.cover.until),
                    })
                }}
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-if="request.may.take"
                    size="sm"
                    data-test="take"
                    @click="take"
                    >{{ $t('servicedesk:take') }}</Button
                >
                <Button
                    v-for="s in request.steps"
                    :key="s.to"
                    size="sm"
                    variant="outline"
                    data-test="step"
                    @click="move(s.to)"
                    ><bdi>{{ s.name }}</bdi></Button
                >
                <Link
                    class="text-link underline-offset-4 hover:underline"
                    :href="IssueController.show.url(request.task.id)"
                    data-test="to-task"
                    >{{
                        $t('servicedesk:open_task', { task: request.task.key })
                    }}</Link
                >
            </div>
            <InputError :message="refused" />
        </section>
        <SortBox
            :id="request.id"
            :sorting="request.sorting"
            :may="request.may.sort"
        />
        <ClockPart v-if="request.clocks" :clocks="request.clocks" />
        <ContractHours v-if="request.hours" :hours="request.hours" />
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

        <form
            v-if="contacts && contacts.length > 0"
            class="space-y-3 rounded-lg border p-4"
            data-test="contact-form"
            @submit.prevent="
                contact.put(DeskController.contact.url(request.id), stay)
            "
        >
            <p class="text-sm">{{ $t('servicedesk:contact.hint') }}</p>
            <SelectField
                v-model="contact.contact_id"
                name="contact_id"
                required
                :label="$t('servicedesk:enter.contact')"
                :errors="contact.errors"
                :options="[
                    { value: '', text: t('servicedesk:portal.choose') },
                    ...contacts.map((c) => ({ value: c.id, text: c.name })),
                ]"
            />
            <Button
                type="submit"
                size="sm"
                :disabled="contact.processing || contact.contact_id === ''"
                >{{ $t('servicedesk:contact.add') }}</Button
            >
        </form>

        <BookTime
            v-if="request.time.book || request.time.minutes > 0"
            :id="request.id"
            :time="request.time"
            :projects="projects"
            :only-requester="request.only_requester"
        />

        <form
            v-if="request.may.note"
            class="space-y-2"
            data-test="note-form"
            @submit.prevent="keepNote"
        >
            <TextareaField
                v-model="note.body"
                name="note"
                :rows="2"
                :maxlength="10000"
                :label="$t('servicedesk:note.label')"
                :errors="{ note: note.errors.body }"
            />
            <p class="text-sm text-muted-foreground">
                {{ $t('servicedesk:note.hint') }}
            </p>
            <Button
                type="submit"
                size="sm"
                variant="outline"
                :disabled="note.processing || note.body.trim() === ''"
                >{{ $t('servicedesk:note.save') }}</Button
            >
        </form>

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
