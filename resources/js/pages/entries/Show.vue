<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ChevronDown, FileText, Paperclip, Printer, Undo2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import Field from '@/components/khamar/Field.vue';
import PhotoPicker from '@/components/khamar/PhotoPicker.vue';
import PageTitle from '@/components/khamar/PageTitle.vue';
import { Button } from '@/components/ui/button';
import DateField from '@/components/khamar/DateField.vue';
import { Input } from '@/components/ui/input';
import { t } from '@/lib/i18n';
import { day, taka, today, useCan } from '@/lib/khamar';

const props = defineProps<{
    entry: {
        id: number;
        number: string;
        date: string;
        type: string;
        type_label: string;
        description: string;
        reference: string | null;
        party: string | null;
        creator: string | null;
        via: string | null;
        created_at: string | null;
        reversal_of: { id: number; number: string } | null;
        reversed_by: { id: number; number: string } | null;
        can_reverse: boolean;
        lines: {
            id: number;
            account: string;
            center: string | null;
            animal: string | null;
            budget_head: string | null;
            debit: number;
            credit: number;
            memo: string | null;
        }[];
        attachments: { id: number; name: string; mime: string; size: number }[];
    };
}>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'খাতা', href: '/entries' },
            { title: 'এন্ট্রি', href: '#' },
        ],
    },
});

const can = useCan();
/** Split a translated sentence around its :n slot so a link can sit in the middle. */
const around = (text: string) => {
    const [before, after = ''] = t(text).split(':n');

    return { before, after };
};
const reversedText = computed(() =>
    around('এই এন্ট্রিটি বাতিল করা হয়েছে উল্টো এন্ট্রি :n দিয়ে।'),
);
const reversalOfText = computed(() => around('এটি :n এর বাতিল-এন্ট্রি।'));
const print = () => window.print();
const showReverse = ref(false);
const reverse = useForm({ reason: '', date: today() });
const upload = useForm({ attachments: [] as File[] });

const totalDebit = computed(() =>
    props.entry.lines.reduce((sum, line) => sum + line.debit, 0),
);
const totalCredit = computed(() =>
    props.entry.lines.reduce((sum, line) => sum + line.credit, 0),
);

type Line = (typeof props.entry.lines)[number];
type Group = {
    key: string;
    account: string;
    side: 'debit' | 'credit';
    items: string[];
    budget: string | null;
    lines: Line[];
    total: number;
};

/** A line's note without the animal tag that ends each share of a split ("... — G-01"). */
function stem(line: Line): string {
    const memo = line.memo ?? '';
    const tail = line.animal ? ` — ${line.animal}` : null;

    return tail && memo.endsWith(tail) ? memo.slice(0, -tail.length) : memo;
}

/** Split "ভুট্টা ২,১০০, সয়াবিন ১,৪৪০ (x, y)" into its items, never inside brackets or numbers. */
function items(text: string): string[] {
    const out: string[] = [];
    let depth = 0;
    let start = 0;

    for (let i = 0; i < text.length; i++) {
        const ch = text[i];

        if (ch === '(') {
            depth++;
        } else if (ch === ')') {
            depth = Math.max(0, depth - 1);
        } else if (
            (ch === ',' || ch === ';') &&
            depth === 0 &&
            text[i + 1] === ' '
        ) {
            out.push(text.slice(start, i).trim());
            start = i + 1;
        }
    }

    out.push(text.slice(start).trim());

    return out.filter(Boolean);
}

/**
 * One row per account and note: a cost split over five cows is one line of the voucher with
 * its five shares folded under it, so the voucher reads like the memo it came from.
 */
const groups = computed<Group[]>(() => {
    const byKey = new Map<string, Group>();

    for (const line of props.entry.lines) {
        const side = line.debit ? 'debit' : 'credit';
        const note = stem(line);
        const key = [side, line.account, note, line.budget_head ?? ''].join(
            '|',
        );
        const group = byKey.get(key) ?? {
            key,
            account: line.account,
            side,
            items: items(note),
            budget: line.budget_head,
            lines: [],
            total: 0,
        };

        group.lines.push(line);
        group.total += line.debit || line.credit;
        byKey.set(key, group);
    }

    return [...byKey.values()];
});

const open = ref<Record<string, boolean>>({});
const toggle = (key: string) => (open.value[key] = !open.value[key]);

function shareLabel(group: Group): { what: string; each: string | null } {
    const n = group.lines.length;
    const first = group.lines[0].debit || group.lines[0].credit;
    const same = group.lines.every(
        (line) => (line.debit || line.credit) === first,
    );

    return {
        what: group.lines.every((line) => line.animal)
            ? t(':nটি গরুতে ভাগ', { n })
            : t(':n ভাগে', { n }),
        each: same ? t('প্রতিটি :each', { each: taka(first) }) : null,
    };
}

const where = (line: Line) =>
    [
        line.animal ? t('গরু :tag', { tag: line.animal }) : null,
        line.center ? t(line.center) : null,
    ]
        .filter(Boolean)
        .join(' · ');

