<!--
    Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
    Proprietary. Not part of the Community Edition.
-->
<script setup lang="ts">
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { Sparkles } from '@lucide/vue';
import { computed, ref } from 'vue';
import NotesController from '@/actions/Modules/Product/Http/NotesController';
import ProductController from '@/actions/Modules/Product/Http/ProductController';
import ReleaseController from '@/actions/Modules/Product/Http/ReleaseController';
import InputError from '@/components/InputError.vue';
import SelectField from '@/components/SelectField.vue';
import TextareaField from '@/components/TextareaField.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/i18n/formats';
import { t } from '@/i18n/strings';
import { languageName } from '@/lib/names';
import { requestJson } from '@/lib/requestJson';
import ProductHead from '../components/ProductHead.vue';
import type { Errors, Heading } from '../types';

type Texts = Record<string, string>;

const props = defineProps<{
    product: Heading;
    release: { id: string; label: string; state: string };
    versions: { version: number; texts: Texts; published_at: string }[];
    languages: string[];
    draft: { texts: Texts; tasks: string[]; saved_at: string } | null;
    /** Finished tasks that are in no notes yet, as text in each language. */
    offer: { tasks: string[]; count: number; texts: Texts } | null;
    may: { manage: boolean; ai: boolean };
}>();

defineOptions({
    layout: (page: {
        product: Heading;
        release: { id: string; label: string };
    }) => ({
        breadcrumbs: [
            { title: t('product:title'), href: ProductController.index() },
            {
                title: page.product.name,
                href: ProductController.overview(page.product.id),
            },
            {
                title: page.release.label,
                href: ReleaseController.release([
                    page.product.id,
                    page.release.id,
                ]),
            },
            { title: t('product:notes.title') },
        ],
    }),
});

const locale = computed(() => String(usePage().props.locale ?? 'bs'));
const nameOf = (code: string) => languageName(code, locale.value);
const at = computed((): [string, string] => [
    props.product.id,
    props.release.id,
]);
const editable = computed(
    () =>
        props.may.manage &&
        props.product.state === 'active' &&
        props.release.state !== 'dropped',
);

const start = (): Texts => ({
    ...Object.fromEntries(props.languages.map((l) => [l, ''])),
    // A correction begins with what is published.
    ...(props.draft?.texts ?? props.versions[0]?.texts ?? {}),
});
const language = ref(props.languages[0]);
/** Which draft the text here comes from: another one that was saved since is not overwritten. */
let known = props.draft?.saved_at ?? null;
const form = useForm({
    texts: start(),
    tasks: [] as string[],
    saved_at: null as string | null,
});
const publishing = useForm({ partly: false });
const empty = computed(() =>
    Object.values(form.texts).every((x) => !x?.trim()),
);
const offered = ref(false);
const missing = computed(() =>
    props.languages.filter((l) => !form.texts[l]?.trim()),
);

/** An empty text is filled; one that somebody wrote stays, and what is new stands beside it. */
function makeDraft(): void {
    if (!props.offer) {
        return;
    }

    if (empty.value) {
        form.texts = { ...props.offer.texts };
        form.tasks = [...props.offer.tasks];
    } else {
        offered.value = true;
    }
}

function takeOffer(): void {
    if (props.offer) {
        for (const l of props.languages) {
            // A language nobody wrote in stays empty: its text would be only the new lines.
            if (form.texts[l]?.trim() || l === language.value) {
                form.texts[l] = [form.texts[l], props.offer.texts[l]]
                    .filter(Boolean)
                    .join('\n\n');
            }
        }

        form.tasks = [...props.offer.tasks];
        offered.value = false;
    }
}

function save(then?: () => void): void {
    form.saved_at = known;
    form.put(NotesController.save.url(at.value), {
        preserveScroll: true,
        onSuccess: () => {
            form.tasks = [];
            known = props.draft?.saved_at ?? null;
            then?.();
        },
    });
}

