import assert from 'node:assert/strict';
import { test } from 'node:test';
import {
    detectLeaks,
    ninetyDayStart,
} from '../../resources/js/lib/moneyLeaks.ts';
import type { Expense } from '../../resources/js/lib/moneyLeaks.ts';

function cost(
    id: number,
    date: string,
    amount: number,
    fields: Partial<Expense> = {},
): Expense {
    return {
        id,
        date,
        amount,
        original: amount,
        title: 'Internet',
        currency: 'usd',
        category: 'Bills',
        categoryId: 12,
        ...fields,
    };
}
const scan = (rows: Expense[]) => detectLeaks(rows, '2026-01-01', '2026-03-31');

test('duplicate groups match normalized titles and only count extra charges', () => {
    const result = scan([
        cost(1, '2026-02-02', 15, { title: '  كيک  روز' }),
        cost(2, '2026-02-02', 15, { title: 'کیک روز' }),
        cost(3, '2026-02-02', 15, { title: 'کیک روز' }),
        cost(4, '2026-02-02', 15, { title: 'کیک روز', currency: 'eur' }),
        cost(5, '2026-02-02', 15, { title: 'کیک روز', categoryId: null }),
        cost(6, '2026-02-02', 15, { title: 'کیک روز', original: 17 }),
        cost(7, '2026-02-03', 15, { title: 'کیک روز' }),
    ]);
    assert.equal(result.length, 1);
    assert.equal(result[0].kind, 'duplicate');
    assert.equal(result[0].amount, 30);
    assert.deepEqual(
        result[0].rows.map((row) => row.id),
        [1, 2, 3],
    );
});

test('same-day duplicates do not distort a monthly series and exchange rates are not price rises', () => {
    const result = scan([
        cost(3, '2026-03-31', 25, { original: 10 }),
        cost(1, '2026-01-31', 10),
        cost(2, '2026-02-28', 10),
        cost(4, '2026-02-28', 10),
    ]);
    assert.deepEqual(
        result.map((f) => f.kind),
        ['duplicate', 'recurring'],
    );
    assert.equal(result[1].amount, 25);
    assert.equal(result[1].rows.length, 3);
});

test('a ten percent native price increase is flagged with the latest amount', () => {
    const result = scan([
        cost(1, '2026-01-07', 10),
        cost(2, '2026-02-07', 10),
        cost(3, '2026-03-07', 11),
    ]);
    assert.equal(result[0].kind, 'increase');
    assert.equal(result[0].percent, 10);
    assert.equal(result[0].amount, 11);
});

test('blank titles, stale series, irregular payments and out-of-range entries do not trigger subscriptions', () => {
    assert.deepEqual(
        scan([
            cost(1, '2026-01-01', 10),
            cost(2, '2026-01-26', 10),
            cost(3, '2026-02-20', 10),
        ]),
        [],
    );
    assert.deepEqual(
        scan([
            cost(1, '2026-01-02', 10),
            cost(2, '2026-01-20', 10),
            cost(3, '2026-03-28', 10),
        ]),
        [],
    );
    assert.deepEqual(
        scan([
            cost(1, '2026-02-01', 10, { title: '' }),
            cost(2, '2026-02-01', 10, { title: ' ' }),
            cost(3, '2026-04-01', 10),
            cost(4, '2026-04-01', 10),
        ]),
        [],
    );
});

test('category spikes compare equal trailing windows and require three recent spending days', () => {
    const rows = [
        cost(1, '2026-03-01', 30),
        cost(2, '2026-03-08', 15),
        cost(3, '2026-03-11', 15),
        cost(4, '2026-03-14', 15),
    ];
    const [result] = detectLeaks(rows, '2026-03-01', '2026-03-14');
    assert.equal(result.kind, 'spike');
    assert.equal(result.percent, 50);
    assert.equal(result.days, 7);
    assert.equal(result.amount, 15);
    assert.deepEqual(
        detectLeaks(
            [rows[0], cost(5, '2026-03-13', 100)],
            '2026-03-01',
            '2026-03-14',
        ),
        [],
    );
});

test('small purchases add up by category without counting possible copies twice', () => {
    const purchases = Array.from({ length: 5 }, (_, i) =>
        cost(i + 1, '2026-03-0' + (i + 1), 2),
    );
    const result = scan([
        ...purchases,
        cost(6, '2026-03-05', 2),
        cost(7, '2026-02-01', 90, { categoryId: 1 }),
    ]);
    assert.deepEqual(
        result.map((f) => f.kind),
        ['duplicate', 'small', 'spike'],
    );
    assert.equal(result[1].percent, 10);
    assert.equal(result[1].amount, 10);
    assert.equal(result[1].rows.length, 5);
    // March 1 belongs to the previous 30 days. March 2–5 total 8, not 10.
    assert.equal(result[2].amount, 6);
    assert.equal(result[2].percent, 300);
    assert.equal(result[2].rows.length, 5);
});

test('ninety day extension includes the end date and respects leap years', () => {
    assert.equal(ninetyDayStart('2026-03-31'), '2026-01-01');
    assert.equal(ninetyDayStart('2024-03-31'), '2024-01-02');
});
