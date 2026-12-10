<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    Camera,
    CircleCheck,
    CircleX,
    LoaderCircle,
    Minus,
    RotateCcw,
    SendHorizontal,
    Sparkles,
    SquarePen,
    X,
} from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import {
    agent,
    draftAction,
    refresh,
    send,
    setOpen,
    shrink,
    startNew,
} from '@/lib/agent';
import type { AgentDraft, AgentLine } from '@/lib/agent';
import { ask } from '@/lib/dialog';
import { t } from '@/lib/i18n';
import { day, qty, taka } from '@/lib/khamar';

/**
 * The AI button at the bottom right of every page and its chat, like a site chat box: tap to
 * open, "–" to make it small again (the chat and an answer on its way keep going). The person
 * writes (or speaks with the phone keyboard's mic) or sends photos of memos; the assistant
 * answers and shows slips, and nothing is booked until "ঠিক আছে, রাখুন" is tapped here.
 */
const text = ref('');
const photos = ref<{ file: File; url: string }[]>([]);
const list = ref<HTMLElement | null>(null);
const box = ref<HTMLTextAreaElement | null>(null);
const picker = ref<HTMLInputElement | null>(null);

const MAX_PHOTOS = 4;

const canSend = computed(
    () =>
        !agent.sending &&
        !agent.waiting &&
        (text.value.trim() !== '' || photos.value.length > 0),
);

/** Slips carry taka; the app's formatter wants poisha. */
function money(value?: number): string {
    return value === undefined ? '' : taka(Math.round(value * 100));
}

function lineAmount(line: AgentLine): number | undefined {
    return line.debit ?? line.credit;
}

/**
 * A slip shows what the money was for with its amounts (the debit side; the credit side for an
 * income), and where it came from or went into as one short line, so one payment never reads
 * like two.
 */
function mainSide(draft: AgentDraft): 'debit' | 'credit' {
    return draft.preview.type === 'income' ? 'credit' : 'debit';
}

function mainLines(draft: AgentDraft): AgentLine[] {
    const side = mainSide(draft);

    return (draft.preview.lines ?? []).filter((l) => l[side] !== undefined);
}

function otherSide(draft: AgentDraft): string {
    const side = mainSide(draft) === 'debit' ? 'credit' : 'debit';
    const names = (draft.preview.lines ?? [])
        .filter((l) => l[side] !== undefined)
        .map((l) => plainAccount(l.account));

    if (!names.length) {
        return '';
    }

    return (
        (side === 'credit' ? t('থেকে') : t('জমা')) +
        ': ' +
        [...new Set(names)].join(', ')
    );
}

/** "1100 · নগদ ক্যাশ" → "নগদ ক্যাশ": the code means little on a slip. */
function plainAccount(account?: string): string {
    return (account ?? '').replace(/^\S+\s·\s/, '');
}

function statusLabel(draft: AgentDraft): string {
    return (
        {
            saved: t('হয়ে গেছে'),
            discarded: t('বাদ দেওয়া হয়েছে'),
            undone: t('ফিরিয়ে নেওয়া হয়েছে'),
            expired: t('সময় পার হয়ে গেছে'),
            pending: '',
        }[draft.status] ?? ''
    );
}

async function scrollDown(): Promise<void> {
    await nextTick();
    list.value?.scrollTo({ top: list.value.scrollHeight });
}

function grow(): void {
    const el = box.value;

    if (el) {
        el.style.height = 'auto';
        el.style.height = `${Math.min(el.scrollHeight, 140)}px`;
    }
}

async function submit(): Promise<void> {
    if (!canSend.value) {
        return;
    }

    const files = photos.value.map((p) => p.file);
    const taken = await send(text.value.trim(), files);

    if (taken) {
        text.value = '';
        photos.value.forEach((p) => URL.revokeObjectURL(p.url));
        photos.value = [];
        await nextTick();
        grow();
    }
}

function onKey(event: KeyboardEvent): void {
    // Enter is always a new line, so a message can have several lines (the owner, 10 Dec); the arrow sends.
    // On a computer Ctrl+Enter (Cmd+Enter on a Mac) sends too.
    if (event.key === 'Enter' && (event.ctrlKey || event.metaKey)) {
        event.preventDefault();
        void submit();
    }
}

async function choose(choice: string): Promise<void> {
    if (agent.sending || agent.waiting) {
        return;
    }

    await send(choice, []);
}

