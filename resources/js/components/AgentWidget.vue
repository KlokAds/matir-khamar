<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    Camera,
    ChevronDown,
    CircleCheck,
    CircleX,
    LoaderCircle,
    Minus,
    RotateCcw,
    SendHorizontal,
    Reply,
    SquarePen,
    X,
} from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import {
    agent,
    draftAction,
    refresh,
    send,
    setOpen,
    shrink,
    startNew,
} from '@/lib/agent';
import type { AgentDraft, AgentLine, AgentMessage } from '@/lib/agent';
import { ask } from '@/lib/dialog';
import { t } from '@/lib/i18n';
import { day, qty, taka } from '@/lib/khamar';
import MomoIcon from '@/components/MomoIcon.vue';
import { groupLines, shareLabel } from '@/lib/split';

/**
 * The AI button at the bottom right of every page and its chat, like a site chat box: tap to
 * open, "–" to make it small again (the chat and an answer on its way keep going). The person
 * writes (or speaks with the phone keyboard's mic) or sends photos of memos; the assistant
 * answers and shows slips, and nothing is booked until "ঠিক আছে, খাতায় তুলুন" is tapped here.
 * It looks like the farm's khata (owner OK, 10 Dec 2026): a ruled page, cash-memo slips with a seal.
 */
const text = ref('');

/** The words in the box survive a page reload (the hosting's browser check reloads the page). */
const UNSENT_KEY = 'momo-unsent';

function keepUnsent(value: string): void {
    try {
        if (value) {
            sessionStorage.setItem(UNSENT_KEY, value);
        } else {
            sessionStorage.removeItem(UNSENT_KEY);
        }
    } catch {
        // no storage: the words just stay in the box
    }
}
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

/** A cost split over the cows is one row with its shares folded under it, as on the voucher. */
function slipGroups(draft: AgentDraft) {
    return groupLines(mainLines(draft));
}

const slipOpen = ref<Record<string, boolean>>({});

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

/** Today's date on the page's top line. */
const today = computed(() => {
    const now = new Date();
    const pad = (n: number) => String(n).padStart(2, '0');

    return day(
        `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`,
    );
});

/** "2026-12-10T10:12:00Z" -> "10:12" in the person's time. */
function clock(at: string): string {
    const d = new Date(at);

    return Number.isNaN(d.getTime())
        ? ''
        : `${d.getHours()}:${String(d.getMinutes()).padStart(2, '0')}`;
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
        keepUnsent('');
        photos.value.forEach((p) => URL.revokeObjectURL(p.url));
        photos.value = [];
        await nextTick();
        grow();
    }
}

/*
 * On a computer (a mouse and a real keyboard) Enter sends and Shift+Enter is a new line; on a phone Enter stays a
 * new line and the arrow sends (owner 10 Dec). A key pressed while a Bangla keyboard is still composing a letter
 * is left alone. Ctrl/Cmd+Enter sends everywhere.
 */
const computer =
    typeof window !== 'undefined' &&
    window.matchMedia('(hover: hover) and (pointer: fine)').matches;

function onKey(event: KeyboardEvent): void {
    if (event.key !== 'Enter' || event.isComposing) {
        return;
    }

    if (event.ctrlKey || event.metaKey || (computer && !event.shiftKey)) {
        event.preventDefault();
        void submit();
    }
}

/*
 * v-model on a textarea waits while a phone keyboard (Gboard, Bangla) is still composing, so the send arrow stayed
 * grey after the first letters; reading every input lights it from the first letter.
 */
function onInput(event: Event): void {
    text.value = (event.target as HTMLTextAreaElement).value;
    keepUnsent(text.value);
    grow();
}

/*
 * Swipe to reply (owner 10 Dec: "bam dike theke dan e swipe korle ota reply deya zabe ar amio dekhte pabo"):
 * drag a message right past SWIPE px with a finger to answer that one; on a computer, the hover "উত্তর দিন".
 */
const SWIPE = 64;
const drag = ref<{
    id: number | null;
    dx: number;
    x: number;
    y: number;
    on: boolean;
}>({
    id: null,
    dx: 0,
    x: 0,
    y: 0,
    on: false,
});

function pick(m: AgentMessage): void {
    agent.replyTo = {
        id: m.id,
        mine: m.role === 'user',
        text: m.text.slice(0, 2000),
    };
    void nextTick(() => box.value?.focus());
}

