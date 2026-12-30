<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import IdeaController from '@/actions/Modules/Product/Http/IdeaController';
import InitiativeController from '@/actions/Modules/Product/Http/InitiativeController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import FormDialog from '@/components/FormDialog.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { formatDateTime, formatNumber } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import AskedBy from '../components/AskedBy.vue';
import ChangeList from '../components/ChangeList.vue';
import DecideDialog from '../components/DecideDialog.vue';
import IdeaDialog from '../components/IdeaDialog.vue';
import OutsidePart from '../components/OutsidePart.vue';
import ProductHead from '../components/ProductHead.vue';
import StateBadge from '../components/StateBadge.vue';
import TaskPicker from '../components/TaskPicker.vue';
import VoteButton from '../components/VoteButton.vue';
import WorkDialog from '../components/WorkDialog.vue';
import type { Change, Errors, Heading, Idea, Named } from '../types';

const props = defineProps<{
    product: Heading;
    idea: Idea;
    asked: {
        id: string;
        company_id: string;
        company: string;
        contact: string | null;
        /** Voted in the portal and did not ask. */
        voted: boolean;
    }[];
    files: { id: string; name: string; size: number; own: boolean }[];
    history: Change[];
    may: {
        submit: boolean;
        change: boolean;
        manage: boolean;
        customers: boolean;
        /** May write the plan of the product, and so an initiative. */
        plan: boolean;
    };
    work: {
        kind: 'task' | 'initiative';
        id: string;
        key: string | null;
        title: string;
        state: string;
    } | null;
    projects: {
        id: string;
        name: string;
        types: { id: string; name: string; level: number }[];
    }[];
    customers: Named[];
    customer_portal: { there: boolean };
    /** Published notes of the latest releases, to answer with. */
    notes: { release: string; texts: Record<string, string> }[];
    /** Only for who decides. */
    inside?: {
        internal_note: string | null;
        mails: { to: string; state: string; at: string; status: string }[];
    };
}>();

defineOptions({
    layout: (page: { product: Heading; idea: Idea }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: t('product:idea.title'),
                href: IdeaController.index(page.product.id),
            },
            {
                title: page.idea.title,
                href: IdeaController.idea([page.product.id, page.idea.id]),
            },
        ],
    }),
});

const at = computed((): [string, string] => [props.product.id, props.idea.id]);
const active = computed(() => props.product.state === 'active');
const stay = { preserveScroll: true };

const editing = ref(false);
const deciding = ref(false);
const naming = ref(false);
const who = useForm({ company_id: '', contact_id: '' });
const upload = useForm<{ file: File | null }>({ file: null });

const making = ref(false);
const linking = ref(false);
const picked = ref<string[]>([]);
const there = useForm({ task_id: '', plan: false });
// One idea becomes one thing: the last one that was ticked counts.
watch(picked, (now) => {
    if (now.length > 1) {
        picked.value = now.slice(-1);
    }
});

function openLink(): void {
    there.reset();
    there.clearErrors();
    picked.value = [];
    linking.value = true;
}

function link(): void {
    there.task_id = picked.value[0] ?? '';
    there.put(IdeaController.link.url(at.value), {
        ...stay,
        onSuccess: () => (linking.value = false),
    });
}

function openNaming(): void {
    who.reset();
    who.clearErrors();
    naming.value = true;
}

function name(): void {
    who.post(IdeaController.ask.url(at.value), {
        ...stay,
        onSuccess: () => (naming.value = false),
    });
}

function attach(event: Event): void {
    const input = event.target as HTMLInputElement;
    upload.file = input.files?.[0] ?? null;

    if (upload.file) {
        upload.post(IdeaController.attach.url(at.value), {
            ...stay,
            onFinish: () => (input.value = ''),
        });
    }
}

function remove(url: string, ask: string): void {
    if (window.confirm(t(ask))) {
        router.delete(url, stay);
    }
}
</script>

