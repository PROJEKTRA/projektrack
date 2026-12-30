<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowRight } from '@lucide/vue';
import { computed, defineAsyncComponent, ref } from 'vue';
import type { Component } from 'vue';
import { toast } from 'vue-sonner';
import RuleController from '@/actions/Modules/Automation/Http/RuleController';
import BoardController from '@/actions/Modules/Work/Http/BoardController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDateTime, formatDay, formatNumber } from '@/i18n/formats';
import { formatDecimal, showDecimal } from '@/lib/decimal';
import { t } from '@/i18n/strings';
import { choiceName } from '../people';
import { formatHours, parseHours } from '@/lib/hours';
import { useShortcuts } from '@/lib/shortcuts';
import InlineCell from '../components/InlineCell.vue';
import ShortcutHelp from '../components/ShortcutHelp.vue';
import TaskDialog from '../components/TaskDialog.vue';
import TaskTable from '../components/TaskTable.vue';
import TaskTimer from '../components/TaskTimer.vue';
import TextArea from '../components/TextArea.vue';
import type { Details, Named, Options } from '../types';

const props = defineProps<{
    issue: Details;
    options: Options;
    /** Automation rules this person may start on the task. */
    rules: Named[];
    /** It waits for an approval; the way there only for who is part of it (S-1909). */
    approval?: { url: string | null } | null;
    /** What the service desk adds for the request of a customer (S-1896). */
    panel?: Record<string, unknown> | null;
}>();

// Part of the Business Edition, so the file may be missing.
const [loadPart] = Object.values(
    import.meta.glob<{ default: Component }>(
        '../../../../../ee/modules/ServiceDesk/resources/js/components/CustomerPart.vue',
    ),
);
const CustomerPart = loadPart ? defineAsyncComponent(loadPart) : null;

defineOptions({
    layout: (page: { issue: Details }) => ({
        breadcrumbs: [
            { title: t('work:title'), href: IssueController.index() },
            {
                title: page.issue.project,
                href: BoardController.board(page.issue.project_id),
            },
            {
                title: page.issue.key,
                href: IssueController.show(page.issue.id),
            },
        ],
    }),
});

const me = computed(() => usePage().props.auth.user);
const editing = ref(false);
const adding = ref(false);
const stay = { preserveScroll: true };

useShortcuts({
    e: {
        text: 'work:keys.e',
        on: () => props.issue.may.edit,
        run: () => (editing.value = true),
    },
    m: {
        text: 'work:keys.m',
        on: () => props.issue.may.comment,
        run: () =>
            document.querySelector<HTMLElement>('textarea[name=body]')?.focus(),
    },
});

function rename(title: string): void {
    router.patch(
        IssueController.update.url(props.issue.id),
        { title, version: props.issue.version },
        {
            ...stay,
            onError: (e) => void toast.error(Object.values(e)[0] ?? ''),
        },
    );
}

// The way on that asks for a comment first.
const way = ref<Details['transitions'][number] | null>(null);
const step = useForm({ transition: '', comment: '' });

function go(chosen: Details['transitions'][number]): void {
    step.transition = chosen.key;
    step.comment = '';
    step.clearErrors();

    if (chosen.comment) {
        way.value = chosen;
    } else {
        send();
    }
}

function send(): void {
    const asks = props.issue.transitions.some(
        (w) => w.key === step.transition && w.approval,
    );
    step.post(
        (asks ? IssueController.ask : IssueController.move).url(props.issue.id),
        { ...stay, onSuccess: () => (way.value = null) },
    );
}

function assign(id: string | null): void {
    router.patch(
        IssueController.update.url(props.issue.id),
        { assignee_id: id },
        stay,
    );
}

const comment = useForm({ body: '' });
const changed = ref<string | null>(null);
const edit = useForm({ body: '' });

function say(): void {
    comment.post(IssueController.comment.url(props.issue.id), {
        ...stay,
        onSuccess: () => comment.reset(),
    });
}

function rewrite(id: string): void {
    edit.put(IssueController.editComment.url([props.issue.id, id]), {
        ...stay,
        onSuccess: () => (changed.value = null),
    });
}