function jumpTo(id: number): void {
    document
        .getElementById(`momo-msg-${id}`)
        ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
}

function swipe(m: AgentMessage): Record<string, unknown> {
    const mine = drag.value.id === m.id;

    return {
        id: `momo-msg-${m.id}`,
        style: {
            touchAction: 'pan-y',
            transform:
                mine && drag.value.dx > 0
                    ? `translateX(${drag.value.dx}px)`
                    : '',
            transition: mine && drag.value.on ? 'none' : 'transform 180ms ease',
        },
        onPointerdown: (e: PointerEvent) => {
            if (e.pointerType === 'mouse') {
                return;
            }

            drag.value = {
                id: m.id,
                dx: 0,
                x: e.clientX,
                y: e.clientY,
                on: true,
            };
        },
        onPointermove: (e: PointerEvent) => {
            if (!drag.value.on || drag.value.id !== m.id) {
                return;
            }

            const dx = e.clientX - drag.value.x;

            // Up and down is scrolling, not a reply; a finger's first wobble is neither.
            const dy = Math.abs(e.clientY - drag.value.y);

            if (drag.value.dx === 0 && dy > 10 && dy > Math.abs(dx)) {
                drag.value = { ...drag.value, on: false, id: null };

                return;
            }

            const next = Math.max(0, Math.min(88, dx));

            if (next >= SWIPE && drag.value.dx < SWIPE) {
                navigator.vibrate?.(10);
            }

            drag.value = { ...drag.value, dx: next };
        },
        onPointerup: () => {
            if (drag.value.id === m.id && drag.value.dx >= SWIPE) {
                pick(m);
            }

            drag.value = { id: null, dx: 0, x: 0, y: 0, on: false };
        },
        onPointercancel: () => {
            drag.value = { id: null, dx: 0, x: 0, y: 0, on: false };
        },
    };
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
    // A full link, the farm's own address written without https:// ("khamar.klokads.com/milk"), or a bare path.
    const host = location.host.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const re = new RegExp(
        `(https?:\\/\\/[^\\s<>()"']+[^\\s<>()"'.,;:!?।])|((?<![\\w/.@])${host}(?:\\/[^\\s<>()"']*[^\\s<>()"'.,;:!?।])?)|((?<![\\w/.])\\/[a-z][\\w/-]*(?:\\?[\\w=&%-]*)?)`,
        'gi',
    );
    let last = 0;

    for (const m of text.matchAll(re)) {
        const at = m.index ?? 0;
        out.push({ label: text.slice(last, at) });

        const url = m[1]
            ? new URL(m[1])
            : m[2]
              ? new URL(`${location.protocol}//${m[2]}`)
              : null;

        if (url === null) {
            out.push({ label: m[3], href: m[3], internal: true });
        } else if (url.host === location.host) {
            // The farm's own page, http or https: it opens here in the app, not in a browser.
            const path = (url.pathname || '/') + url.search;
            out.push({ label: path, href: path, internal: true });
        } else {
            out.push({
                label: url.host + (url.pathname.length > 1 ? '/…' : ''),
                href: m[1],
            });
        }

        last = at + m[0].length;
    }

    out.push({ label: text.slice(last) });

    return out.filter((p) => p.label !== '');
}

/** On a phone the chat covers the page, so a tapped page link makes it small to show the page. */
function openPage(): void {
    if (window.matchMedia('(max-width: 767px)').matches) {
        setOpen(false);
    }
}

/*
 * The phone's keyboard. Phones shrink only the visible part of the page when it opens, so a chat fixed to
 * the screen slid its header and messages off the top. While the chat is open on a phone it follows the
 * visible part (window.visualViewport) and the page behind it is held still (owner 10 Dec, from Pilot:
 * "bakider gulo keo bole dio").
 */
const panelStyle = ref<Record<string, string>>({});

function fitToKeyboard(): void {
    const view = typeof window === 'undefined' ? null : window.visualViewport;

    if (!view || !agent.open || window.innerWidth >= 768) {
        panelStyle.value = {};

        return;
    }

    // With the keyboard down the page keeps its top strip, as before; with it up the chat takes all that is left.
    const keyboard = view.height < window.innerHeight * 0.8;
    const gap = keyboard ? 0 : Math.round(window.innerHeight * 0.08);

    panelStyle.value = {
        top: `${view.offsetTop + gap}px`,
        height: `${view.height - gap}px`,
        bottom: 'auto',
    };
}

