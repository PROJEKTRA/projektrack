<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import type { VisitOptions } from '@inertiajs/core';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    reactive,
    ref,
    useId,
    useTemplateRef,
    watch,
} from 'vue';
import CommandController from '@/actions/Modules/CommandWindow/Http/CommandController';
import InvoiceController from '@/actions/Modules/Invoices/Http/InvoiceController';
import QuoteController from '@/actions/Modules/Quotes/Http/QuoteController';
import IssueController from '@/actions/Modules/Work/Http/IssueController';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextField from '@/components/TextField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/i18n/strings';
import { decideAi } from '@/lib/ai';
import { requestJson } from '@/lib/requestJson';

type Choice = { value: string; text: string };
type Action = 'create_task' | 'assign_task' | 'invoice_time' | 'invoice_quote';
type Answer = {
    request: string;
    outcome: 'proposal' | 'cannot' | 'not_allowed' | 'no_match';
    message: string | null;
    action: Action | null;
    title: string | null;
    from: string | null;
    to: string | null;
    options: (Choice & { type: string | null; people: Choice[] })[];
};

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: t('command_window:title'),
                href: CommandController.index(),
            },
        ],
    }),
});

/** What each action calls the thing that is chosen. */
const CHOSEN: Record<Action, string> = {
    create_task: 'command_window:project',
    assign_task: 'command_window:task',
    invoice_time: 'command_window:project',
    invoice_quote: 'command_window:quote',
};

const command = ref('');
const commandId = useId();
const commandInput = useTemplateRef<InstanceType<typeof Input>>('commandInput');
// What appears after asking takes the focus, so it is read out.
const heading = useTemplateRef<HTMLElement>('heading');
const said = useTemplateRef<HTMLElement>('said');
const busy = ref(false);
const saving = ref(false);
const message = ref('');
const done = ref(false);
/** The task just assigned, to open it. */
const task = ref<string | null>(null);
const answer = ref<Answer | null>(null);
const errors = ref<Record<string, string>>({});
const form = reactive({
    choice: '',
    person: '',
    title: '',
    from: '',
    to: '',
});

const only = (list: Choice[]) => (list.length === 1 ? list[0].value : '');
const selected = computed(() =>
    answer.value?.options.find((o) => o.value === form.choice),
);
const people = computed(() => selected.value?.people ?? []);
watch(people, (list) => (form.person = only(list)));

/** Several matches are not decided for the person. */
const asked = (list: Choice[]): Choice[] =>
    list.length === 1
        ? list
        : [{ value: '', text: t('command_window:choose') }, ...list];

const complete = computed(() => {
    switch (answer.value?.action) {
        case 'create_task':
            return form.choice !== '' && form.title.trim() !== '';
        case 'assign_task':
            return form.choice !== '' && form.person !== '';
        case 'invoice_time':
            return form.choice !== '' && form.from !== '' && form.to !== '';
        default:
            return form.choice !== '';
    }
});

/** A proposal that is left without being confirmed was not taken. */
function drop(): void {
    if (answer.value && !saving.value) {
        decideAi(answer.value.request, false);
    }

    answer.value = null;
    errors.value = {};
}

onBeforeUnmount(drop);

/** The pressed button goes away with the proposal: back to the command. */
const focusCommand = () => commandInput.value?.$el.focus();

function cancel(): void {
    drop();
    focusCommand();
}

async function ask(): Promise<void> {
    if (busy.value || command.value.trim() === '') {
        return;
    }

    drop();
    message.value = '';
    done.value = false;
    task.value = null;
    busy.value = true;
    const result = await requestJson<Answer>(
        'POST',
        CommandController.web.url(),
        { command: command.value },
    );
    busy.value = false;

    if (!result.ok) {
        message.value = result.message ?? t('command_window:failed');

        return;
    }

    if (result.data.outcome !== 'proposal') {
        message.value = result.data.message ?? t('command_window:cannot');
        await nextTick();
        said.value?.focus();

        return;
    }

    form.choice = only(result.data.options);
    form.title = result.data.title ?? '';
    form.from = result.data.from ?? '';
    form.to = result.data.to ?? '';
    answer.value = result.data;
    form.person = only(people.value);
    await nextTick();
    heading.value?.focus();
}