const point = useForm({ text: '' });
const ticked = computed(
    () => props.issue.checklist.filter((c) => c.done).length,
);

function addPoint(): void {
    if (point.processing || point.text.trim() === '') {
        return;
    }

    point.post(IssueController.addCheck.url(props.issue.id), {
        ...stay,
        onSuccess: () => point.reset(),
    });
}

function tick(id: string, event: Event): void {
    router.patch(
        IssueController.updateCheck.url([props.issue.id, id]),
        { done: (event.target as HTMLInputElement).checked },
        stay,
    );
}

function drop(id: string): void {
    router.delete(IssueController.removeCheck.url([props.issue.id, id]), stay);
}

const link = useForm({ kind: 'relates', other: '' });

function connect(): void {
    link.post(IssueController.link.url(props.issue.id), {
        ...stay,
        onSuccess: () => link.reset('other'),
    });
}

const work = useForm({
    date: props.issue.time.today,
    hours: '',
    note: '',
    job_role_id: '',
});
// The usual job role until another is chosen; none where there is nothing to choose.
const role = computed({
    get: () =>
        (
            props.issue.time.roles.find((r) => r.id === work.job_role_id) ??
            props.issue.time.roles[0]
        )?.id ?? '',
    set: (id: string) => (work.job_role_id = id),
});

function book(): void {
    const minutes = parseHours(work.hours);

    if (!minutes) {
        work.setError('hours', t('work:errors.estimate'));

        return;
    }

    work.transform((data) => ({
        ...data,
        minutes,
        job_role_id: role.value || null,
    })).post(IssueController.book.url(props.issue.id), {
        ...stay,
        onSuccess: () => work.reset('hours', 'note'),
    });
}

// Whatever the timesheet refuses, for example a closed month or a day off.
const refused = computed(() => {
    const e = work.errors as Record<string, string | undefined>;

    return (
        e.minutes ??
        e.work_package_id ??
        e.description ??
        // The list that would show it is gone with the second job role.
        (props.issue.time.roles.length === 0 ? e.job_role_id : undefined)
    );
});

const upload = useForm<{ file: File | null }>({ file: null });

function attach(event: Event): void {
    const input = event.target as HTMLInputElement;
    upload.file = input.files?.[0] ?? null;

    if (upload.file) {
        upload.post(IssueController.attach.url(props.issue.id), {
            ...stay,
            onFinish: () => (input.value = ''),
        });
    }
}

/** Removing asks first. */
function remove(url: string): void {
    if (window.confirm(t('work:confirm_delete'))) {
        router.delete(url, stay);
    }
}

function emptyEvent(id: string): void {
    if (window.confirm(t('work:history_empty_confirm'))) {
        router.delete(
            IssueController.emptyEvent.url([props.issue.id, id]),
            stay,
        );
    }
}

const facts = computed(() => {
    const i = props.issue;

    return [
        ['reporter', i.reporter.name],
        ['priority', t(`work:priority.${i.priority}`)],
        ['sprint', i.sprint?.name],
        ['release', i.release?.name],
        ['work_package', i.work_package?.name],
        [
            'estimate',
            i.estimate_minutes === null
                ? null
                : formatHours(i.estimate_minutes),
        ],
        ['size', i.size],
        ['points', i.points ? formatDecimal(String(i.points)) : null],
        ['start_date', i.start_date ? formatDay(i.start_date) : null],
        ['due_date', i.due_date ? formatDay(i.due_date) : null],
        ['created_at', formatDateTime(i.created_at)],
        ['resolved_at', i.resolved_at ? formatDateTime(i.resolved_at) : null],
    ].filter((f): f is [string, string] => Boolean(f[1]));
});

/** Values of the history are ids turned into names by the server; dates and choices read better here. */
function value(field: string, text: string | null): string {
    if (text === null || text === '') {
        return t('work:none');
    }

    if (field === 'priority') {
        return t(`work:priority.${text}`);
    }

    // The kind of an own field.
    if (field === 'number') {
        return showDecimal(text);
    }

    if (field === 'estimate_minutes') {
        return formatHours(Number(text));
    }

    return /^\d{4}-\d{2}-\d{2}$/.test(text) ? formatDay(text) : text;
}
</script>