function holdPage(hold: boolean): void {
    if (typeof document !== 'undefined') {
        document.documentElement.style.overflow =
            hold && window.innerWidth < 768 ? 'hidden' : '';
    }
}

watch(
    () => agent.open,
    (open) => {
        fitToKeyboard();
        holdPage(open);
    },
);

onMounted(() => {
    try {
        text.value = sessionStorage.getItem(UNSENT_KEY) ?? text.value;
    } catch {
        // no storage
    }

    window.visualViewport?.addEventListener('resize', fitToKeyboard);
    window.visualViewport?.addEventListener('scroll', fitToKeyboard);
    window.addEventListener('resize', fitToKeyboard);
    fitToKeyboard();
    holdPage(agent.open);
});

onBeforeUnmount(() => {
    window.visualViewport?.removeEventListener('resize', fitToKeyboard);
    window.visualViewport?.removeEventListener('scroll', fitToKeyboard);
    window.removeEventListener('resize', fitToKeyboard);
    holdPage(false);
});

onMounted(() => {
    // A notification only opens the chat (/dashboard?agent=1); Momo asks nothing by itself. Older work
    // notifications also carry &watch=, which is dropped.
    const params = new URLSearchParams(location.search);

    if (params.get('agent') === '1') {
        setOpen(true);
        params.delete('agent');
        params.delete('watch');
        history.replaceState(
            history.state,
            '',
            location.pathname + (params.toString() ? `?${params}` : ''),
        );
    }

    if (agent.open || !agent.loaded) {
        void refresh();
    }
});
</script>