async function addPhotos(event: Event): Promise<void> {
    const input = event.target as HTMLInputElement;
    const files = Array.from(input.files ?? []).slice(
        0,
        MAX_PHOTOS - photos.value.length,
    );

    for (const file of files) {
        const small = await shrink(file);
        photos.value.push({ file: small, url: URL.createObjectURL(small) });
    }

    input.value = '';
}

function removePhoto(index: number): void {
    URL.revokeObjectURL(photos.value[index].url);
    photos.value.splice(index, 1);
}

async function undo(draft: AgentDraft): Promise<void> {
    const yes = await ask.confirm({
        title: t('এই এন্ট্রি ফিরিয়ে নেবেন?'),
        body: t(
            'খাতা থেকে মুছে যাবে না: একটি উল্টো এন্ট্রি দিয়ে বাতিল হবে, দুটোই খাতায় দেখা যাবে।',
        ),
        confirmText: t('হ্যাঁ, ফিরিয়ে নিন'),
        danger: true,
    });

    if (yes) {
        await draftAction(draft, 'undo');
    }
}

async function fresh(): Promise<void> {
    const yes = await ask.confirm({
        title: t('নতুন কথা শুরু করবেন?'),
        body: t(
            'আগের কথা মোমো আর মনে রাখবে না। রাখা এন্ট্রিগুলো খাতায় যেমন আছে তেমনই থাকবে।',
        ),
        confirmText: t('নতুন কথা'),
    });

    if (yes) {
        await startNew();
    }
}

// The chat opens with the cursor in the box, ready to write (the owner, 10 Dec: "focus kore dao").
watch(
    () => agent.open,
    async (open) => {
        if (open) {
            await nextTick();
            box.value?.focus();
        }
    },
    { immediate: true },
);

watch(
    () => [agent.messages.length, agent.waiting, agent.open],
    () => {
        if (agent.open) {
            void scrollDown();
        }
    },
);

/** A watch line is "title — detail (/page)". */
function watchLines(
    text: string,
): { title: string; detail: string; href: string }[] {
    return text.split('\n').map((line) => {
        const m = line.match(/^(.*?) — (.*) \((\/[^)]*)\)$/);

        return m
            ? { title: m[1], detail: m[2], href: m[3] }
            : { title: line, detail: '', href: '/dashboard' };
    });
}

/**
 * The words with their web addresses made links (the owner, 10 Dec: "url gulo click able na"): the app's own pages
 * open here, other sites in a new tab, shown short.
 */
type Piece = { label: string; href?: string; internal?: boolean };

