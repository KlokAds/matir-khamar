/**
 * A cost split over several cows is written as one line per cow ("ভুট্টা ২,১০০ — G-01").
 * The voucher and Momo's slip show it as one row per account and note, with the shares folded
 * under it (owner 22 Dec: "double double sob eto bar keno?", "ekta ekta kore asteche eta kemon na?").
 */
import { t } from '@/lib/i18n';

export type SplitGroup<L> = {
    key: string;
    account: string;
    side: 'debit' | 'credit';
    note: string;
    items: string[];
    lines: L[];
    total: number;
};

type Shape = {
    account?: string | null;
    animal?: string | null;
    memo?: string | null;
    debit?: number | null;
    credit?: number | null;
};

export const lineAmount = (line: Shape) => line.debit || line.credit || 0;

/** A line's note without the animal tag that ends each share of a split ("... — G-01"). */
export function noteOf(line: Shape): string {
    const memo = line.memo ?? '';
    const tail = line.animal ? ` — ${line.animal}` : null;

    if (tail && memo.endsWith(tail)) {
        return memo.slice(0, -tail.length);
    }

    return memo.replace(/ — [A-Z]{1,4}-\d+$/u, '');
}

/** Split "ভুট্টা ২,১০০, সয়াবিন ১,৪৪০ (x, y)" into its items, never inside brackets or numbers. */
export function itemsOf(text: string): string[] {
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

/** One group per side, account, note and any extra key (a budget head), in the order first seen. */
export function groupLines<L extends Shape>(
    lines: L[],
    extraKey: (line: L) => string = () => '',
): SplitGroup<L>[] {
    const byKey = new Map<string, SplitGroup<L>>();

    for (const line of lines) {
        const side = line.debit ? 'debit' : 'credit';
        const note = noteOf(line);
        const account = line.account ?? '';
        const key = [side, account, note, extraKey(line)].join('|');
        const group = byKey.get(key) ?? {
            key,
            account,
            side,
            note,
            items: itemsOf(note),
            lines: [],
            total: 0,
        };

        group.lines.push(line);
        group.total += lineAmount(line);
        byKey.set(key, group);
    }

    return [...byKey.values()];
}

/** "5টি গরুতে ভাগ" and, when the shares are equal, "প্রতিটি ৳1,312". */
export function shareLabel<L extends Shape>(
    group: SplitGroup<L>,
    money: (amount: number) => string,
): { what: string; each: string | null } {
    const n = group.lines.length;
    const first = lineAmount(group.lines[0]);
    const same = group.lines.every((line) => lineAmount(line) === first);

    return {
        what: group.lines.every((line) => line.animal)
            ? t(':nটি গরুতে ভাগ', { n })
            : t(':n ভাগে', { n }),
        each: same ? t('প্রতিটি :each', { each: money(first) }) : null,
    };
}