<template>
    <!-- The button: bottom right, above the phone's tab bar. -->
    <Transition name="momo-fab">
        <button
            v-if="!agent.open"
            type="button"
            class="agent-fab fixed right-4 z-40 flex items-center gap-2 md:right-6"
            :aria-label="t('মোমো খুলুন')"
            @click="setOpen(true)"
        >
            <span
                class="rounded-full bg-sidebar px-2.5 py-1 text-xs font-medium text-sidebar-foreground shadow dark:bg-sidebar-primary dark:font-semibold dark:text-sidebar-primary-foreground"
                >{{ t('মোমো') }}</span
            >
            <!-- A khata book: brown cover, turmeric spine (Momo's own icon, not another product's). At night the
             cover turns turmeric, else it sinks into the dark page (owner 10 Dec: "dark e visible na"). -->
            <span
                class="relative flex size-14 items-center justify-center rounded-[14px] bg-sidebar text-sidebar-primary shadow-lg ring-4 ring-background transition-transform active:scale-95 dark:bg-sidebar-primary dark:text-sidebar-primary-foreground dark:shadow-black/60"
            >
                <span
                    class="absolute inset-y-1.5 left-[7px] w-[3px] rounded-sm bg-sidebar-primary dark:bg-sidebar-primary-foreground/70"
                />
                <MomoIcon class="size-7" />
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
    </Transition>

    <!-- The chat window. -->
    <Transition name="momo-page">
        <section
            v-if="agent.open"
            :style="panelStyle"
            class="agent-panel fixed z-50 flex flex-col overflow-hidden border border-border bg-card text-card-foreground shadow-2xl"
            role="dialog"
            :aria-label="t('মোমো')"
        >
            <header
                class="flex items-center gap-2.5 border-b-4 border-sidebar-primary bg-sidebar px-3 py-2.5 text-sidebar-foreground dark:bg-[oklch(0.3_0.045_60)]"
            >
                <span
                    class="flex size-10 shrink-0 items-center justify-center rounded-[10px] bg-sidebar-primary text-sidebar-primary-foreground"
                    ><MomoIcon class="size-6"
                /></span>
                <div class="min-w-0 flex-1 leading-tight">
                    <p class="font-display text-xl text-sidebar-primary">
                        {{ t('মোমো') }}
                    </p>
                    <p class="truncate text-[11px] opacity-80">
                        {{
                            t('খামারের হিসাব খাতা · আপনার নামে, আপনার অনুমতিতে')
                        }}
                    </p>
                </div>
                <!-- Icons only in the header: words there broke it on a phone (owner 10 Dec). -->
                <button
                    type="button"
                    class="head-btn mini-btn size-10"
                    :aria-label="t('ছোট করুন')"
                    :title="t('চ্যাট ছোট করুন: নিচের বোতামে থাকবে, কাজ চলবে')"
                    @click="setOpen(false)"
                >
                    <Minus class="size-5" />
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
                class="flex items-center justify-between gap-2 border-b border-border bg-accent px-3 py-1 text-xs text-accent-foreground"
            >
                <span>{{ today }}</span>
                <button
                    type="button"
                    class="flex min-h-9 items-center gap-1 rounded-md px-2 font-semibold hover:bg-background/60"
                    :aria-label="t('নতুন কথা শুরু')"
                    @click="fresh"
                >
                    <SquarePen class="size-3.5" />{{ t('নতুন পাতা') }}
                </button>
            </div>

            <!-- A ruled khata page: Momo writes on the lines, the person's words are a green chit. -->
            <div
                ref="list"
                class="agent-list page flex-1 space-y-3.5 overflow-y-auto py-3 pr-3 pl-12"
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
                                'যেমন: “aj 3 bosta vushi kinlam 4,200 taka nogod”, “Mithu ke 2,000 dilam”, “ei mashe khabar e koto gelo?”। মোমো আগে একটি স্লিপ দেখাবে; আপনি “খাতায় তুলুন” চাপলে তবেই খাতায় উঠবে।',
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
                        v-bind="swipe(m)"
                        class="watch group relative rounded border border-border bg-card px-3 py-2.5 text-sm shadow-xs"
                    >
                        <!-- Swipe to reply: the cue that grows as the message is dragged right. -->
                        <span
                            v-if="drag.id === m.id && drag.dx > 8"
                            class="pointer-events-none absolute top-1 -left-10 flex size-8 items-center justify-center rounded-full bg-primary text-primary-foreground"
                            :style="{
                                opacity: Math.min(1, drag.dx / SWIPE),
                                transform: `translateX(${-drag.dx}px) scale(${drag.dx >= SWIPE ? 1.1 : 0.85})`,
                            }"
                            aria-hidden="true"
                            ><Reply class="size-4"
                        /></span>
                        <button
                            type="button"
                            :class="[
                                'reply-btn absolute -top-2 z-10 hidden items-center gap-1 rounded-full border border-border bg-card px-2 py-0.5 text-[11px] font-medium text-muted-foreground shadow-xs group-hover:flex hover:text-foreground focus-visible:flex',
                                'right-0',
                            ]"
                            @click="pick(m)"
                        >
                            <Reply class="size-3" />{{ t('উত্তর দিন') }}
                        </button>
                        <p class="mb-1.5 text-xs font-bold text-clay">
                            {{ t('আজ খেয়াল রাখুন') }}
                        </p>
                        <ul class="space-y-1.5">
                            <li
                                v-for="(w, wi) in watchLines(m.text)"
                                :key="wi"
                                class="flex gap-2"
                            >
                                <span
                                    class="mt-1 size-3.5 shrink-0 rounded-[3px] border-[1.5px] border-clay"
                                    aria-hidden="true"
                                />
                                <Link
                                    :href="w.href"
                                    class="block min-w-0 flex-1 rounded-md hover:bg-muted"
                                    @click="setOpen(false)"
                                >
                                    <span class="font-medium">{{
                                        w.title
                                    }}</span>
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
                        v-bind="swipe(m)"
                        :class="[
                            'group relative flex flex-col gap-1.5',
                            m.role === 'user' ? 'items-end' : 'items-start',
                        ]"
                    >
                        <!-- Swipe to reply: the cue that grows as the message is dragged right. -->
                        <span
                            v-if="drag.id === m.id && drag.dx > 8"
                            class="pointer-events-none absolute top-1 -left-10 flex size-8 items-center justify-center rounded-full bg-primary text-primary-foreground"
                            :style="{
                                opacity: Math.min(1, drag.dx / SWIPE),
                                transform: `translateX(${-drag.dx}px) scale(${drag.dx >= SWIPE ? 1.1 : 0.85})`,
                            }"
                            aria-hidden="true"
                            ><Reply class="size-4"
                        /></span>
                        <button
                            type="button"
                            :class="[
                                'reply-btn absolute -top-2 z-10 hidden items-center gap-1 rounded-full border border-border bg-card px-2 py-0.5 text-[11px] font-medium text-muted-foreground shadow-xs group-hover:flex hover:text-foreground focus-visible:flex',
                                m.role === 'user' ? 'left-0' : 'right-0',
                            ]"
                            @click="pick(m)"
                        >
                            <Reply class="size-3" />{{ t('উত্তর দিন') }}
                        </button>
                        <span
                            v-if="m.role === 'assistant'"
                            class="absolute top-1 -left-11 w-9 text-center text-[10px] leading-tight font-semibold text-clay"
                            >{{ t('মোমো')
                            }}<template v-if="m.at"
                                ><br />{{ clock(m.at) }}</template
                            ></span
                        >
                        <div
                            v-if="m.images.length"
                            class="flex flex-wrap gap-1.5"
                        >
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
                        <!-- The message this one answers, as the person picked it. -->
                        <blockquote
                            v-if="m.reply_to"
                            class="quote max-w-[85%] cursor-pointer"
                            :class="{ 'is-momo': !m.reply_to.mine }"
                            @click="jumpTo(m.reply_to.id)"
                        >
                            <span class="font-semibold">{{
                                m.reply_to.mine ? t('আপনি') : t('মোমো')
                            }}</span>
                            <span class="line-clamp-2">{{
                                m.reply_to.text
                            }}</span>
                        </blockquote>
                        <p
                            v-if="m.text"
                            :class="[
                                'whitespace-pre-line',
                                m.role === 'user'
                                    ? 'chit max-w-[85%] px-3 py-2 text-sm'
                                    : 'ink w-full font-display',
                            ]"
                        >
                            <template
                                v-for="(part, pi) in pieces(m.text)"
                                :key="pi"
                                ><Link
                                    v-if="part.internal"
                                    :href="part.href"
                                    class="font-medium underline underline-offset-2"
                                    @click="openPage"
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
                                    'slip relative w-full border border-border bg-card px-3 py-2.5 text-sm',
                                    `is-${agent.drafts[id].status}`,
                                ]"
                            >
                                <!-- A seal: green when it is in the khata, red when it never got there or was taken back. -->
                                <p
                                    v-if="agent.drafts[id].status !== 'pending'"
                                    class="stamp"
                                >
                                    <CircleCheck
                                        v-if="
                                            agent.drafts[id].status === 'saved'
                                        "
                                        class="size-5"
                                    />
                                    <CircleX v-else class="size-5" />
                                    <span>{{
                                        statusLabel(agent.drafts[id])
                                    }}</span>
                                </p>

                                <header
                                    class="mb-1.5 flex items-baseline justify-between gap-2 border-b border-border pb-1.5"
                                >
                                    <h3
                                        class="min-w-0 font-display text-base break-words"
                                    >
                                        {{ t('ক্যাশ মেমো') }} ·
                                        {{
                                            agent.drafts[id].title ??
                                            t('এন্ট্রি')
                                        }}
                                        <span
                                            v-if="
                                                agent.drafts[id].result?.number
                                            "
                                            class="font-sans text-xs font-semibold"
                                            >·
                                            {{
                                                agent.drafts[id].result?.number
                                            }}</span
                                        >
                                    </h3>
                                    <span
                                        v-if="
                                            agent.drafts[id].status ===
                                            'pending'
                                        "
                                        class="shrink-0 text-[11px] text-muted-foreground"
                                        >{{ t('খসড়া') }}</span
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
                                <ul class="my-1 space-y-1">
                                    <li
                                        v-for="group in slipGroups(
                                            agent.drafts[id],
                                        )"
                                        :key="group.key"
                                    >
                                        <div class="flex justify-between gap-3">
                                            <span class="min-w-0"
                                                >{{ plainAccount(group.account)
                                                }}<span
                                                    v-if="
                                                        group.lines.length ===
                                                            1 &&
                                                        group.lines[0]
                                                            .cost_center
                                                    "
                                                    class="text-muted-foreground"
                                                >
                                                    ·
                                                    {{
                                                        group.lines[0]
                                                            .cost_center
                                                    }}</span
                                                ><span
                                                    v-if="group.note"
                                                    class="block text-xs text-muted-foreground"
                                                    >{{ group.note }}</span
                                                ></span
                                            >
                                            <span
                                                class="shrink-0 font-semibold whitespace-nowrap tabular-nums"
                                                >{{ money(group.total) }}</span
                                            >
                                        </div>
                                        <template v-if="group.lines.length > 1">
                                            <button
                                                type="button"
                                                class="mt-0.5 inline-flex items-center gap-1 text-xs font-medium text-primary"
                                                :aria-expanded="
                                                    !!slipOpen[id + group.key]
                                                "
                                                @click="
                                                    slipOpen[id + group.key] =
                                                        !slipOpen[
                                                            id + group.key
                                                        ]
                                                "
                                            >
                                                {{
                                                    shareLabel(group, money)
                                                        .what
                                                }}<template
                                                    v-if="
                                                        shareLabel(group, money)
                                                            .each
                                                    "
                                                >
                                                    ·
                                                    {{
                                                        shareLabel(group, money)
                                                            .each
                                                    }}</template
                                                >
                                                <ChevronDown
                                                    class="size-3.5 transition-transform"
                                                    :class="
                                                        slipOpen[id + group.key]
                                                            ? 'rotate-180'
                                                            : ''
                                                    "
                                                />
                                            </button>
                                            <ul
                                                v-if="slipOpen[id + group.key]"
                                                class="mt-0.5 space-y-0.5 border-l-2 border-border pl-2 text-xs text-muted-foreground"
                                            >
                                                <li
                                                    v-for="(
                                                        line, li
                                                    ) in group.lines"
                                                    :key="li"
                                                    class="flex justify-between gap-3"
                                                >
                                                    <span class="min-w-0">{{
                                                        [
                                                            line.animal,
                                                            line.cost_center,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(' · ')
                                                    }}</span>
                                                    <span
                                                        class="shrink-0 tabular-nums"
                                                        >{{
                                                            money(
                                                                lineAmount(
                                                                    line,
                                                                ),
                                                            )
                                                        }}</span
                                                    >
                                                </li>
                                            </ul>
                                        </template>
                                    </li>
                                </ul>
                                <p class="text-xs text-muted-foreground">
                                    <span
                                        v-if="agent.drafts[id].preview.date"
                                        >{{
                                            day(agent.drafts[id].preview.date)
                                        }}</span
                                    >
                                    <span v-if="otherSide(agent.drafts[id])">
                                        ·
                                        {{ otherSide(agent.drafts[id]) }}</span
                                    >
                                    <span v-if="agent.drafts[id].preview.party">
                                        ·
                                        {{
                                            agent.drafts[id].preview.party
                                        }}</span
                                    >
                                    <span
                                        v-if="
                                            agent.drafts[id].preview.item?.after
                                        "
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
                                                agent.drafts[id].preview.item
                                                    ?.after?.qty,
                                                agent.drafts[id].preview.item
                                                    ?.unit,
                                            )
                                        }}</span
                                    >
                                    <span
                                        v-if="agent.drafts[id].preview.cancels"
                                    >
                                        ·
                                        {{
                                            t(
                                                ':number উল্টো এন্ট্রিতে বাতিল হবে',
                                                {
                                                    number: agent.drafts[id]
                                                        .preview.cancels,
                                                },
                                            )
                                        }}</span
                                    >
                                    <span
                                        v-if="
                                            agent.drafts[id].preview.photos
                                                ?.length
                                        "
                                    >
                                        ·
                                        {{
                                            t('মেমো: ছবি :numbers', {
                                                numbers: agent.drafts[
                                                    id
                                                ].preview.photos
                                                    ?.map(String)
                                                    .join(', '),
                                            })
                                        }}</span
                                    >
                                </p>

                                <div
                                    v-if="agent.drafts[id].status === 'pending'"
                                    class="mt-2 flex flex-wrap gap-2"
                                >
                                    <button
                                        type="button"
                                        class="slip-btn flex-1 bg-primary text-primary-foreground"
                                        :disabled="agent.busyDraft === id"
                                        @click="
                                            draftAction(
                                                agent.drafts[id],
                                                'confirm',
                                            )
                                        "
                                    >
                                        <LoaderCircle
                                            v-if="agent.busyDraft === id"
                                            class="size-4 animate-spin"
                                        />
                                        {{ t('ঠিক আছে, খাতায় তুলুন') }}
                                    </button>
                                    <button
                                        type="button"
                                        class="slip-btn border border-destructive/40 text-destructive"
                                        :disabled="agent.busyDraft === id"
                                        @click="
                                            draftAction(
                                                agent.drafts[id],
                                                'discard',
                                            )
                                        "
                                    >
                                        <X class="size-4" />{{ t('বাতিল') }}
                                    </button>
                                </div>
                                <p
                                    v-if="agent.drafts[id].status === 'pending'"
                                    class="mt-1.5 text-[11px] text-muted-foreground"
                                >
                                    {{
                                        t('বদলাতে চাইলে নিচে লিখুন কী বদলাবে।')
                                    }}
                                </p>

                                <div
                                    v-if="agent.drafts[id].status === 'saved'"
                                    class="mt-2 flex flex-wrap gap-2"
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

            <footer class="border-t border-border bg-accent px-2.5 pt-2 pb-2.5">
                <!-- The message being answered: who wrote it and two lines, with an X to drop it. -->
                <div
                    v-if="agent.replyTo"
                    class="quote is-bar mb-2 flex items-start gap-2"
                    :class="{ 'is-momo': !agent.replyTo.mine }"
                >
                    <Reply class="mt-0.5 size-4 shrink-0" />
                    <div class="min-w-0 flex-1">
                        <span class="font-semibold">{{
                            agent.replyTo.mine
                                ? t('আপনার কথার উত্তর')
                                : t('মোমোর কথার উত্তর')
                        }}</span>
                        <span class="line-clamp-2">{{
                            agent.replyTo.text
                        }}</span>
                    </div>
                    <button
                        type="button"
                        class="flex size-8 shrink-0 items-center justify-center rounded-full hover:bg-background/70"
                        :aria-label="t('উত্তর বাদ দিন')"
                        @click="agent.replyTo = null"
                    >
                        <X class="size-4" />
                    </button>
                </div>
                <div v-if="photos.length" class="mb-2 flex gap-1.5">
                    <div
                        v-for="(p, i) in photos"
                        :key="p.url"
                        class="relative size-14 overflow-hidden rounded-lg border border-border"
                    >
                        <img
                            :src="p.url"
                            alt=""
                            class="size-full object-cover"
                        />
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
                        class="flex size-11 shrink-0 items-center justify-center rounded-[10px] border border-border bg-card text-foreground disabled:opacity-50"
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
                        :value="text"
                        rows="1"
                        maxlength="2000"
                        class="min-h-11 flex-1 resize-none rounded-[10px] border border-border bg-card px-3 py-2 text-base leading-snug outline-none focus:border-ring focus:ring-2 focus:ring-ring/30"
                        :placeholder="t('কী হলো লিখুন…')"
                        @input="onInput"
                        @keydown="onKey"
                    />
                    <button
                        type="button"
                        class="flex size-11 shrink-0 items-center justify-center rounded-[10px] border border-primary bg-primary text-primary-foreground disabled:border-border disabled:bg-card disabled:text-muted-foreground"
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
                        computer
                            ? t(
                                  'Enter চাপলে পাঠানো হয়, Shift+Enter নতুন লাইন। “খাতায় তুলুন” না চাপা পর্যন্ত কিছুই খাতায় ওঠে না।',
                              )
                            : t(
                                  'Enter চাপলে নতুন লাইন হয়; পাঠাতে তীর চাপুন। বলতে চাইলে কিবোর্ডের মাইক। “খাতায় তুলুন” না চাপা পর্যন্ত কিছুই খাতায় ওঠে না।',
                              )
                    }}
                </p>
            </footer>
        </section>
    </Transition>