function publish(partly: boolean): void {
    save(() => {
        publishing.partly = partly;
        publishing.post(NotesController.publish.url(at.value), {
            preserveScroll: true,
            onSuccess: () => (known = props.draft?.saved_at ?? null),
        });
    });
}

const asking = ref(false);
const proposal = ref('');
const failed = ref('');

async function ask(): Promise<void> {
    asking.value = true;
    failed.value = '';
    const answer = await requestJson<{ text: string }>(
        'POST',
        NotesController.propose.url(at.value),
        { text: form.texts[language.value], language: language.value },
    );
    asking.value = false;

    if (answer.ok) {
        proposal.value = answer.data.text;
    } else {
        failed.value = answer.message ?? t('product:notes.failed');
    }
}

function takeProposal(): void {
    form.texts[language.value] = proposal.value;
    proposal.value = '';
}

const chosen = ref(props.versions[0]?.version ?? 0);
const shown = computed(() =>
    props.versions.find((v) => v.version === Number(chosen.value)),
);
const reading = ref(
    props.versions[0]?.texts[locale.value]
        ? locale.value
        : Object.keys(props.versions[0]?.texts ?? {})[0],
);

router.on('success', () => {
    // After publishing the new version is the one that is shown.
    chosen.value = props.versions[0]?.version ?? 0;
    reading.value = props.versions[0]?.texts[reading.value ?? '']
        ? reading.value
        : Object.keys(props.versions[0]?.texts ?? {})[0];
});
</script>

