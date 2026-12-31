import type { CurrencyCode } from './money';

export type PurchasePlan = {
    days: number;
    rows: {
        kind: 'income' | 'cost' | 'bill';
        amount: number;
        future: string | null;
    }[];
    goals: {
        title: string;
        target: number;
        holdings: number[];
        price: number;
        days: number;
    }[];
    available: boolean;
};

export function parsePrice(
    text: string,
    currency: CurrencyCode,
    locale = 'en',
): number | null {
    if (
        locale === 'de' &&
        /^(?:\d+|\d{1,3}(?:\.\d{3})+)(?:,\d{1,2})?$/.test(text.trim())
    ) {
        text = text.replaceAll('.', '').replace(',', '.');
    }

    const value = text
        .trim()
        .replace(/[۰-۹٠-٩]/g, (digit) => String(digit.charCodeAt(0) % 16))
        .replace(/٫/g, '.')
        .replace(/[٬،]/g, ',');

    if (
        !/^(?:\d+|\d{1,3}(?:,\d{3})+)(?:\.\d{1,2})?$/.test(value) ||
        (currency === 'toman' && value.includes('.'))
    ) {
        return null;
    }

    const price = Number(value.replaceAll(',', ''));

    return price > 0 && price <= 999999999999 ? price : null;
}

// Mirror PurchaseMath in integer hundredths. Future income can set a date,
// but cannot fund today's purchase.
export function simulate(plan: PurchasePlan, price: number) {
    if (!plan.available) {
        return null;
    }

    let balance = 0,
        bills = 0,
        reserve = 0;
    const cost = Math.round(price * 100);
    const future: { day: string; amount: number }[] = [];
    const goals: { title: string; span: number }[] = [];

    for (const row of plan.rows) {
        if (!Number.isFinite(row.amount)) {
            return null;
        }

        const amount = Math.round(row.amount * 100);

        if (row.future) {
            future.push({ day: row.future, amount });
        } else if (row.kind === 'bill') {
            bills += amount;
        } else {
            balance += row.kind === 'income' ? amount : -amount;
        }
    }

    for (const goal of plan.goals) {
        const remaining = Number(
            (goal.target - goal.holdings.reduce((a, b) => a + b, 0)).toFixed(8),
        );

        if (remaining <= 0) {
            continue;
        }

        if (!Number.isFinite(remaining) || goal.price <= 0) {
            return null;
        }

        const span = Math.min(plan.days, goal.days);
        const portion = Math.round(
            Number(
                ((remaining * goal.price * 100 * span) / goal.days).toPrecision(
                    15,
                ),
            ),
        );

        if (portion === 0) {
            continue;
        }

        reserve += portion;
        goals.push({ title: goal.title, span });
    }

    const cash = balance - bills;
    const free = cash - reserve;
    const gap = Math.max(0, cost - free);
    let date: string | null = null;
    let needed = gap;

    for (const entry of future) {
        needed -= entry.amount;

        if (gap > 0 && needed <= 0) {
            date = entry.day;
            break;
        }
    }

    const lost =
        Math.min(reserve, Math.max(0, cash)) -
        Math.min(reserve, Math.max(0, cash - cost));

    return {
        status: cost > cash ? 'over' : cost >= free ? 'tight' : 'fits',
        balance: balance / 100,
        bills: bills / 100,
        reserve: reserve / 100,
        before: Math.max(0, free) / 100 / plan.days,
        after: Math.max(0, free - cost) / 100 / plan.days,
        limit: Math.max(0, free) / 100,
        gap: gap / 100,
        date,
        delays:
            lost > 0
                ? goals.map((goal) => ({
                      title: goal.title,
                      days: Math.ceil((lost * goal.span) / reserve),
                  }))
                : [],
    };
}
