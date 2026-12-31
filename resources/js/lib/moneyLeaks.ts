import type { CurrencyCode } from './money';

export type Expense = {
    id: number;
    title: string;
    category: string;
    categoryId: number | null;
    date: string;
    currency: CurrencyCode;
    original: number;
    amount: number;
};

export type Finding = {
    kind: 'duplicate' | 'recurring' | 'increase' | 'spike' | 'small';
    label: string;
    rows: Expense[];
    amount: number;
    percent?: number;
    days?: number;
};

function groupBy<T>(rows: Expense[], key: (row: Expense) => T) {
    const groups = new Map<T, Expense[]>();

    for (const row of rows) {
        const id = key(row);
        const group = groups.get(id) ?? [];
        group.push(row);
        groups.set(id, group);
    }

    return groups.values();
}

function total(rows: Expense[]): number {
    return (
        rows.reduce((sum, row) => sum + Math.round(row.amount * 100), 0) / 100
    );
}

function day(date: string): number {
    return Date.parse(date) / 86400000;
}

export function ninetyDayStart(end: string): string {
    return new Date(Date.parse(end) - 89 * 86400000).toISOString().slice(0, 10);
}

function normalized(title: string): string {
    return title
        .normalize('NFKC')
        .toLowerCase()
        .replace(/ي/g, 'ی')
        .replace(/ك/g, 'ک')
        .replace(/[\s‌]+/gu, ' ')
        .trim();
}

/** A recent monthly pattern needs two comparable charges before the last one.
 * Compare native prices so an exchange-rate movement cannot mimic a price rise.
 */
function monthly(rows: Expense[], end: string): Finding | null {
    if (rows.length < 3) {
        return null;
    }

    const [first, middle, last] = rows.slice(-3);
    const gap = day(last.date) - day(middle.date);
    const earlierGap = day(middle.date) - day(first.date);

    if (
        day(end) - day(last.date) > 35 ||
        Math.min(gap, earlierGap) < 25 ||
        Math.max(gap, earlierGap) > 35
    ) {
        return null;
    }

    const firstCents = Math.round(first.original * 100);
    const middleCents = Math.round(middle.original * 100);
    const lastCents = Math.round(last.original * 100);
    const baseline = (firstCents + middleCents) / 2;

    if (
        Math.abs(firstCents - middleCents) > baseline * 0.05 ||
        lastCents < baseline * 0.95 ||
        lastCents > baseline * 2
    ) {
        return null;
    }

    const rise = lastCents / baseline - 1;

    return {
        kind: lastCents * 10 >= baseline * 11 ? 'increase' : 'recurring',
        label: last.title,
        rows: [first, middle, last],
        amount: last.amount,
        percent: Math.round(rise * 100),
    };
}

/** Findings overlap, so their amounts must never be added up as savings. */
export function detectLeaks(
    expenses: Expense[],
    from: string,
    to: string,
): Finding[] {
    const rows = expenses
        .filter(
            (row) =>
                row.date >= from &&
                row.date <= to &&
                row.amount > 0 &&
                row.original > 0,
        )
        .sort((a, b) => a.date.localeCompare(b.date) || a.id - b.id);
    const findings: Finding[] = [];
    const named = rows.filter((row) => normalized(row.title) !== '');
    const merchants = groupBy(named, (row) =>
        JSON.stringify([normalized(row.title), row.categoryId, row.currency]),
    );
    const repeated = new Set<number>();

    for (const merchant of merchants) {
        for (const matches of groupBy(
            merchant,
            (row) => row.date + '|' + Math.round(row.original * 100),
        )) {
            if (matches.length < 2) {
                continue;
            }

            const extras = matches.slice(1);

            for (const row of extras) {
                repeated.add(row.id);
            }

            findings.push({
                kind: 'duplicate',
                label: matches[0].title,
                rows: matches,
                amount: total(extras),
            });
        }

        const pattern = monthly(
            merchant.filter((row) => !repeated.has(row.id)),
            to,
        );

        if (pattern) {
            findings.push(pattern);
        }
    }

    // Exclude suspected copies from the other tests. Use equally long trailing
    // windows even for partial months and custom ranges.
    const distinct = rows.filter((row) => !repeated.has(row.id));
    const spend = total(distinct);
    const days = Math.min(30, Math.floor((day(to) - day(from) + 1) / 2));

    for (const group of groupBy(distinct, (row) => row.categoryId)) {
        const label = group[0].category;

        if (days >= 7 && group[0].categoryId !== null) {
            const recent = group.filter(
                (row) => day(to) - day(row.date) < days,
            );
            const prior = group.filter(
                (row) =>
                    day(to) - day(row.date) >= days &&
                    day(to) - day(row.date) < days * 2,
            );
            const before = total(prior);
            const after = total(recent);

            if (
                before > 0 &&
                after >= before * 1.5 &&
                new Set(recent.map((row) => row.date)).size >= 3
            ) {
                findings.push({
                    kind: 'spike',
                    label,
                    rows: [...prior, ...recent],
                    amount: Math.round((after - before) * 100) / 100,
                    days,
                    percent: Math.round((after / before - 1) * 100),
                });
            }
        }

        const small = group.filter((row) => row.amount <= spend * 0.02);
        const sum = total(small);

        if (
            small.length >= 5 &&
            new Set(small.map((row) => row.date)).size >= 3 &&
            sum >= spend * 0.08
        ) {
            findings.push({
                kind: 'small',
                label,
                rows: small,
                amount: sum,
                percent: Math.round((sum / spend) * 100),
            });
        }
    }

    return findings.sort(
        (a, b) =>
            Number(b.kind === 'duplicate') - Number(a.kind === 'duplicate') ||
            b.amount - a.amount,
    );
}