function pieces(text: string): Piece[] {
    const out: Piece[] = [];
    const re =
        /(https?:\/\/[^\s<>()"']+[^\s<>()"'.,;:!?।])|((?<![\w/.])\/[a-z][\w\-/]*(?:\?[\w=&%\-]*)?)/gi;
    let last = 0;

    for (const m of text.matchAll(re)) {
        const at = m.index ?? 0;
        out.push({ label: text.slice(last, at) });

        if (m[1]) {
            const url = new URL(m[1]);
            const own = url.origin === location.origin;
            out.push(
                own
                    ? {
                          label: url.pathname + url.search,
                          href: url.pathname + url.search,
                          internal: true,
                      }
                    : {
                          label:
                              url.host + (url.pathname.length > 1 ? '/…' : ''),
                          href: m[1],
                      },
            );
        } else {
            out.push({ label: m[2], href: m[2], internal: true });
        }

        last = at + m[0].length;
    }

    out.push({ label: text.slice(last) });

    return out.filter((p) => p.label !== '');
}

onMounted(() => {
    // A notification opens the chat (/dashboard?agent=1); a work notification asks about its thing at once (&watch=).
    const params = new URLSearchParams(location.search);

    if (params.get('agent') === '1') {
        setOpen(true);
        const watch = params.get('watch');
        params.delete('agent');
        params.delete('watch');
        history.replaceState(
            history.state,
            '',
            location.pathname + (params.toString() ? `?${params}` : ''),
        );

        if (watch && /^[a-f0-9]{12}$/.test(watch)) {
            void refresh().then(() => send('', [], watch));
        }
    }

    if (agent.open || !agent.loaded) {
        void refresh();
    }
});
</script>

<template>
    <!-- The button: bottom right, above the phone's tab bar. -->
    <button
        v-if="!agent.open"
        type="button"
        class="agent-fab fixed right-4 z-40 flex items-center gap-2 md:right-6"
        :aria-label="t('মোমো খুলুন')"
        @click="setOpen(true)"
    >
        <span
            class="rounded-full bg-sidebar px-2.5 py-1 text-xs font-medium text-sidebar-foreground shadow"
            >{{ t('মোমো') }}</span
        >
        <span
            class="relative flex size-13 items-center justify-center rounded-full bg-primary text-primary-foreground shadow-lg ring-4 ring-background transition-transform active:scale-95"
        >
            <Sparkles class="size-6" />
            <span
                v-if="agent.unread || agent.waiting"
                :class="[
                    'absolute -top-0.5 -right-0.5 size-3.5 rounded-full ring-2 ring-background',
                    agent.unread
                        ? 'bg-destructive'
                        : 'animate-pulse bg-turmeric',
                ]"
            />
        </span>
    </button>

    <!-- The chat window. -->
    <section
        v-else
        class="agent-panel fixed z-50 flex flex-col overflow-hidden border border-border bg-card text-card-foreground shadow-2xl"
        role="dialog"
        :aria-label="t('মোমো')"
    >
        <header
            class="flex items-center gap-2 bg-sidebar px-3 py-2.5 text-sidebar-foreground"
        >
            <span
                class="flex size-8 items-center justify-center rounded-full bg-primary text-primary-foreground"
                ><Sparkles class="size-4"
            /></span>
            <div class="min-w-0 flex-1 leading-tight">
                <p class="font-display text-base">{{ t('মোমো') }}</p>
                <p class="truncate text-[11px] opacity-75">
                    {{ t('হিসাব সহকারী · আপনার নামে, আপনার অনুমতিতে') }}
                </p>
            </div>
            <button
                type="button"
                class="head-btn"
                :aria-label="t('নতুন কথা শুরু')"
                @click="fresh"
            >
                <SquarePen class="size-4" />
                <span>{{ t('নতুন কথা') }}</span>
            </button>
            <button
                type="button"
                class="head-btn mini-btn"
                :title="t('চ্যাট ছোট করুন: নিচের বোতামে থাকবে, কাজ চলবে')"
                @click="setOpen(false)"
            >
                <Minus class="size-4" />
                <span>{{ t('ছোট করুন') }}</span>
            </button>
        </header>

        <p
            v-if="agent.loaded && !agent.connected"
            class="border-b border-border bg-accent px-3 py-2 text-xs text-accent-foreground"
        >
            {{
                t(
                    'মোমো এখনো Klok-এর সাথে যুক্ত হয়নি, তাই উত্তর আসবে না। অ্যাডমিন: সার্ভারের .env-এ KLOK_APP_URL ও KLOK_APP_KEY দিন (Klok-এ klok app key add khamar)।',
                )
            }}
        </p>

        <div
            ref="list"
            class="agent-list flex-1 space-y-2.5 overflow-y-auto px-3 py-3"
        >
            <div
                v-if="agent.loaded && agent.messages.length === 0"
                class="rounded-xl bg-muted px-3 py-3 text-sm text-muted-foreground"
            >
                <p class="mb-1 font-medium text-foreground">
                    {{ t('কী হলো লিখুন, বলুন বা মেমোর ছবি দিন।') }}
                </p>
                <p>
                    {{
                        t(
                            'যেমন: “aj 3 bosta vushi kinlam 4,200 taka nogod”, “Mithu ke 2,000 dilam”, “ei mashe khabar e koto gelo?”। মোমো আগে একটি স্লিপ দেখাবে; আপনি “রাখুন” চাপলে তবেই খাতায় উঠবে।',
                        )
                    }}
                </p>
            </div>

            <template v-for="m in agent.messages" :key="m.id">
                <div
                    v-if="m.role === 'note'"
                    class="mx-auto max-w-[90%] text-center text-xs text-muted-foreground"
                >
                    {{ m.text }}
                </div>

                <!-- The morning look over the farm (FarmWatch): each line opens its page. -->
                <article
                    v-else-if="m.role === 'watch'"
                    class="watch rounded-xl border border-border bg-background px-3 py-2.5 text-sm"
                >
                    <p class="mb-1 text-xs font-medium text-muted-foreground">
                        {{ t('আজ খেয়াল রাখুন') }}
                    </p>
                    <ul class="space-y-1.5">
                        <li v-for="(w, wi) in watchLines(m.text)" :key="wi">
                            <Link
                                :href="w.href"
                                class="block rounded-md hover:bg-muted"
                                @click="setOpen(false)"
                            >
                                <span class="font-medium">{{ w.title }}</span>
                                <span
                                    v-if="w.detail"
                                    class="block text-xs text-muted-foreground"
                                    >{{ w.detail }}</span
                                >
                            </Link>
                        </li>
                    </ul>
                </article>

                <div
                    v-else
                    :class="[
                        'flex flex-col gap-1.5',
                        m.role === 'user' ? 'items-end' : 'items-start',
                    ]"
                >
                    <div v-if="m.images.length" class="flex flex-wrap gap-1.5">
                        <a
                            v-for="(src, i) in m.images"
                            :key="src"
                            :href="src"
                            target="_blank"
                            rel="noopener"
                            class="block size-20 overflow-hidden rounded-lg border border-border"
                            ><img
                                :src="src"
                                :alt="t('ছবি :n', { n: i + 1 })"
                                class="size-full object-cover"
                        /></a>
                    </div>
                    <p
                        v-if="m.text"
                        :class="[
                            'max-w-[88%] rounded-2xl px-3 py-2 text-sm whitespace-pre-line',
                            m.role === 'user'
                                ? 'rounded-br-md bg-primary text-primary-foreground'
                                : 'rounded-bl-md bg-muted',
                        ]"
                    >
                        <template v-for="(part, pi) in pieces(m.text)" :key="pi"
                            ><Link
                                v-if="part.internal"
                                :href="part.href"
                                class="font-medium underline underline-offset-2"
                                >{{ part.label }}</Link
                            ><a
                                v-else-if="part.href"
                                :href="part.href"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-medium underline underline-offset-2"
                                >{{ part.label }}</a
                            ><template v-else>{{
                                part.label
                            }}</template></template
                        >
                    </p>

                    <div
                        v-if="
                            m.choices.length &&
                            m.id === agent.messages.at(-1)?.id
                        "
                        class="flex flex-wrap gap-1.5"
                    >
                        <button
                            v-for="c in m.choices"
                            :key="c"
                            type="button"
                            class="rounded-full border border-primary px-3 py-1.5 text-sm font-medium text-primary hover:bg-primary/10 disabled:opacity-50"
                            :disabled="agent.waiting || agent.sending"
                            @click="choose(c)"
                        >
                            {{ c }}
                        </button>
                    </div>

                    <!-- Slips -->
                    <template v-for="id in m.drafts" :key="id">
                        <article
                            v-if="agent.drafts[id]"
                            :class="[
                                'slip w-full rounded-xl border border-border bg-background px-3 py-2.5 text-sm',
                                `is-${agent.drafts[id].status}`,
                            ]"
                        >
                            <header
                                class="mb-1 flex items-baseline justify-between gap-2"
                            >
                                <p
                                    class="flex items-center gap-1 text-xs font-medium text-muted-foreground"
                                >
                                    <CircleCheck
                                        v-if="
                                            agent.drafts[id].status === 'saved'
                                        "
                                        class="size-4 shrink-0 text-income"
                                    />
                                    <CircleX
                                        v-else-if="
                                            agent.drafts[id].status !==
                                            'pending'
                                        "
                                        class="size-4 shrink-0 text-destructive"
                                    />
                                    <span
                                        :class="{
                                            'font-semibold text-income':
                                                agent.drafts[id].status ===
                                                'saved',
                                            'font-semibold text-destructive': ![
                                                'saved',
                                                'pending',
                                            ].includes(agent.drafts[id].status),
                                        }"
                                        >{{
                                            agent.drafts[id].status ===
                                            'pending'
                                                ? t('রাখার আগে দেখুন')
                                                : statusLabel(agent.drafts[id])
                                        }}</span
                                    >
                                    ·
                                    {{ agent.drafts[id].title ?? t('এন্ট্রি') }}
                                    <span
                                        v-if="agent.drafts[id].result?.number"
                                        class="font-semibold text-foreground"
                                        >·
                                        {{
                                            agent.drafts[id].result?.number
                                        }}</span
                                    >
                                </p>
                                <span
                                    v-if="agent.drafts[id].status !== 'pending'"
                                    class="rounded bg-turmeric/30 px-1.5 text-[10px] font-semibold"
                                    >{{ t('মোমো দিয়ে') }}</span
                                >
                            </header>

                            <p
                                v-if="agent.drafts[id].preview.description"
                                class="font-medium"
                            >
                                {{ agent.drafts[id].preview.description }}
                            </p>
                            <p
                                v-if="agent.drafts[id].preview.message"
                                class="text-sm"
                            >
                                {{
                                    agent.drafts[id].status === 'pending'
                                        ? t('রাখলে: :m', {
                                              m: agent.drafts[id].preview
                                                  .message as string,
                                          })
                                        : agent.drafts[id].preview.message
                                }}
                            </p>
                            <ul class="my-1 space-y-0.5">
                                <li
                                    v-for="(line, li) in mainLines(
                                        agent.drafts[id],
                                    )"
                                    :key="li"
                                    class="flex justify-between gap-3"
                                >
                                    <span class="min-w-0"
                                        >{{ plainAccount(line.account)
                                        }}<span
                                            v-if="line.cost_center"
                                            class="text-muted-foreground"
                                        >
                                            · {{ line.cost_center }}</span
                                        ><span
                                            v-if="line.memo"
                                            class="block text-xs text-muted-foreground"
                                            >{{ line.memo }}</span
                                        ></span
                                    >
                                    <span
                                        class="shrink-0 font-semibold whitespace-nowrap tabular-nums"
                                        >{{ money(lineAmount(line)) }}</span
                                    >
                                </li>
                            </ul>
                            <p class="text-xs text-muted-foreground">
                                <span v-if="agent.drafts[id].preview.date">{{
                                    day(agent.drafts[id].preview.date)
                                }}</span>
                                <span v-if="otherSide(agent.drafts[id])">
                                    · {{ otherSide(agent.drafts[id]) }}</span
                                >
                                <span v-if="agent.drafts[id].preview.party">
                                    · {{ agent.drafts[id].preview.party }}</span
                                >
                                <span
                                    v-if="agent.drafts[id].preview.item?.after"
                                >
                                    · {{ t('স্টক') }}:
                                    {{
                                        qty(
                                            agent.drafts[id].preview.item
                                                ?.before?.qty,
                                        )
                                    }}
                                    →
                                    {{
                                        qty(
                                            agent.drafts[id].preview.item?.after
                                                ?.qty,
                                            agent.drafts[id].preview.item?.unit,
                                        )
                                    }}</span
                                >
                                <span v-if="agent.drafts[id].preview.cancels">
                                    ·
                                    {{
                                        t(':number উল্টো এন্ট্রিতে বাতিল হবে', {
                                            number: agent.drafts[id].preview
                                                .cancels,
                                        })
                                    }}</span
                                >
                            </p>

                            <div
                                v-if="agent.drafts[id].status === 'pending'"
                                class="mt-2 flex gap-2"
                            >
                                <button
                                    type="button"
                                    class="slip-btn flex-1 bg-primary text-primary-foreground"
                                    :disabled="agent.busyDraft === id"
                                    @click="
                                        draftAction(agent.drafts[id], 'confirm')
                                    "
                                >
                                    <LoaderCircle
                                        v-if="agent.busyDraft === id"
                                        class="size-4 animate-spin"
                                    />
                                    {{ t('ঠিক আছে, রাখুন') }}
                                </button>
                                <button
                                    type="button"
                                    class="slip-btn border border-border"
                                    :disabled="agent.busyDraft === id"
                                    @click="
                                        draftAction(agent.drafts[id], 'discard')
                                    "
                                >
                                    <X class="size-4" />{{ t('বাদ দিন') }}
                                </button>
                            </div>
                            <p
                                v-if="agent.drafts[id].status === 'pending'"
                                class="mt-1.5 text-[11px] text-muted-foreground"
                            >
                                {{ t('বদলাতে চাইলে নিচে লিখুন কী বদলাবে।') }}
                            </p>

                            <div
                                v-if="agent.drafts[id].status === 'saved'"
                                class="mt-2 flex gap-2"
                            >
                                <Link
                                    v-if="agent.drafts[id].link"
                                    :href="agent.drafts[id].link as string"
                                    class="slip-btn flex-1 border border-border"
                                    >{{ t('খাতায় দেখুন') }}</Link
                                >
                                <button
                                    v-if="agent.drafts[id].can_undo"
                                    type="button"
                                    class="slip-btn flex-1 border border-destructive/60 text-destructive"
                                    :disabled="agent.busyDraft === id"
                                    @click="undo(agent.drafts[id])"
                                >
                                    <RotateCcw class="size-4" />{{
                                        t('ফিরিয়ে নিন')
                                    }}
                                </button>
                            </div>
                        </article>
                    </template>
                </div>
            </template>

            <div
                v-if="agent.waiting"
                class="flex items-center gap-2 text-sm text-muted-foreground"
            >
                <LoaderCircle class="size-4 animate-spin" />
                {{ t('মোমো দেখছে…') }}
            </div>
        </div>

        <footer class="border-t border-border bg-card px-2.5 pt-2 pb-2.5">
            <div v-if="photos.length" class="mb-2 flex gap-1.5">
                <div
                    v-for="(p, i) in photos"
                    :key="p.url"
                    class="relative size-14 overflow-hidden rounded-lg border border-border"
                >
                    <img :src="p.url" alt="" class="size-full object-cover" />
                    <button
                        type="button"
                        class="absolute top-0.5 right-0.5 flex size-5 items-center justify-center rounded-full bg-black/60 text-white"
                        :aria-label="t('ছবি সরান')"
                        @click="removePhoto(i)"
                    >
                        <X class="size-3" />
                    </button>
                </div>
            </div>
            <div class="flex items-end gap-1.5">
                <button
                    type="button"
                    class="flex size-10 shrink-0 items-center justify-center rounded-full bg-muted text-foreground disabled:opacity-50"
                    :aria-label="t('মেমো বা রসিদের ছবি দিন')"
                    :title="t('মেমো বা রসিদের ছবি দিন')"
                    :disabled="photos.length >= MAX_PHOTOS"
                    @click="picker?.click()"
                >
                    <Camera class="size-5" />
                </button>
                <input
                    ref="picker"
                    type="file"
                    accept="image/*"
                    multiple
                    class="hidden"
                    @change="addPhotos"
                />
                <textarea
                    ref="box"
                    v-model="text"
                    rows="1"
                    maxlength="2000"
                    class="min-h-10 flex-1 resize-none rounded-2xl border border-input bg-background px-3 py-2 text-base leading-snug outline-none focus:border-ring focus:ring-2 focus:ring-ring/30"
                    :placeholder="t('কী হলো লিখুন…')"
                    @input="grow"
                    @keydown="onKey"
                />
                <button
                    type="button"
                    class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary text-primary-foreground disabled:opacity-40"
                    :aria-label="t('পাঠান')"
                    :disabled="!canSend"
                    @click="submit"
                >
                    <LoaderCircle
                        v-if="agent.sending"
                        class="size-5 animate-spin"
                    />
                    <SendHorizontal v-else class="size-5" />
                </button>
            </div>
            <p class="mt-1 px-1 text-[11px] text-muted-foreground">
                {{
                    t(
                        'Enter চাপলে নতুন লাইন হয়; পাঠাতে তীর চাপুন। বলতে চাইলে কিবোর্ডের মাইক। “রাখুন” না চাপা পর্যন্ত কিছুই খাতায় ওঠে না।',
                    )
                }}
            </p>
        </footer>
    </section>