function pick(files: File[]) {
    upload.attachments = files.slice(0, 5);
    upload.post(`/entries/${props.entry.id}/attachments`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => upload.reset(),
    });
}
</script>

<template>
    <Head :title="entry.number" />

    <div class="flex flex-1 flex-col p-4 md:p-6">
        <PageTitle
            :title="t('ভাউচার :n', { n: entry.number })"
            :subtitle="`${t(entry.type_label)} · ${day(entry.date)}`"
        >
            <template #actions>
                <Button variant="secondary" @click="print"
                    ><Printer /> {{ t('প্রিন্ট') }}</Button
                >
                <Button
                    v-if="entry.can_reverse && can['reverse-entries']"
                    variant="destructive"
                    @click="showReverse = !showReverse"
                    ><Undo2 /> {{ t('বাতিল করুন') }}</Button
                >
            </template>
        </PageTitle>

        <div
            v-if="entry.reversed_by"
            class="mb-4 rounded-xl border border-destructive/30 bg-destructive/5 p-3 text-sm"
        >
            {{ reversedText.before }}
            <Link
                :href="`/entries/${entry.reversed_by.id}`"
                class="font-medium text-primary underline underline-offset-2"
                >{{ entry.reversed_by.number }}</Link
            >
            {{ reversedText.after }}
        </div>
        <div
            v-if="entry.reversal_of"
            class="mb-4 rounded-xl border border-border bg-muted/60 p-3 text-sm"
        >
            {{ reversalOfText.before }}
            <Link
                :href="`/entries/${entry.reversal_of.id}`"
                class="font-medium text-primary underline underline-offset-2"
                >{{ entry.reversal_of.number }}</Link
            >
            {{ reversalOfText.after }}
        </div>

        <form
            v-if="showReverse"
            class="mb-5 grid gap-3 rounded-xl border border-destructive/40 bg-card p-4 sm:grid-cols-[1fr_180px_auto] sm:items-end"
            @submit.prevent="reverse.post(`/entries/${entry.id}/reverse`)"
        >
            <Field
                :label="t('কেন বাতিল (অডিট লগে থাকবে)')"
                :error="
                    reverse.errors.reason ||
                    (reverse.errors as Record<string, string>).entry
                "
            >
                <Input
                    v-model="reverse.reason"
                    required
                    minlength="3"
                    :placeholder="t('যেমন: টাকার অঙ্ক ভুল ছিল')"
                />
            </Field>
            <Field :label="t('বাতিলের তারিখ')" :error="reverse.errors.date">
                <DateField v-model="reverse.date" :max="today()" />
            </Field>
            <Button
                type="submit"
                variant="destructive"
                :disabled="reverse.processing"
                >{{ t('উল্টো এন্ট্রি দিন') }}</Button
            >
        </form>

        <div class="grid gap-5 lg:grid-cols-3">
            <section
                class="min-w-0 rounded-xl border border-border bg-card lg:col-span-2"
            >
                <div class="border-b border-border p-4">
                    <p class="font-display text-lg">{{ entry.description }}</p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        <span v-if="entry.party">{{ entry.party }} · </span>
                        <span v-if="entry.reference"
                            >{{ t('রসিদ :n', { n: entry.reference }) }} ·
                        </span>
                        {{
                            t('লিখেছেন :name (:at)', {
                                name: entry.creator ?? '',
                                at: entry.created_at ?? '',
                            })
                        }}
                        <span
                            v-if="entry.via"
                            class="ml-1 rounded bg-turmeric/30 px-1.5 text-xs font-semibold text-foreground"
                            >{{
                                entry.via === 'agent'
                                    ? t('মোমো দিয়ে')
                                    : t('Klok দিয়ে')
                            }}</span
                        >
                    </p>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[560px] text-sm">
                        <thead class="text-left text-xs text-muted-foreground">
                            <tr class="border-b border-border">
                                <th class="px-4 py-2 font-medium">
                                    {{ t('খাত') }}
                                </th>
                                <th class="px-4 py-2 font-medium">
                                    {{ t('ক্যাটাগরি') }}
                                </th>
                                <th class="px-4 py-2 text-right font-medium">
                                    {{ t('ডেবিট') }}
                                </th>
                                <th class="px-4 py-2 text-right font-medium">
                                    {{ t('ক্রেডিট') }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="group in groups" :key="group.key">
                                <tr class="border-b border-border/60 align-top">
                                    <td class="px-4 py-3">
                                        <p class="font-medium">
                                            {{ t(group.account) }}
                                        </p>
                                        <ul
                                            v-if="group.items.length > 1"
                                            class="mt-1.5 flex flex-wrap gap-1.5"
                                        >
                                            <li
                                                v-for="(item, i) in group.items"
                                                :key="i"
                                                class="rounded-md bg-muted px-2 py-0.5 text-xs text-foreground/80"
                                            >
                                                {{ item }}
                                            </li>
                                        </ul>
                                        <p
                                            v-else-if="group.items.length"
                                            class="mt-0.5 text-xs text-muted-foreground"
                                        >
                                            {{ group.items[0] }}
                                        </p>
                                        <p
                                            v-if="group.budget"
                                            class="mt-0.5 text-xs text-muted-foreground"
                                        >
                                            {{
                                                t('বাজেট :head', {
                                                    head: group.budget,
                                                })
                                            }}
                                        </p>
                                    </td>
                                    <td class="px-4 py-3 text-muted-foreground">
                                        <button
                                            v-if="group.lines.length > 1"
                                            type="button"
                                            class="inline-flex items-center gap-2 rounded-md border border-border px-2.5 py-1.5 text-left text-xs text-foreground hover:bg-accent print:border-0 print:p-0"
                                            :aria-expanded="!!open[group.key]"
                                            @click="toggle(group.key)"
                                        >
                                            <span class="flex flex-col">
                                                <span
                                                    class="font-medium whitespace-nowrap"
                                                    >{{
                                                        shareLabel(group).what
                                                    }}</span
                                                >
                                                <span
                                                    v-if="
                                                        shareLabel(group).each
                                                    "
                                                    class="num whitespace-nowrap text-muted-foreground"
                                                    >{{
                                                        shareLabel(group).each
                                                    }}</span
                                                >
                                            </span>
                                            <ChevronDown
                                                class="size-3.5 shrink-0 transition-transform print:hidden"
                                                :class="
                                                    open[group.key]
                                                        ? 'rotate-180'
                                                        : ''
                                                "
                                            />
                                        </button>
                                        <span v-else>{{
                                            where(group.lines[0]) || '—'
                                        }}</span>
                                    </td>
                                    <td
                                        class="num px-4 py-3 text-right font-medium"
                                    >
                                        {{
                                            group.side === 'debit'
                                                ? taka(group.total)
                                                : ''
                                        }}
                                    </td>
                                    <td
                                        class="num px-4 py-3 text-right font-medium"
                                    >
                                        {{
                                            group.side === 'credit'
                                                ? taka(group.total)
                                                : ''
                                        }}
                                    </td>
                                </tr>
                                <template v-if="group.lines.length > 1">
                                    <tr
                                        v-for="line in group.lines"
                                        :key="line.id"
                                        class="border-b border-border/40 bg-muted/30 text-xs text-muted-foreground"
                                        :class="
                                            open[group.key]
                                                ? ''
                                                : 'hidden print:table-row'
                                        "
                                    >
                                        <td class="py-1.5 pr-4 pl-8">
                                            {{
                                                line.animal
                                                    ? t('গরু :tag', {
                                                          tag: line.animal,
                                                      })
                                                    : ''
                                            }}
                                        </td>
                                        <td class="px-4 py-1.5">
                                            {{
                                                line.center
                                                    ? t(line.center)
                                                    : '—'
                                            }}
                                        </td>
                                        <td class="num px-4 py-1.5 text-right">
                                            {{
                                                line.debit
                                                    ? taka(line.debit)
                                                    : ''
                                            }}
                                        </td>
                                        <td class="num px-4 py-1.5 text-right">
                                            {{
                                                line.credit
                                                    ? taka(line.credit)
                                                    : ''
                                            }}
                                        </td>
                                    </tr>
                                </template>
                            </template>
                        </tbody>
                        <tfoot>
                            <tr class="font-semibold">
                                <td class="px-4 py-2.5" colspan="2">
                                    {{ t('মোট (দুই পাশ সমান)') }}
                                </td>
                                <td class="num px-4 py-2.5 text-right">
                                    {{ taka(totalDebit) }}
                                </td>
                                <td class="num px-4 py-2.5 text-right">
                                    {{ taka(totalCredit) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            <section
                class="min-w-0 rounded-xl border border-border bg-card p-4"
            >
                <h2 class="mb-3 font-display text-lg">
                    {{ t('ভাউচার / রসিদ') }}
                </h2>
                <ul v-if="entry.attachments.length" class="mb-3 space-y-2">
                    <li v-for="file in entry.attachments" :key="file.id">
                        <a
                            :href="`/attachments/${file.id}`"
                            target="_blank"
                            rel="noopener"
                            class="flex items-center gap-2 rounded-md border border-border px-3 py-2 text-sm hover:bg-accent"
                        >
                            <FileText class="size-4 text-muted-foreground" />
                            <span class="min-w-0 flex-1 truncate">{{
                                file.name
                            }}</span>
                            <span class="text-xs text-muted-foreground"
                                >{{ Math.ceil(file.size / 1024) }} KB</span
                            >
                        </a>
                    </li>
                </ul>
                <p v-else class="mb-3 text-sm text-muted-foreground">
                    {{ t('কোনো ভাউচার যোগ করা হয়নি।') }}
                </p>
                <PhotoPicker
                    v-if="can['post-entries']"
                    :list="false"
                    :disabled="upload.processing"
                    @picked="pick"
                />
                <p
                    v-if="upload.processing"
                    class="mt-2 text-xs text-muted-foreground"
                >
                    {{ t('আপলোড হচ্ছে…') }}
                </p>
                <p
                    v-if="upload.errors.attachments"
                    class="mt-2 text-xs text-destructive"
                >
                    {{ upload.errors.attachments }}
                </p>
            </section>
        </div>
    </div>
</template>
