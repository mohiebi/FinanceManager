import assert from 'node:assert/strict';
import test from 'node:test';
import { averagePeriod, summarize } from '../../resources/js/lib/reportAverages.ts';

const key = iso => iso.slice(0, 7);
const months = ['2026-01', '2026-02', '2026-03'];
const rows = [
    { occurred_at: '2026-01-03', category_id: 1, amount: 120 },
    { occurred_at: '2026-03-05', category_id: 1, amount: 90 },
];
const result = period => summarize(rows, r => r.amount, period, months[2]);

test('counts empty months and separates month-to-date from the baseline', () => {
    const period = averagePeriod('2026-01-01', '2026-03-10', months, key, false);
    assert.equal(result(period).average, 60);
    assert.equal(result(period).categories[0].change, 50);
    assert.equal(result(averagePeriod('2026-01-01', '2026-03-10', months, key, true)).average, 70);
});

test('falls back to inclusive days when no month is complete', () => {
    const period = averagePeriod('2026-01-01', '2026-01-10', [months[0]], key, false);
    assert.equal(period.daily, true);
    assert.equal(summarize(rows.slice(0, 1), r => r.amount, period, months[0]).average, 12);
});

test('uses calendar boundaries supplied by the report', () => {
    const jalali = iso => iso < '2026-03-21' ? '1404-12' : iso < '2026-04-21' ? '1405-01' : '1405-02';
    const period = averagePeriod('2026-03-21', '2026-04-20', ['1405-01'], jalali, false);
    assert.equal(period.daily, false);
    assert.equal(period.divisor, 1);
});