</template>

<style scoped>
@reference '../../css/app.css';

/*
 * Opening and closing (owner 10 Dec: "animation shundor kore dio zeno khule bondho hoi"): the khata page
 * rises out of the button's corner, tilted a touch like a page laid down, and folds back into it; the
 * button tips away and springs back. With reduced motion only the fade stays.
 */
.momo-page-enter-active {
    transition:
        opacity 340ms cubic-bezier(0.16, 1, 0.3, 1),
        transform 340ms cubic-bezier(0.16, 1, 0.3, 1);
}

.momo-page-leave-active {
    transition:
        opacity 200ms cubic-bezier(0.5, 0, 0.75, 0),
        transform 200ms cubic-bezier(0.5, 0, 0.75, 0);
}

.momo-page-enter-from,
.momo-page-leave-to {
    opacity: 0;
    transform: translateY(28px) scale(0.94) rotate(1.5deg);
}

.agent-panel {
    transform-origin: bottom right;
}

.momo-fab-enter-active {
    transition:
        opacity 420ms cubic-bezier(0.34, 1.56, 0.64, 1) 80ms,
        transform 420ms cubic-bezier(0.34, 1.56, 0.64, 1) 80ms;
}

.momo-fab-leave-active {
    transition:
        opacity 150ms ease-in,
        transform 150ms ease-in;
}

