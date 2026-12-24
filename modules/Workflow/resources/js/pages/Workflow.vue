<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    SPDX-License-Identifier: AGPL-3.0-only
-->
<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, useId } from 'vue';
import WorkflowController from '@/actions/Modules/Workflow/Http/WorkflowController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { freeKey, layout, waysOut } from '../workflow';
import type { Status, Transition } from '../workflow';

const props = defineProps<{
    workflow: {
        id: string;
        name: string;
        statuses: Status[];
        transitions: Transition[];
        version: number;
        items: Record<string, number>;
        in_use: boolean;
        own: boolean;
        versions: {
            version: number;
            published_at: string;
            published_by: string | null;
        }[];
    };
    /** The version that was opened, when it is not the current one. */
    older: {
        version: number;
        statuses: Status[];
        transitions: Transition[];
    } | null;
    options: {
        categories: string[];
        who: string[];
        require: string[];
        assign: string[];
        tell: string[];
        needs: { value: string; text: string }[];
        roles: { value: string; text: string }[];
    };
    canDesign: boolean;
}>();

defineOptions({
    layout: (page: { workflow: { id: string; name: string } }) => ({
        breadcrumbs: [
            { title: t('workflow:title'), href: WorkflowController.index() },
            {
                title: page.workflow.name,
                href: WorkflowController.show(page.workflow.id),
            },
        ],
    }),
});

const copy = (of: { statuses: Status[]; transitions: Transition[] }) => ({
    statuses: of.statuses.map((s) => ({ ...s })),
    transitions: of.transitions.map((x) => ({
        ...x,
        from: [...x.from],
        roles: [...x.roles],
        require: [...x.require],
        tell: [...x.tell],
    })),
});
const form = useForm({
    name: props.workflow.name,
    version: props.workflow.version,
    ...copy(props.older ?? props.workflow),
    replace: {} as Record<string, string>,
});
const looking = ref(props.older !== null);
const editable = computed(() => props.canDesign && !looking.value);

/** The older version becomes a proposal; nothing changes before it is published. */
function restore(): void {
    looking.value = false;
    form.defaults(copy(props.workflow));
}
const errors = computed(
    () => form.errors as Record<string, string | undefined>,
);
// Errors of a single row are named at the row number, so one line for all is enough.
const anyError = computed(() => Object.values(errors.value)[0]);

const statusChoices = computed(() =>
    form.statuses.map((s) => ({ value: s.key, text: s.name })),
);
const words = (prefix: string, list: string[]) =>
    list.map((x) => ({ value: x, text: t(`workflow:${prefix}.${x}`) }));
const needs = [
    ...words('require', props.options.require),
    ...props.options.needs,
];
const told = [
    ...words('tell', props.options.tell),
    ...props.options.roles.map((r) => ({
        value: `role:${r.value}`,
        text: r.text,
    })),
];
const need = (key: string) => needs.find((n) => n.value === key)?.text ?? key;
const gone = computed(() =>
    props.workflow.statuses.filter(
        (s) =>
            (props.workflow.items[s.key] ?? 0) > 0 &&
            !form.statuses.some((x) => x.key === s.key),
    ),
);
const name = (key: string) =>
    form.statuses.find((s) => s.key === key)?.name ?? key;

function addStatus(): void {
    const key = freeKey('status', [
        ...props.workflow.statuses.map((s) => s.key),
        ...form.statuses.map((s) => s.key),
    ]);
    form.statuses.push({ key, name: '', category: 'in_progress' });
}

function removeStatus(i: number): void {
    const key = form.statuses[i]?.key;
    form.statuses.splice(i, 1);
    form.transitions = form.transitions
        .filter(
            (x) => x.to !== key && !(x.from.length === 1 && x.from[0] === key),
        )
        .map((x) => ({ ...x, from: x.from.filter((f) => f !== key) }));
}

function moveStatus(i: number, by: number): void {
    const [status] = form.statuses.splice(i, 1);

    if (status) {
        form.statuses.splice(i + by, 0, status);
    }
}

function addTransition(): void {
    form.transitions.push({
        key: freeKey(
            'transition',
            form.transitions.map((x) => x.key),
        ),
        name: '',
        from: form.statuses[0] ? [form.statuses[0].key] : [],
        to: form.statuses.at(-1)?.key ?? '',
        who: 'anyone',
        roles: [],
        other: false,
        require: [],
        assign: 'keep',
        tell: [],
    });
}