<template>
    <Head :title="`${issue.key} ${issue.title}`" />

    <div class="space-y-6 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 space-y-1">
                <p class="flex flex-wrap gap-2 text-sm text-muted-foreground">
                    <bdi>{{ issue.key }}</bdi>
                    <bdi>{{ issue.type }}</bdi>
                    <Link
                        v-if="issue.parent"
                        class="text-link underline-offset-4 hover:underline"
                        :href="IssueController.show.url(issue.parent.id)"
                        ><bdi
                            >{{ issue.parent.key }}
                            {{ issue.parent.title }}</bdi
                        ></Link
                    >
                </p>
                <h1 class="text-2xl font-semibold break-words">
                    <InlineCell
                        v-if="issue.may.edit"
                        kind="text"
                        :label="$t('work:field.title')"
                        :text="issue.title"
                        :value="issue.title"
                        @save="rename"
                    />
                    <bdi v-else>{{ issue.title }}</bdi>
                </h1>
                <p class="flex flex-wrap gap-1">
                    <Badge v-if="approval" data-test="waiting-approval">
                        <Link v-if="approval.url" :href="approval.url">{{
                            $t('work:waiting_approval')
                        }}</Link>
                        <template v-else>{{
                            $t('work:waiting_approval')
                        }}</template>
                    </Badge>
                    <Badge
                        v-for="l in issue.labels"
                        :key="l"
                        variant="secondary"
                        ><bdi>{{ l }}</bdi></Badge
                    >
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <ShortcutHelp />
                <Button
                    v-for="r in rules"
                    :key="r.id"
                    variant="outline"
                    data-test="start-rule"
                    @click="
                        router.post(
                            RuleController.start.url(r.id),
                            { item: issue.id },
                            stay,
                        )
                    "
                    ><bdi>{{ r.name }}</bdi></Button
                >
                <Button
                    variant="outline"
                    :aria-pressed="issue.watching"
                    @click="
                        router.put(
                            IssueController.watch.url(issue.id),
                            { watching: !issue.watching },
                            stay,
                        )
                    "
                    >{{
                        issue.watching ? $t('work:unwatch') : $t('work:watch')
                    }}</Button
                >
                <Button
                    v-if="issue.may.edit"
                    data-test="edit-task"
                    @click="editing = true"
                    >{{ $t('work:edit_short') }}</Button
                >
                <Button
                    v-if="issue.may.delete"
                    variant="destructive"
                    data-test="delete-task"
                    @click="
                        router.delete(
                            IssueController.destroy.url(issue.id),
                            stay,
                        )
                    "
                    >{{ $t('work:delete') }}</Button
                >
            </div>
        </div>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <!-- First in the page: on a tablet the status must not wait below the comments. -->
            <aside
                class="grid content-start gap-6 sm:grid-cols-2 lg:col-start-2 lg:row-start-1 lg:grid-cols-1"
            >
                <section class="space-y-3 rounded-lg border p-4">
                    <h2 class="text-sm text-muted-foreground">
                        {{ $t('work:field.status') }}
                    </h2>
                    <p class="text-lg font-medium" data-test="status">
                        <bdi>{{ issue.status_name }}</bdi>
                    </p>
                    <div
                        v-for="w in issue.transitions"
                        :key="w.key"
                        class="space-y-1"
                    >
                        <Button
                            class="w-full"
                            variant="outline"
                            :disabled="
                                w.missing.length > 0 ||
                                step.processing ||
                                w.approval === 'off' ||
                                (w.approval !== null && !!approval)
                            "
                            :data-test="`go-${w.key}`"
                            @click="go(w)"
                            ><bdi>{{
                                w.approval
                                    ? $t('work:ask_approval', { name: w.name })
                                    : w.name
                            }}</bdi></Button
                        >
                        <p
                            v-if="w.approval"
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                $t(
                                    w.approval === 'off'
                                        ? 'work:errors.approval_off'
                                        : 'work:ask_approval_hint',
                                )
                            }}
                        </p>
                        <p
                            v-if="w.missing.length > 0"
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                $t('work:errors.missing', {
                                    what: w.missing
                                        .map((m) =>
                                            m.startsWith('field:')
                                                ? (issue.fields.find(
                                                      (f) =>
                                                          f.id === m.slice(6),
                                                  )?.name ?? '')
                                                : $t(`work:need.${m}`),
                                        )
                                        .join(', '),
                                })
                            }}
                        </p>
                    </div>
                    <InputError v-if="!way" :message="step.errors.transition" />
                </section>
                <section class="space-y-2 rounded-lg border p-4 text-sm">
                    <SelectField
                        v-if="issue.may.assign"
                        :model-value="issue.assignee?.id ?? ''"
                        name="assignee"
                        :label="$t('work:field.assignee')"
                        :errors="{}"
                        :options="[
                            { value: '', text: $t('work:none') },
                            ...(issue.assignee &&
                            !options.people.some(
                                (p) => p.id === issue.assignee?.id,
                            )
                                ? [
                                      {
                                          value: issue.assignee.id,
                                          text: issue.assignee.name,
                                      },
                                  ]
                                : []),
                            ...options.people.map((p) => ({
                                value: p.id,
                                text: choiceName(p),
                            })),
                        ]"
                        @update:model-value="assign($event || null)"
                    />
                    <template v-else>
                        <p class="text-muted-foreground">
                            {{ $t('work:field.assignee') }}
                        </p>
                        <p>
                            <bdi>{{
                                issue.assignee?.name ?? $t('work:none')
                            }}</bdi>
                        </p>
                        <Button
                            v-if="issue.may.transition && !issue.assignee"
                            size="sm"
                            variant="outline"
                            data-test="take"
                            @click="assign(String(me.id))"
                            >{{ $t('work:take') }}</Button
                        >
                        <Button
                            v-if="
                                issue.may.transition &&
                                issue.assignee?.id === String(me.id)
                            "
                            size="sm"
                            variant="outline"
                            @click="assign(null)"
                            >{{ $t('work:give_back') }}</Button
                        >
                    </template>
                    <dl class="space-y-2 pt-2">
                        <div v-for="[key, text] in facts" :key="key">
                            <dt class="text-muted-foreground">
                                {{ $t(`work:field.${key}`) }}
                            </dt>
                            <dd>
                                <bdi>{{ text }}</bdi>
                            </dd>
                        </div>
                        <div v-if="issue.initiative">
                            <dt class="text-muted-foreground">
                                {{ $t('work:field.initiative') }}
                            </dt>
                            <dd>
                                <Link
                                    :href="issue.initiative.href"
                                    class="underline underline-offset-4"
                                    ><bdi>{{
                                        issue.initiative.name
                                    }}</bdi></Link
                                >
                            </dd>
                        </div>
                        <div v-if="issue.idea">
                            <dt class="text-muted-foreground">
                                {{ $t('work:field.idea') }}
                            </dt>
                            <dd>
                                <Link
                                    :href="issue.idea.href"
                                    class="underline underline-offset-4"
                                    ><bdi>{{ issue.idea.name }}</bdi></Link
                                >
                                <span class="block text-muted-foreground"
                                    >{{
                                        $t('work:idea_votes', {
                                            n: issue.idea.votes,
                                        })
                                    }}<template v-if="issue.idea.customers"
                                        >,
                                        {{
                                            $t('work:idea_customers', {
                                                n: issue.idea.customers,
                                            })
                                        }}</template
                                    ></span
                                >
                            </dd>
                        </div>
                        <div
                            v-for="f in issue.fields.filter(
                                (x) => x.text !== '',
                            )"
                            :key="f.id"
                        >
                            <dt class="text-muted-foreground">
                                <bdi>{{ f.name }}</bdi>
                            </dt>
                            <dd>
                                <bdi>{{ value(f.kind, f.text) }}</bdi>
                            </dd>
                        </div>
                        <div v-if="issue.watchers.length > 0">
                            <dt class="text-muted-foreground">
                                {{ $t('work:watchers') }}
                            </dt>
                            <dd>
                                <bdi>{{ issue.watchers.join(', ') }}</bdi>
                            </dd>
                        </div>
                    </dl>
                </section>
            </aside>

            <div
                class="min-w-0 space-y-8 self-start rounded-card border bg-card p-6 lg:col-start-1 lg:row-start-1"
            >
                <CustomerPart v-if="panel && CustomerPart" v-bind="panel" />

                <section v-if="issue.description">
                    <h2 class="sr-only">{{ $t('work:field.description') }}</h2>
                    <p class="break-words whitespace-pre-wrap" dir="auto">
                        {{ issue.description }}
                    </p>
                </section>

                <section
                    v-if="issue.may.edit || issue.checklist.length > 0"
                    class="space-y-2"
                    data-test="checklist"
                >
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="font-medium">
                            {{ $t('work:check.title') }}
                        </h2>
                        <p
                            v-if="issue.checklist.length > 0"
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                $t('work:check.progress', {
                                    done: ticked,
                                    total: issue.checklist.length,
                                })
                            }}
                        </p>
                    </div>
                    <ul v-if="issue.checklist.length > 0" class="space-y-1">
                        <li
                            v-for="c in issue.checklist"
                            :key="c.id"
                            class="flex items-start gap-2 text-sm"
                        >
                            <label
                                class="flex min-w-0 flex-1 items-start gap-2"
                            >
                                <input
                                    type="checkbox"
                                    class="mt-0.5 size-4 shrink-0 accent-primary"
                                    :checked="c.done"
                                    :disabled="!issue.may.edit"
                                    @change="tick(c.id, $event)"
                                /><bdi
                                    class="break-words"
                                    :class="
                                        c.done
                                            ? 'text-muted-foreground line-through'
                                            : ''
                                    "
                                    >{{ c.text }}</bdi
                                >
                            </label>
                            <Button
                                v-if="issue.may.edit"
                                size="sm"
                                variant="ghost"
                                :aria-label="
                                    $t('work:check.remove', { text: c.text })
                                "
                                @click="drop(c.id)"
                                >{{ $t('work:remove') }}</Button
                            >
                        </li>
                    </ul>
                    <form
                        v-if="issue.may.edit"
                        class="flex flex-wrap items-end gap-2"
                        @submit.prevent="addPoint"
                    >
                        <TextField
                            v-model="point.text"
                            class="min-w-0 flex-1"
                            name="text"
                            :label="$t('work:check.new')"
                            :errors="point.errors"
                            :maxlength="200"
                            autocomplete="off"
                        />
                        <Button
                            type="submit"
                            variant="outline"
                            :disabled="point.processing"
                            data-test="add-check"
                            >{{ $t('work:check.add') }}</Button
                        >
                    </form>
                </section>
                <section
                    v-if="
                        issue.children.length > 0 ||
                        (issue.may.create && issue.level > -1)
                    "
                    class="space-y-3"
                >
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="font-medium">{{ $t('work:children') }}</h2>
                        <Button
                            v-if="issue.may.create && issue.level > -1"
                            size="sm"
                            variant="outline"
                            @click="adding = true"
                            >{{ $t('work:add_child') }}</Button
                        >
                    </div>
                    <TaskTable
                        v-if="issue.children.length > 0"
                        :rows="issue.children"
                    />
                </section>

                <section
                    v-if="issue.links.length > 0 || issue.may.edit"
                    class="space-y-3"
                >
                    <h2 class="font-medium">{{ $t('work:links') }}</h2>
                    <ul class="space-y-1 text-sm">
                        <li
                            v-for="l in issue.links"
                            :key="l.id"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <span class="text-muted-foreground">{{
                                $t(`work:link.${l.kind}`)
                            }}</span>
                            <Link
                                class="text-link underline-offset-4 hover:underline"
                                :href="IssueController.show.url(l.issue.id)"
                                ><bdi
                                    >{{ l.issue.key }} {{ l.issue.title }}</bdi
                                ></Link
                            >
                            <Badge variant="outline"
                                ><bdi>{{ l.issue.status_name }}</bdi></Badge
                            >
                            <Button
                                v-if="issue.may.edit"
                                size="sm"
                                variant="ghost"
                                @click="
                                    router.delete(
                                        IssueController.unlink.url([
                                            issue.id,
                                            l.id,
                                        ]),
                                        stay,
                                    )
                                "
                                >{{ $t('work:remove') }}</Button
                            >
                        </li>
                    </ul>
                    <form
                        v-if="issue.may.edit"
                        class="flex flex-wrap items-end gap-2"
                        @submit.prevent="connect"
                    >
                        <SelectField
                            v-model="link.kind"
                            name="kind"
                            :label="$t('work:link.title')"
                            :errors="link.errors"
                            :options="
                                [
                                    'relates',
                                    'blocks',
                                    'blocked_by',
                                    'duplicates',
                                    'duplicated_by',
                                ].map((k) => ({
                                    value: k,
                                    text: $t(`work:link.${k}`),
                                }))
                            "
                        />
                        <TextField
                            v-model="link.other"
                            name="other"
                            :label="$t('work:link.other')"
                            :errors="link.errors"
                            :maxlength="40"
                            required
                        />
                        <Button
                            type="submit"
                            variant="outline"
                            :disabled="link.processing"
                            >{{ $t('work:link.add') }}</Button
                        >
                    </form>
                </section>

                <section
                    v-if="issue.files.length > 0 || issue.may.comment"
                    class="space-y-3"
                >
                    <h2 class="font-medium">{{ $t('work:files') }}</h2>
                    <ul class="space-y-1 text-sm">
                        <li
                            v-for="f in issue.files"
                            :key="f.id"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <a
                                class="text-link underline-offset-4 hover:underline"
                                :href="
                                    IssueController.file.url([issue.id, f.id])
                                "
                                ><bdi>{{ f.name }}</bdi></a
                            >
                            <span class="text-muted-foreground"
                                ><bdi>{{
                                    $t('work:file_size', {
                                        kb: formatNumber(
                                            Math.ceil(f.bytes / 1024),
                                        ),
                                    })
                                }}</bdi
                                >, <bdi>{{ f.by }}</bdi></span
                            >
                            <Button
                                v-if="f.own || issue.may.edit"
                                size="sm"
                                variant="ghost"
                                @click="
                                    remove(
                                        IssueController.detach.url([
                                            issue.id,
                                            f.id,
                                        ]),
                                    )
                                "
                                >{{ $t('work:remove') }}</Button
                            >
                        </li>
                    </ul>
                    <!-- The browser's own file field speaks its own language: a labelled button does the choosing. -->
                    <Button
                        v-if="issue.may.comment"
                        as-child
                        size="sm"
                        variant="outline"
                    >
                        <label
                            class="cursor-pointer focus-within:ring-2 focus-within:ring-ring"
                            >{{ $t('work:attach')
                            }}<input
                                type="file"
                                class="sr-only"
                                :disabled="upload.processing"
                                data-test="attach"
                                @change="attach"
                        /></label>
                    </Button>
                    <InputError :message="upload.errors.file" />
                </section>

                <section
                    v-if="issue.time.minutes > 0 || issue.time.book"
                    class="@container space-y-3"
                >
                    <h2 class="font-medium">{{ $t('work:time.title') }}</h2>
                    <p class="text-sm" data-test="booked">
                        {{
                            issue.estimate_minutes === null
                                ? $t('work:time.sum', {
                                      time: formatHours(issue.time.minutes),
                                  })
                                : $t('work:time.sum_of', {
                                      time: formatHours(issue.time.minutes),
                                      estimate: formatHours(
                                          issue.estimate_minutes,
                                      ),
                                  })
                        }}
                    </p>
                    <ul class="space-y-1 text-sm">
                        <li
                            v-for="r in issue.time.rows"
                            :key="r.id"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <bdi class="text-muted-foreground">{{
                                formatDay(r.day)
                            }}</bdi>
                            <bdi class="tabular-nums">{{
                                formatHours(r.minutes)
                            }}</bdi>
                            <bdi>{{ r.person }}</bdi>
                            <bdi v-if="r.note" class="text-muted-foreground">{{
                                r.note
                            }}</bdi>
                            <Button
                                v-if="r.own"
                                size="sm"
                                variant="ghost"
                                @click="
                                    router.delete(
                                        IssueController.removeTime.url([
                                            issue.id,
                                            r.id,
                                        ]),
                                        {
                                            ...stay,
                                            onError: (e) =>
                                                toast.error(
                                                    Object.values(e)[0] ?? '',
                                                ),
                                        },
                                    )
                                "
                                >{{ $t('work:remove') }}</Button
                            >
                        </li>
                    </ul>
                    <TaskTimer
                        v-if="issue.time.book"
                        :issue="issue"
                        :role="role"
                    />
                    <form
                        v-if="issue.time.book"
                        class="grid grid-cols-2 items-end gap-2 @xl:grid-cols-[10rem_7rem_1fr_auto]"
                        @submit.prevent="book"
                    >
                        <SelectField
                            v-if="issue.time.roles.length > 0"
                            v-model="role"
                            class="col-span-full max-w-sm"
                            name="job_role_id"
                            :label="$t('work:time.role')"
                            :errors="work.errors"
                            :options="
                                issue.time.roles.map((r) => ({
                                    value: r.id,
                                    text: r.name,
                                }))
                            "
                        />
                        <TextField
                            v-model="work.date"
                            name="date"
                            type="date"
                            :label="$t('work:time.date')"
                            :errors="work.errors"
                            required
                        />
                        <TextField
                            v-model="work.hours"
                            name="hours"
                            :label="$t('work:time.hours')"
                            :errors="work.errors"
                            autocomplete="off"
                            required
                        />
                        <TextField
                            v-model="work.note"
                            class="col-span-full @xl:col-span-1"
                            name="note"
                            :label="$t('work:time.note')"
                            :errors="work.errors"
                            :maxlength="500"
                        />
                        <Button
                            type="submit"
                            variant="outline"
                            :disabled="work.processing"
                            class="justify-self-start"
                            data-test="book"
                            >{{ $t('work:time.book') }}</Button
                        >
                        <InputError class="col-span-full" :message="refused" />
                        <p
                            v-if="issue.time.hint"
                            class="col-span-full text-sm text-muted-foreground"
                            data-test="time-hint"
                        >
                            {{ issue.time.hint }}
                        </p>
                    </form>
                </section>

                <section class="space-y-4">
                    <h2 class="font-medium">{{ $t('work:comments') }}</h2>
                    <article
                        v-for="c in issue.comments"
                        :key="c.id"
                        class="rounded-lg border p-3"
                        data-test="comment"
                    >
                        <header
                            class="mb-2 flex flex-wrap items-center gap-2 text-sm text-muted-foreground"
                        >
                            <bdi class="font-medium text-foreground">{{
                                c.author
                            }}</bdi>
                            <bdi>{{ formatDateTime(c.at) }}</bdi>
                            <bdi v-if="c.rule">{{
                                $t('work:by_rule', { rule: c.rule })
                            }}</bdi>
                            <span v-if="c.edited">{{ $t('work:edited') }}</span>
                            <span class="ms-auto flex gap-1">
                                <Button
                                    v-if="c.own && issue.may.comment"
                                    size="sm"
                                    variant="ghost"
                                    @click="
                                        changed = c.id;
                                        edit.body = c.body;
                                    "
                                    >{{ $t('work:edit_short') }}</Button
                                >
                                <Button
                                    v-if="
                                        (c.own && issue.may.comment) ||
                                        issue.may.delete
                                    "
                                    size="sm"
                                    variant="ghost"
                                    @click="
                                        remove(
                                            IssueController.removeComment.url([
                                                issue.id,
                                                c.id,
                                            ]),
                                        )
                                    "
                                    >{{ $t('work:delete') }}</Button
                                >
                            </span>
                        </header>
                        <form
                            v-if="changed === c.id"
                            class="space-y-2"
                            @submit.prevent="rewrite(c.id)"
                        >
                            <TextArea
                                v-model="edit.body"
                                name="edit_body"
                                :people="options.people"
                                :label="$t('work:comment')"
                                :error="edit.errors.body"
                                :maxlength="10000"
                                required
                            />
                            <Button
                                type="submit"
                                size="sm"
                                :disabled="edit.processing"
                                >{{ $t('core:common.save') }}</Button
                            >
                            <Button
                                size="sm"
                                type="button"
                                variant="ghost"
                                @click="changed = null"
                                >{{ $t('core:common.cancel') }}</Button
                            >
                        </form>
                        <p
                            v-else
                            class="break-words whitespace-pre-wrap"
                            dir="auto"
                        >
                            {{ c.body }}
                        </p>
                    </article>
                    <form
                        v-if="issue.may.comment"
                        class="space-y-2"
                        @submit.prevent="say"
                    >
                        <TextArea
                            v-model="comment.body"
                            name="body"
                            :people="options.people"
                            :label="
                                panel
                                    ? $t('work:comment_internal')
                                    : $t('work:comment_hint')
                            "
                            :error="comment.errors.body"
                            :maxlength="10000"
                            required
                        />
                        <Button
                            type="submit"
                            :disabled="comment.processing"
                            data-test="say"
                            >{{ $t('work:comment_send') }}</Button
                        >
                    </form>
                </section>

                <details>
                    <summary class="cursor-pointer font-medium">
                        {{ $t('work:history') }}
                    </summary>
                    <ul class="mt-3 space-y-1 text-sm">
                        <li v-for="(h, i) in issue.history" :key="i">
                            <bdi class="text-muted-foreground">{{
                                formatDateTime(h.at)
                            }}</bdi>&ensp;<bdi>{{
                                h.by || $t('work:system')
                            }}</bdi
                            ><template v-if="h.rule"
                                >&ensp;<Link
                                    v-if="h.run"
                                    :href="h.run"
                                    class="text-link underline-offset-4 hover:underline"
                                    data-test="run-of-rule"
                                    ><bdi>{{
                                        $t('work:by_rule', { rule: h.rule })
                                    }}</bdi></Link
                                ><bdi v-else>{{
                                    $t('work:by_rule', { rule: h.rule })
                                }}</bdi></template
                            >&ensp;<span class="text-muted-foreground">{{
                                h.name ?? $t(`work:changed.${h.field}`)
                            }}</span>
                            <template
                                v-if="
                                    ![
                                        'created',
                                        'deleted',
                                        'restored',
                                        'description',
                                    ].includes(h.field)
                                "
                                >&ensp;<bdi>{{ value(h.field, h.old) }}</bdi>
                                <ArrowRight
                                    class="inline size-3"
                                    aria-hidden="true"
                                />
                                <bdi>{{ value(h.field, h.new) }}</bdi></template
                            >
                            <Button
                                v-if="
                                    issue.may.delete &&
                                    (h.old || h.new) &&
                                    ['title', 'description', 'own'].includes(
                                        h.field,
                                    )
                                "
                                size="sm"
                                variant="ghost"
                                @click="emptyEvent(h.id)"
                                >{{ $t('work:history_empty') }}</Button
                            >
                        </li>
                    </ul>
                </details>
            </div>
        </div>
    </div>

    <TaskDialog
        v-model:open="editing"
        :project-id="issue.project_id"
        :options="options"
        :issue="issue"
    />
    <TaskDialog
        v-model:open="adding"
        :project-id="issue.project_id"
        :options="options"
        :parent-id="issue.id"
    />
    <FormDialog
        :open="way !== null"
        :title="way?.name ?? ''"
        :save="way?.name ?? ''"
        :processing="step.processing"
        @update:open="way = null"
        @submit="send"
    >
        <TextArea
            v-model="step.comment"
            class="sm:col-span-2"
            name="comment"
            :people="options.people"
            :label="$t('work:comment')"
            :error="step.errors.comment ?? step.errors.transition"
            :maxlength="10000"
            required
        />
    </FormDialog>
</template>