.momo-fab-enter-from,
.momo-fab-leave-to {
    opacity: 0;
    transform: scale(0.4) rotate(-25deg);
}

.agent-fab {
    transform-origin: 85% 70%;
}

@media (prefers-reduced-motion: reduce) {
    .momo-page-enter-from,
    .momo-page-leave-to,
    .momo-fab-enter-from,
    .momo-fab-leave-to {
        transform: none;
    }
}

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

/* Khata paper: ruled every 28px, with the red margin line Momo signs in. */
.page {
    background-color: color-mix(in oklab, var(--card) 70%, var(--background));
    background-image:
        linear-gradient(
            to right,
            transparent 2.4rem,
            color-mix(in oklab, var(--destructive) 40%, transparent) 2.4rem
                calc(2.4rem + 1.5px),
            transparent calc(2.4rem + 1.5px)
        ),
        repeating-linear-gradient(
            to bottom,
            transparent 0 27px,
            color-mix(in oklab, var(--border) 80%, transparent) 27px 28px
        );
    background-attachment: local;
}

/* Momo writes on the lines. */
.ink {
    font-size: 15px;
    line-height: 28px;
}

/* At night the page is plain: lines behind the words made them hard to read (owner 10 Dec: "dark e lekha o
   bujha zacche na ... plain dilei may be valo hobe"). */