<template>
    <Head :title="idea.title" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="ideas" />

        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="flex min-w-0 items-start gap-4">
                <VoteButton
                    :product-id="product.id"
                    :idea="idea"
                    :disabled="!active || !may.submit"
                />
                <div class="min-w-0 space-y-1">
                    <div class="flex flex-wrap items-center gap-3">
                        <h2 class="text-xl">
                            <bdi>{{ idea.title }}</bdi>
                        </h2>
                        <StateBadge kind="idea" :state="idea.state" />
                    </div>
                    <p class="text-sm text-muted-foreground">
                        <bdi>{{ idea.author }}</bdi><template
                            v-if="idea.company"
                            >, <bdi>{{ idea.company }}</bdi></template
                        >,
                        <bdi>{{ formatDateTime(idea.at) }}</bdi>
                    </p>
                </div>
            </div>
            <div v-if="active" class="flex flex-wrap gap-2">
                <Button
                    v-if="may.manage"
                    data-test="decide"
                    @click="deciding = true"
                    >{{ $t('product:idea.decide') }}</Button
                >
                <Button
                    v-if="may.change"
                    variant="secondary"
                    data-test="edit-idea"
                    @click="editing = true"
                    >{{ $t('product:idea.edit') }}</Button
                >
                <Button
                    v-if="may.manage"
                    variant="ghost"
                    data-test="delete-idea"
                    @click="
                        remove(
                            IdeaController.destroy.url(at),
                            'product:idea.delete_ask',
                        )
                    "
                    >{{ $t('product:delete') }}</Button
                >
            </div>
        </div>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="min-w-0 space-y-6">
                <p
                    v-if="idea.from_customer"
                    class="max-w-3xl rounded-lg border bg-muted/40 p-3 text-sm"
                    data-test="from-portal"
                >
                    {{ $t('product:idea.from_portal') }}
                </p>
                <p
                    v-if="idea.description"
                    class="max-w-3xl whitespace-pre-line"
                    dir="auto"
                >
                    {{ idea.description }}
                </p>
                <section
                    v-if="idea.answer"
                    class="max-w-3xl space-y-1 border-s-2 border-primary ps-4"
                    data-test="answer"
                >
                    <h3 class="font-medium">
                        {{ $t('product:field.answer') }}
                    </h3>
                    <p class="whitespace-pre-line" dir="auto">
                        {{ idea.answer }}
                    </p>
                </section>
                <section
                    v-if="inside?.internal_note"
                    class="max-w-3xl space-y-1 rounded-lg border border-dashed p-4 text-sm"
                    data-test="internal-note"
                >
                    <h3 class="font-medium">
                        {{ $t('product:field.internal_note') }}
                    </h3>
                    <p class="text-muted-foreground">
                        {{ $t('product:idea.note_hint') }}
                    </p>
                    <p class="whitespace-pre-line" dir="auto">
                        {{ inside.internal_note }}
                    </p>
                </section>
                <section
                    v-if="files.length || (active && may.submit)"
                    class="space-y-3"
                >
                    <h3 class="font-medium">{{ $t('product:idea.files') }}</h3>
                    <ul class="space-y-1 text-sm">
                        <li
                            v-for="f in files"
                            :key="f.id"
                            class="flex flex-wrap items-center gap-2"
                        >
                            <a
                                class="text-link underline-offset-4 hover:underline"
                                :href="IdeaController.file.url([...at, f.id])"
                                ><bdi>{{ f.name }}</bdi></a
                            >
                            <bdi class="text-muted-foreground">{{
                                $t('product:idea.file_size', {
                                    kb: formatNumber(Math.ceil(f.size / 1024)),
                                })
                            }}</bdi>
                            <Button
                                v-if="active && (f.own || may.manage)"
                                size="sm"
                                variant="ghost"
                                :aria-label="`${$t('product:delete')}: ${f.name}`"
                                @click="
                                    remove(
                                        IdeaController.detach.url([
                                            ...at,
                                            f.id,
                                        ]),
                                        'product:idea.file_ask',
                                    )
                                "
                                >{{ $t('product:delete') }}</Button
                            >
                        </li>
                    </ul>
                    <Button
                        v-if="active && may.submit"
                        as-child
                        size="sm"
                        variant="outline"
                    >
                        <label
                            class="cursor-pointer focus-within:ring-2 focus-within:ring-ring"
                            >{{ $t('product:idea.attach')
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
            </div>
            <aside
                class="space-y-3 self-start rounded-card border bg-card p-5 text-sm"
                :aria-label="$t('product:idea.asked')"
            >
                <template v-if="work || (active && may.manage)">
                    <h3 class="font-medium">{{ $t('product:idea.work') }}</h3>
                    <p v-if="work" class="space-y-1" data-test="work">
                        <Link
                            :href="
                                work.kind === 'task'
                                    ? `/tasks/${work.id}`
                                    : InitiativeController.initiative.url([
                                          product.id,
                                          work.id,
                                      ])
                            "
                            class="block underline underline-offset-4"
                            ><bdi v-if="work.key">{{ work.key }}&nbsp;</bdi
                            ><bdi>{{ work.title }}</bdi></Link
                        >
                        <span class="text-muted-foreground"
                            ><bdi>{{
                                work.kind === 'task'
                                    ? work.state
                                    : $t(
                                          `product:initiative.state.${work.state}`,
                                      )
                            }}</bdi></span
                        >
                    </p>
                    <div
                        v-if="active && may.manage"
                        class="flex flex-wrap gap-2 pb-2"
                    >
                        <template v-if="!work">
                            <Button
                                v-if="projects.length || may.plan"
                                size="sm"
                                data-test="make-work"
                                @click="making = true"
                                >{{ $t('product:idea.make') }}</Button
                            >
                            <Button
                                size="sm"
                                variant="secondary"
                                data-test="link-work"
                                @click="openLink"
                                >{{ $t('product:idea.link') }}</Button
                            >
                        </template>
                        <Button
                            v-else
                            size="sm"
                            variant="ghost"
                            @click="
                                remove(
                                    IdeaController.unlink.url(at),
                                    'product:idea.unlink_ask',
                                )
                            "
                            >{{ $t('product:idea.unlink') }}</Button
                        >
                    </div>
                </template>
                <OutsidePart
                    v-if="may.manage && (idea.outside || customer_portal.there)"
                    :product-id="product.id"
                    :idea="idea"
                    :active="active"
                />
                <h3 class="font-medium">{{ $t('product:idea.asked') }}</h3>
                <p data-test="asked-count">
                    {{ $t('product:idea.asked_by', { n: idea.customers }) }}
                </p>
                <ul v-if="asked.length" class="space-y-2">
                    <li
                        v-for="a in asked"
                        :key="a.id"
                        class="flex items-center justify-between gap-2"
                    >
                        <span class="min-w-0"
                            ><bdi>{{ a.company }}</bdi
                            ><template v-if="a.contact"
                                >, <bdi>{{ a.contact }}</bdi></template
                            ><span
                                v-if="a.voted"
                                class="block text-muted-foreground"
                                >{{ $t('product:idea.voted_portal') }}</span
                            ></span
                        >
                        <Button
                            v-if="active && may.submit && !a.voted"
                            size="sm"
                            variant="ghost"
                            :aria-label="`${$t('product:delete')}: ${a.company}`"
                            @click="
                                remove(
                                    IdeaController.unask.url([...at, a.id]),
                                    'product:idea.unask_ask',
                                )
                            "
                            >{{ $t('product:delete') }}</Button
                        >
                    </li>
                </ul>
                <Button
                    v-if="active && customers.length"
                    size="sm"
                    variant="secondary"
                    data-test="name-customer"
                    @click="openNaming"
                    >{{ $t('product:idea.name_customer') }}</Button
                >
                <template v-if="inside?.mails.length">
                    <h3 class="font-medium">{{ $t('product:idea.mails') }}</h3>
                    <ul class="space-y-2">
                        <li v-for="(m, i) in inside.mails" :key="i">
                            <bdi>{{ m.to }}</bdi>
                            <span class="block text-muted-foreground"
                                ><bdi>{{ formatDateTime(m.at) }}</bdi
                                >,
                                {{ $t(`product:idea.mail.${m.status}`) }}</span
                            >
                        </li>
                    </ul>
                </template>
            </aside>
        </div>

        <ChangeList :changes="history" kind="idea" />

        <IdeaDialog
            v-if="may.change"
            v-model:open="editing"
            :product-id="product.id"
            :idea="idea"
            :customers="[]"
        />
        <WorkDialog
            v-if="may.manage"
            v-model:open="making"
            :product-id="product.id"
            :idea="idea"
            :projects="projects"
            :plan="may.plan"
        />
        <FormDialog
            v-model:open="linking"
            :title="$t('product:idea.link')"
            :save="$t('core:common.save')"
            :processing="there.processing"
            @submit="link"
        >
            <TaskPicker
                v-if="linking"
                v-model="picked"
                class="sm:col-span-2"
                :product-id="product.id"
                :error="(there.errors as Errors).task_id"
            />
            <label
                v-if="['new', 'considered'].includes(idea.state)"
                class="flex items-center gap-2 text-sm sm:col-span-2"
                ><Checkbox
                    :model-value="there.plan"
                    @update:model-value="there.plan = $event === true"
                />{{ $t('product:idea.plan') }}</label
            >
        </FormDialog>
        <DecideDialog
            v-if="may.manage"
            v-model:open="deciding"
            :product-id="product.id"
            :idea="idea"
            :note="inside?.internal_note ?? null"
            :notes="notes"
            :hidden="may.customers ? 0 : idea.customers"
        />
        <FormDialog
            v-model:open="naming"
            :title="$t('product:idea.name_customer')"
            :description="$t('product:idea.name_hint')"
            :save="$t('core:common.save')"
            :processing="who.processing"
            @submit="name"
        >
            <AskedBy
                v-model:company="who.company_id"
                v-model:contact="who.contact_id"
                :product-id="product.id"
                :customers="customers"
                :errors="who.errors as Errors"
            />
        </FormDialog>
    </div>
</template>