/** Runs the action of the module itself, with the rights and checks it has on its own page. */
function confirm(): void {
    const taken = answer.value;

    if (!taken || !complete.value || saving.value) {
        return;
    }

    const assigned = taken.action === 'assign_task' ? form.choice : null;
    errors.value = {};
    saving.value = true;
    const options: VisitOptions = {
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
            decideAi(taken.request, true);
            answer.value = null;
            command.value = '';
            done.value = true;
            task.value = assigned;
            void nextTick(focusCommand);
        },
        onError: (found) => (errors.value = found),
        onFinish: () => (saving.value = false),
    };

    switch (taken.action) {
        case 'create_task':
            router.post(
                IssueController.store.url(form.choice),
                {
                    title: form.title,
                    issue_type_id: selected.value?.type ?? '',
                    open: true,
                },
                options,
            );
            break;
        case 'assign_task':
            router.patch(
                IssueController.update.url(form.choice),
                { assignee_id: form.person },
                options,
            );
            break;
        case 'invoice_time':
            router.post(
                InvoiceController.fromTime.url(),
                {
                    project_id: form.choice,
                    period_from: form.from,
                    period_to: form.to,
                },
                options,
            );
            break;
        case 'invoice_quote':
            router.post(QuoteController.invoice.url(form.choice), {}, options);
            break;
    }
}
</script>

<template>
    <Head :title="$t('command_window:title')" />

    <div class="grid max-w-2xl gap-6 p-4">
        <Heading
            as="h1"
            :title="$t('command_window:title')"
            :description="$t('command_window:description')"
        />

        <form class="grid gap-2" @submit.prevent="ask">
            <Label :for="commandId">{{ $t('command_window:command') }}</Label>
            <div class="flex flex-wrap gap-2">
                <Input
                    :id="commandId"
                    ref="commandInput"
                    v-model="command"
                    v-focus
                    name="command"
                    dir="auto"
                    autocomplete="off"
                    maxlength="500"
                    class="min-w-0 flex-1 basis-60"
                />
                <Button type="submit" :disabled="busy || command.trim() === ''">
                    {{ $t('command_window:ask') }}
                </Button>
            </div>
            <p class="text-sm text-muted-foreground">
                {{ $t('command_window:examples') }}
            </p>
            <p class="text-sm text-muted-foreground">
                {{ $t('command_window:leaves') }}
            </p>
        </form>

        <div role="status" aria-live="polite" class="grid gap-2 empty:hidden">
            <p v-if="busy">{{ $t('command_window:busy') }}</p>
            <p
                v-if="message"
                ref="said"
                tabindex="-1"
                data-test="command-message"
            >
                {{ message }}
            </p>
            <p v-if="done" data-test="command-done">
                {{ $t('command_window:done') }}
            </p>
            <Button
                v-if="task"
                as-child
                variant="outline"
                class="justify-self-start"
            >
                <Link :href="IssueController.show(task)">
                    {{ $t('command_window:open_task') }}
                </Link>
            </Button>
        </div>

        <form
            v-if="answer?.action"
            class="grid gap-4 rounded-md border p-4"
            data-test="command-proposal"
            @submit.prevent="confirm"
        >
            <h2 ref="heading" tabindex="-1" class="text-base font-medium">
                {{ $t(`command_window:proposal.${answer.action}`) }}
            </h2>
            <p
                v-if="answer.options.length > 1 || people.length > 1"
                class="text-sm"
            >
                {{ $t('command_window:ambiguous') }}
            </p>
            <SelectField
                v-model="form.choice"
                name="choice"
                :label="$t(CHOSEN[answer.action])"
                :errors="{}"
                :options="asked(answer.options)"
            />
            <SelectField
                v-if="answer.action === 'assign_task' && selected"
                v-model="form.person"
                name="person"
                :label="$t('command_window:assignee')"
                :errors="{}"
                :options="asked(people)"
            />
            <TextField
                v-if="answer.action === 'create_task'"
                v-model="form.title"
                name="title"
                :label="$t('command_window:task_title')"
                :errors="{}"
                :maxlength="255"
                required
            />
            <template v-if="answer.action === 'invoice_time'">
                <TextField
                    v-model="form.from"
                    name="from"
                    type="date"
                    :label="$t('command_window:from')"
                    :errors="{}"
                    required
                />
                <TextField
                    v-model="form.to"
                    name="to"
                    type="date"
                    :label="$t('command_window:to')"
                    :errors="{}"
                    required
                />
            </template>
            <InputError
                v-for="(error, field) in errors"
                :key="field"
                :message="error"
            />
            <div class="flex flex-wrap gap-2">
                <Button type="submit" :disabled="!complete || saving">
                    {{ $t('command_window:confirm') }}
                </Button>
                <Button type="button" variant="outline" @click="cancel">
                    {{ $t('core:common.cancel') }}
                </Button>
            </div>
        </form>
    </div>
</template>