.page:is(.dark *) {
    background-color: var(--background);
    background-image: none;
}

.ink:is(.dark *) {
    font-family: var(--font-sans);
    line-height: 1.6;
}

/* The person's words: a green chit. */
.chit {
    border: 1px solid color-mix(in oklab, var(--primary) 30%, transparent);
    border-radius: 2px 12px 2px 12px;
    background: color-mix(in oklab, var(--primary) 14%, var(--card));
}

/* A cash memo torn from the book. */
.slip {
    border-top: 2px dashed var(--turmeric);
    border-radius: 0 0 6px 6px;
    box-shadow: 0 2px 6px color-mix(in oklab, var(--soil) 10%, transparent);
}

.slip:not(.is-pending) {
    padding-right: 5.75rem;
}

.slip.is-saved {
    border-color: color-mix(in oklab, var(--income) 40%, transparent);
    border-top-color: var(--income);
    background: color-mix(in oklab, var(--income) 9%, var(--card));
}

.slip.is-discarded,
.slip.is-undone,
.slip.is-expired {
    border-color: color-mix(in oklab, var(--destructive) 35%, transparent);
    border-top-color: var(--destructive);
    background: color-mix(in oklab, var(--destructive) 7%, var(--card));
}

/* The round seal on a done (green) or batil (red) memo. */
.stamp {
    @apply absolute top-3 right-3 flex size-[4.5rem] flex-col items-center justify-center rounded-full text-center text-[11px] leading-tight font-bold;
    border: 3px double currentColor;
    color: var(--destructive);
    transform: rotate(10deg);
}

.is-saved .stamp {
    color: var(--income);
    transform: rotate(-12deg);
}

/* A quoted message: a coloured bar on the left, who wrote it, two lines. Momo's in turmeric, the person's in green. */
.quote {
    display: flex;
    flex-direction: column;
    border-left: 3px solid var(--primary);
    border-radius: 4px;
    background: color-mix(in oklab, var(--primary) 8%, var(--card));
    padding: 4px 8px;
    font-size: 12px;
    line-height: 1.4;
    color: var(--muted-foreground);
}

.quote.is-momo {
    border-left-color: var(--turmeric);
    background: color-mix(in oklab, var(--turmeric) 12%, var(--card));
}

.quote.is-bar {
    flex-direction: row;
    padding: 6px 4px 6px 10px;
}

.slip-btn {
    /* One line always (owner 22 Dec, "design wrong": "খাতায় দেখুন" broke over two lines); a narrow chat puts the buttons one under the other instead. */
    @apply flex min-h-10 min-w-fit items-center justify-center gap-1.5 rounded-lg px-3 text-sm font-semibold whitespace-nowrap disabled:opacity-60;
}
</style>