<template>
    <Head :title="`${$t('product:notes.title')}: ${release.label}`" />

    <div class="space-y-6 px-4 py-6">
        <ProductHead :product="product" current="releases" />
        <h2 class="text-xl">
            {{ $t('product:notes.of', { name: release.label }) }}
        </h2>

        <section
            v-if="editable"
            class="space-y-4 rounded-card border bg-card p-5"
            :aria-label="$t('product:notes.draft')"
        >
            <div class="flex flex-wrap items-end justify-between gap-3">
                <SelectField
                    v-model="language"
                    class="w-56"
                    name="language"
                    :label="$t('product:notes.language')"
                    :errors="{}"
                    :options="
                        languages.map((l) => ({
                            value: l,
                            text: form.texts[l]?.trim()
                                ? nameOf(l)
                                : $t('product:notes.no_text', {
                                      name: nameOf(l),
                                  }),
                        }))
                    "
                />
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-if="offer?.count"
                        variant="secondary"
                        data-test="make-draft"
                        @click="makeDraft"
                        >{{
                            $t('product:notes.make', { n: offer.count })
                        }}</Button
                    >
                    <Button
                        v-if="may.ai && form.texts[language]?.trim()"
                        variant="secondary"
                        :disabled="asking"
                        data-test="ask-ai"
                        @click="ask"
                        ><Sparkles aria-hidden="true" />{{
                            $t('product:notes.ask')
                        }}</Button
                    >
                </div>
            </div>
            <p
                v-if="empty && !offer?.count"
                class="text-sm text-muted-foreground"
            >
                {{ $t('product:notes.nothing_done') }}
            </p>

            <p class="text-sm text-muted-foreground">
                {{ $t('product:notes.check') }}
            </p>
            <div
                class="grid gap-4"
                :class="(offered || proposal) && 'lg:grid-cols-2'"
            >
                <TextareaField
                    v-model="form.texts[language]"
                    :name="`texts.${language}`"
                    :label="$t('product:notes.text')"
                    :errors="form.errors as Errors"
                    :rows="14"
                    :maxlength="20000"
                />
                <div
                    v-if="offered && offer"
                    class="space-y-3 rounded-lg border bg-muted/40 p-4 text-sm"
                    role="region"
                    :aria-label="$t('product:notes.offered')"
                    data-test="offered"
                >
                    <h3 class="font-medium">
                        {{ $t('product:notes.offered') }}
                    </h3>
                    <p class="whitespace-pre-line" dir="auto">
                        {{ offer.texts[language] }}
                    </p>
                    <Button size="sm" @click="takeOffer">{{
                        $t('product:notes.add')
                    }}</Button>
                    <Button
                        size="sm"
                        variant="ghost"
                        @click="offered = false"
                        >{{ $t('core:common.cancel') }}</Button
                    >
                </div>
                <div
                    v-if="proposal"
                    class="space-y-3 rounded-lg border bg-muted/40 p-4 text-sm"
                    role="region"
                    :aria-label="$t('product:notes.proposal')"
                >
                    <h3 class="font-medium">
                        {{ $t('product:notes.proposal') }}
                    </h3>
                    <p class="whitespace-pre-line" dir="auto">{{ proposal }}</p>
                    <Button size="sm" @click="takeProposal">{{
                        $t('product:notes.use')
                    }}</Button>
                    <Button size="sm" variant="ghost" @click="proposal = ''">{{
                        $t('core:common.cancel')
                    }}</Button>
                </div>
            </div>
            <InputError :message="failed" />
            <InputError :message="(form.errors as Errors).texts" />
            <InputError
                :message="
                    (publishing.errors as Errors).texts ??
                    ((publishing.errors as Errors).partly && missing.length
                        ? $t('product:errors.notes_missing', {
                              languages: missing.map(nameOf).join(', '),
                          })
                        : undefined)
                "
            />

            <div class="flex flex-wrap items-center gap-2">
                <Button
                    variant="secondary"
                    :disabled="form.processing"
                    data-test="save-notes"
                    @click="save()"
                    >{{ $t('product:notes.save') }}</Button
                >
                <Button
                    :disabled="
                        empty || form.processing || publishing.processing
                    "
                    data-test="publish-notes"
                    @click="publish(false)"
                    >{{ $t('product:notes.publish') }}</Button
                >
                <Button
                    v-if="
                        (publishing.errors as Errors).partly && missing.length
                    "
                    variant="secondary"
                    data-test="publish-partly"
                    @click="publish(true)"
                    >{{ $t('product:notes.publish_partly') }}</Button
                >
                <span v-if="draft" class="text-sm text-muted-foreground"
                    ><bdi>{{
                        $t('product:notes.saved', {
                            at: formatDateTime(draft.saved_at),
                        })
                    }}</bdi></span
                >
            </div>
        </section>

        <section
            class="space-y-3"
            :aria-label="$t('product:notes.published')"
            data-test="published"
        >
            <h3 class="font-medium">{{ $t('product:notes.published') }}</h3>
            <p v-if="!shown" class="text-sm text-muted-foreground">
                {{ $t('product:notes.none') }}
            </p>
            <template v-else>
                <div class="flex flex-wrap gap-3">
                    <SelectField
                        class="w-56"
                        name="version"
                        :model-value="String(chosen)"
                        :label="$t('product:notes.version')"
                        :errors="{}"
                        :options="
                            versions.map((v) => ({
                                value: String(v.version),
                                text: $t('product:notes.version_of', {
                                    n: v.version,
                                    at: formatDateTime(v.published_at),
                                }),
                            }))
                        "
                        @update:model-value="chosen = Number($event)"
                    />
                    <SelectField
                        v-if="Object.keys(shown.texts).length > 1"
                        class="w-44"
                        name="reading"
                        :model-value="reading ?? ''"
                        :label="$t('product:notes.language')"
                        :errors="{}"
                        :options="
                            Object.keys(shown.texts).map((l) => ({
                                value: l,
                                text: nameOf(l),
                            }))
                        "
                        @update:model-value="reading = String($event)"
                    />
                </div>
                <article
                    class="max-w-3xl rounded-card border bg-card p-5 whitespace-pre-line"
                    :lang="reading"
                    dir="auto"
                >
                    {{
                        shown.texts[reading ?? ''] ??
                        Object.values(shown.texts)[0]
                    }}
                </article>
            </template>
        </section>
    </div>
</template>