</template>

<style scoped>
@reference '../../css/app.css';

.agent-fab {
    bottom: calc(5.25rem + env(safe-area-inset-bottom));
}

.agent-panel {
    inset: 8vh 0 0 0;
    border-radius: 1.25rem 1.25rem 0 0;
    padding-bottom: env(safe-area-inset-bottom);
}

@media (min-width: 768px) {
    .agent-fab {
        bottom: 1.5rem;
    }

    .agent-panel {
        inset: auto 1.5rem 1.5rem auto;
        width: 400px;
        height: min(640px, calc(100vh - 3rem));
        border-radius: 1.25rem;
        padding-bottom: 0;
    }
}

.mini-btn {
    @apply bg-sidebar-accent font-semibold text-sidebar-accent-foreground ring-1 ring-sidebar-border;
}

.head-btn {
    @apply flex h-9 min-w-9 items-center justify-center gap-1 rounded-lg px-2 text-xs hover:bg-sidebar-accent focus-visible:ring-2 focus-visible:ring-sidebar-ring focus-visible:outline-none;
}

.slip {
    border-left: 4px solid var(--turmeric);
}

.watch {
    border-left: 4px solid var(--clay);
}

.slip.is-saved {
    border-left-color: var(--income);
    background: color-mix(in oklab, var(--income) 9%, var(--background));
}

.slip.is-discarded,
.slip.is-undone,
.slip.is-expired {
    border-left-color: var(--destructive);
    background: color-mix(in oklab, var(--destructive) 7%, var(--background));
}

.slip-btn {
    @apply flex min-h-10 items-center justify-center gap-1.5 rounded-lg px-3 text-sm font-semibold disabled:opacity-60;
}
</style>
