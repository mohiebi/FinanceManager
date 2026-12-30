import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parsePrice, simulate } from '../../resources/js/lib/purchase.ts';

const { plan, cases } = JSON.parse(
    readFileSync(
        new URL('../fixtures/purchase-vectors.json', import.meta.url),
        'utf8',
    ),
);

test('browser and Telegram agree on the same purchase scenarios', () => {
    for (const entry of cases)
        assert.deepEqual(simulate(plan, entry.price), entry.expected);
});

test('localized prices reject malformed amounts, signs, zero and excessive precision', () => {
    assert.equal(parsePrice('۴۰٬۰۰۰٬۰۰۰', 'toman'), 40000000);
    assert.equal(parsePrice('١٢٫٥٠', 'eur'), 12.5);
    assert.equal(parsePrice('1.234,56', 'eur', 'de'), 1234.56);
    assert.equal(parsePrice('1.5', 'toman'), null);
    for (const value of ['0', '-1', '1.001', '1e9', '1,2', '9999999999999', ''])
        assert.equal(parsePrice(value, 'usd'), null);
});

test('negative balances and missing rates cannot produce a positive allowance', () => {
    assert.equal(simulate({ ...plan, available: false }, 20), null);
    const result = simulate(
        {
            ...plan,
            days: 1,
            rows: [{ kind: 'cost', amount: 3, future: null }],
            goals: [],
        },
        2,
    );
    assert.equal(result?.gap, 5);
    assert.equal(result?.after, 0);
});
