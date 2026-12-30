type Row = { category_id: number; occurred_at: string };
type Key = (iso: string) => string;

function shift(iso: string, days: number) {
    const date = new Date(iso + 'T00:00:00Z');
    date.setUTCDate(date.getUTCDate() + days);
    return date.toISOString().slice(0, 10);
}

export function averagePeriod(
    from: string, to: string, months: string[], key: Key, partial: boolean,
) {
    const included = new Set(months);
    if (!partial) {
        if (key(shift(from, -1)) === key(from)) included.delete(key(from));
        if (key(shift(to, 1)) === key(to)) included.delete(key(to));
    }
    const daily = included.size === 0;
    const divisor = daily
        ? 1 + Math.round((Date.parse(to) - Date.parse(from)) / 86400000)
        : included.size;

    return { daily, divisor, included, key };
}

export function summarize<T extends Row>(
    rows: T[], amount: (row: T) => number,
    period: ReturnType<typeof averagePeriod>, current: string,
) {
    const groups = new Map<number, { sum: number; current: number; past: number }>();
    let sum = 0;
    const pastCount = [...period.included].filter((month) => month < current).length;
    for (const row of rows) {
        const month = period.key(row.occurred_at.slice(0, 10));
        const value = amount(row);
        const group = groups.get(row.category_id) ?? { sum: 0, current: 0, past: 0 };
        if (period.daily || period.included.has(month)) {
            sum += value;
            group.sum += value;
            if (month < current) group.past += value;
        }
        if (month === current) group.current += value;
        groups.set(row.category_id, group);
    }

    return {
        average: sum / period.divisor,
        categories: [...groups].map(([id, group]) => ({
            id,
            average: group.sum / period.divisor,
            change: pastCount && group.past > 0
                ? Math.round((group.current * pastCount / group.past - 1) * 100)
                : null,
        })).sort((a, b) => b.average - a.average),
    };
}