function toggle(list: string[], value: string): void {
    const at = list.indexOf(value);

    if (at === -1) {
        list.push(value);
    } else {
        list.splice(at, 1);
    }
}

function publish(): void {
    form.put(WorkflowController.publish.url(props.workflow.id), {
        preserveScroll: true,
        onSuccess: () => {
            form.version = props.workflow.version;
            form.replace = {};
            form.defaults();
        },
    });
}

const drawing = computed(() => layout(form.statuses, form.transitions));
const arrow = useId();

const role = ref('anyone');
const at = ref<string | null>(null);
const now = computed(() =>
    form.statuses.some((s) => s.key === at.value)
        ? (at.value as string)
        : (form.statuses[0]?.key ?? ''),
);
const ways = computed(() => waysOut(form.transitions, now.value, role.value));
const removal = useForm({});
</script>

<template>
    <Head :title="workflow.name" />

    <div class="space-y-8 px-4 py-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading :title="workflow.name" />
            <div v-if="canDesign" class="flex flex-wrap gap-2">
                <Button
                    v-if="workflow.own && !workflow.in_use"
                    variant="ghost"
                    :disabled="removal.processing"
                    @click="
                        removal.delete(
                            WorkflowController.destroy.url(workflow.id),
                        )
                    "
                    >{{ $t('workflow:delete') }}</Button
                >
                <Button
                    v-if="editable"
                    :disabled="form.processing || !form.isDirty"
                    data-test="publish-workflow"
                    @click="publish"
                    >{{ $t('workflow:publish') }}</Button
                >
            </div>
        </div>
        <InputError :message="anyError" />
        <div
            v-if="looking && older"
            role="status"
            class="flex flex-wrap items-center gap-3 rounded-lg border bg-muted p-3 text-sm"
        >
            <p class="grow">
                {{ $t('workflow:older', { version: older.version }) }}
            </p>
            <Button variant="ghost" as-child
                ><Link :href="WorkflowController.show(workflow.id)">{{
                    $t('workflow:to_current')
                }}</Link></Button
            >
            <Button
                v-if="canDesign"
                data-test="restore-version"
                @click="restore"
                >{{ $t('workflow:restore') }}</Button
            >
        </div>

        <section v-if="editable && gone.length" class="grid max-w-xl gap-4">
            <SelectField
                v-for="s in gone"
                :key="s.key"
                :model-value="form.replace[s.key] ?? ''"
                :name="`replace.${s.key}`"
                :label="$t('workflow:replace', { name: s.name })"
                :errors="{}"
                :options="statusChoices"
                @update:model-value="form.replace[s.key] = $event"
            />
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">{{ $t('workflow:diagram') }}</h2>
            <div class="overflow-x-auto rounded-lg border p-4">
                <svg
                    :viewBox="`-4 ${-drawing.top - 8} ${drawing.width + 8} ${drawing.boxHeight + 2 * drawing.top + 16}`"
                    :width="drawing.width + 8"
                    :height="drawing.boxHeight + 2 * drawing.top + 16"
                    aria-hidden="true"
                >
                    <defs>
                        <marker
                            :id="arrow"
                            viewBox="0 0 8 8"
                            refX="6"
                            refY="4"
                            markerWidth="7"
                            markerHeight="7"
                            orient="auto"
                        >
                            <path
                                d="M0 0 L8 4 L0 8 z"
                                class="fill-muted-foreground"
                            />
                        </marker>
                    </defs>
                    <path
                        v-for="a in drawing.arcs"
                        :key="a.key"
                        :d="a.path"
                        class="fill-none stroke-muted-foreground"
                        :marker-end="`url(#${arrow})`"
                    />
                    <g v-for="b in drawing.boxes" :key="b.key">
                        <rect
                            :x="b.x"
                            y="0"
                            :width="drawing.boxWidth"
                            :height="drawing.boxHeight"
                            rx="8"
                            :class="
                                b.category === 'done'
                                    ? 'fill-primary/20 stroke-primary'
                                    : b.category === 'in_progress'
                                      ? 'fill-accent stroke-border'
                                      : 'fill-muted stroke-border'
                            "
                            :stroke-dasharray="b.everywhere ? '4 3' : undefined"
                        />
                        <text
                            :x="b.x + drawing.boxWidth / 2"
                            :y="drawing.boxHeight / 2 + 5"
                            text-anchor="middle"
                            class="fill-foreground text-sm"
                        >
                            {{
                                b.name.length > 19
                                    ? `${b.name.slice(0, 18)}…`
                                    : b.name
                            }}
                        </text>
                    </g>
                </svg>
            </div>
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">{{ $t('workflow:statuses') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('workflow:statuses_help') }}
            </p>
            <fieldset
                :disabled="!editable"
                class="space-y-2"
                data-test="statuses"
            >
                <div
                    v-for="(s, i) in form.statuses"
                    :key="s.key"
                    class="grid items-end gap-3 rounded-lg border p-3 sm:grid-cols-[2fr_1fr_auto]"
                >
                    <TextField
                        v-model="s.name"
                        :name="`statuses.${i}.name`"
                        :label="$t('workflow:field.name')"
                        :errors="errors"
                        :maxlength="60"
                        required
                    />
                    <SelectField
                        v-model="s.category"
                        :name="`statuses.${i}.category`"
                        :label="$t('workflow:field.category')"
                        :errors="errors"
                        :options="words('category', options.categories)"
                    />
                    <div class="flex flex-wrap items-center gap-1 text-sm">
                        <span v-if="i === 0" class="me-2 font-medium">{{
                            $t('workflow:first_status')
                        }}</span>
                        <span v-if="workflow.items[s.key]" class="me-2">{{
                            $t('workflow:items', {
                                count: workflow.items[s.key] ?? 0,
                            })
                        }}</span>
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            :disabled="i === 0"
                            @click="moveStatus(i, -1)"
                            >{{ $t('workflow:move_up') }}</Button
                        >
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            :disabled="i === form.statuses.length - 1"
                            @click="moveStatus(i, 1)"
                            >{{ $t('workflow:move_down') }}</Button
                        >
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            :disabled="form.statuses.length === 1"
                            @click="removeStatus(i)"
                            >{{ $t('workflow:remove') }}</Button
                        >
                    </div>
                </div>
                <Button
                    v-if="editable"
                    type="button"
                    variant="secondary"
                    data-test="add-status"
                    @click="addStatus"
                    >{{ $t('workflow:add_status') }}</Button
                >
            </fieldset>
        </section>

        <section class="space-y-2">
            <h2 class="font-medium">{{ $t('workflow:transitions') }}</h2>
            <fieldset
                :disabled="!editable"
                class="space-y-2"
                data-test="transitions"
            >
                <div
                    v-for="(x, i) in form.transitions"
                    :key="x.key"
                    class="space-y-3 rounded-lg border p-3"
                >
                    <div
                        class="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_1fr_auto]"
                    >
                        <TextField
                            v-model="x.name"
                            :name="`transitions.${i}.name`"
                            :label="$t('workflow:field.name')"
                            :errors="errors"
                            :maxlength="60"
                            required
                        />
                        <SelectField
                            v-model="x.to"
                            :name="`transitions.${i}.to`"
                            :label="$t('workflow:field.to')"
                            :errors="errors"
                            :options="statusChoices"
                        />
                        <SelectField
                            v-model="x.who"
                            :name="`transitions.${i}.who`"
                            :label="$t('workflow:field.who')"
                            :errors="errors"
                            :options="words('who', options.who)"
                        />
                        <SelectField
                            v-model="x.assign"
                            :name="`transitions.${i}.assign`"
                            :label="$t('workflow:field.assign')"
                            :errors="errors"
                            :options="words('assign', options.assign)"
                        />
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            @click="form.transitions.splice(i, 1)"
                            >{{ $t('workflow:remove') }}</Button
                        >
                    </div>
                    <fieldset class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        <legend class="text-muted-foreground">
                            {{ $t('workflow:field.from') }}
                        </legend>
                        <label class="flex items-center gap-1.5"
                            ><input
                                type="checkbox"
                                :checked="x.from.length === 0"
                                @change="x.from = []"
                            />{{ $t('workflow:any_status') }}</label
                        >
                        <label
                            v-for="s in form.statuses.filter(
                                (o) => o.key !== x.to,
                            )"
                            :key="s.key"
                            class="flex items-center gap-1.5"
                            ><input
                                type="checkbox"
                                :checked="x.from.includes(s.key)"
                                @change="toggle(x.from, s.key)"
                            /><bdi>{{ s.name }}</bdi></label
                        >
                    </fieldset>
                    <fieldset
                        v-if="x.who === 'role'"
                        class="flex flex-wrap gap-x-4 gap-y-1 text-sm"
                    >
                        <legend class="text-muted-foreground">
                            {{ $t('workflow:field.roles') }}
                        </legend>
                        <label
                            v-for="r in options.roles"
                            :key="r.value"
                            class="flex items-center gap-1.5"
                            ><input
                                type="checkbox"
                                :checked="x.roles.includes(r.value)"
                                @change="toggle(x.roles, r.value)"
                            /><bdi>{{ r.text }}</bdi></label
                        >
                    </fieldset>
                    <div class="text-sm">
                        <label class="flex items-center gap-1.5"
                            ><input
                                v-model="x.other"
                                type="checkbox"
                                :name="`transitions.${i}.other`"
                                :aria-describedby="`other-help-${x.key}`"
                            />{{ $t('workflow:other') }}</label
                        >
                        <p
                            :id="`other-help-${x.key}`"
                            class="text-muted-foreground"
                        >
                            {{ $t('workflow:other_help') }}
                        </p>
                    </div>
                    <fieldset class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        <legend class="text-muted-foreground">
                            {{ $t('workflow:field.require') }}
                        </legend>
                        <label
                            v-for="n in needs"
                            :key="n.value"
                            class="flex items-center gap-1.5"
                            ><input
                                type="checkbox"
                                :checked="x.require.includes(n.value)"
                                @change="toggle(x.require, n.value)"
                            /><bdi>{{ n.text }}</bdi></label
                        >
                    </fieldset>
                    <fieldset class="flex flex-wrap gap-x-4 gap-y-1 text-sm">
                        <legend class="text-muted-foreground">
                            {{ $t('workflow:field.tell') }}
                        </legend>
                        <label
                            v-for="p in told"
                            :key="p.value"
                            class="flex items-center gap-1.5"
                            ><input
                                type="checkbox"
                                :checked="x.tell.includes(p.value)"
                                @change="toggle(x.tell, p.value)"
                            /><bdi>{{ p.text }}</bdi></label
                        >
                    </fieldset>
                </div>
                <Button
                    v-if="editable"
                    type="button"
                    variant="secondary"
                    @click="addTransition"
                    >{{ $t('workflow:add_transition') }}</Button
                >
            </fieldset>
        </section>

        <section class="max-w-xl space-y-3 rounded-lg border p-4">
            <h2 class="font-medium">{{ $t('workflow:simulate') }}</h2>
            <p class="text-sm text-muted-foreground">
                {{ $t('workflow:simulate_help') }}
            </p>
            <SelectField
                v-model="role"
                name="role"
                :label="$t('workflow:simulate_as')"
                :errors="{}"
                :options="words('who', options.who)"
            />
            <p role="status">
                {{ $t('workflow:simulate_now', { status: name(now) }) }}
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-for="x in ways"
                    :key="x.key"
                    size="sm"
                    variant="secondary"
                    @click="at = x.to"
                    ><bdi>{{ x.name }}</bdi></Button
                >
                <p v-if="ways.length === 0" class="text-sm">
                    {{ $t('workflow:simulate_none') }}
                </p>
                <Button size="sm" variant="ghost" @click="at = null">{{
                    $t('workflow:simulate_restart')
                }}</Button>
            </div>
            <ul
                v-if="ways.some((x) => x.require.length || x.other)"
                class="text-sm text-muted-foreground"
            >
                <li
                    v-for="x in ways.filter((w) => w.require.length || w.other)"
                    :key="x.key"
                >
                    <bdi>{{ x.name }}</bdi>:
                    {{
                        [
                            ...x.require.map(need),
                            ...(x.other ? [$t('workflow:other')] : []),
                        ].join(', ')
                    }}
                </li>
            </ul>
        </section>

        <section class="space-y-1 text-sm">
            <h2 class="font-medium">{{ $t('workflow:versions') }}</h2>
            <p v-for="v in workflow.versions" :key="v.version">
                {{
                    v.published_by
                        ? $t('workflow:published_by', {
                              version: v.version,
                              date: formatDateTime(v.published_at),
                              name: v.published_by,
                          })
                        : $t('workflow:published_shipped', {
                              version: v.version,
                          })
                }}
                <Link
                    v-if="v.version !== workflow.version"
                    :href="
                        WorkflowController.show(workflow.id, {
                            query: { version: v.version },
                        })
                    "
                    class="ms-2 underline"
                    :aria-label="
                        $t('workflow:open_version', { version: v.version })
                    "
                    >{{ $t('workflow:open') }}</Link
                >
                <span v-else class="ms-2 text-muted-foreground">{{
                    $t('workflow:current')
                }}</span>
            </p>
        </section>
    </div>
</template>
