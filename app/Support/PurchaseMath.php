<?php

namespace App\Support;

class PurchaseMath
{
    /**
     * Telegram uses the unsealed plan. Mirror resources/js/lib/purchase.ts
     * in hundredths, reserving expenses and bills through month-end first.
     *
     * @param  array{days:int,rows:array,goals:array,available:bool}  $plan
     * @return array{status:string,balance:float,bills:float,reserve:float,before:float,after:float,limit:float,gap:float,date:?string,delays:array}|null
     */
    public static function simulate(array $plan, float $price): ?array
    {
        if (! $plan['available']) {
            return null;
        }

        $balance = $bills = $reserve = 0;
        $future = $goals = [];
        $days = $plan['days'];
        $cost = (int) round($price * 100);
        foreach ($plan['rows'] as $row) {
            if (! is_numeric($row['amount'])) {
                return null;
            }
            $amount = (int) round($row['amount'] * 100);
            if ($row['future']) {
                $future[] = [$row['future'], $amount];
            } elseif ($row['kind'] === 'bill') {
                $bills += $amount;
            } else {
                $balance += $row['kind'] === 'income' ? $amount : -$amount;
            }
        }

        foreach ($plan['goals'] as $goal) {
            $remaining = round($goal['target'] - array_sum($goal['holdings']), 8);
            if ($remaining <= 0) {
                continue;
            }
            if ($goal['price'] <= 0) {
                return null;
            }
            $span = min($goal['days'], $days);
            $portion = (int) round($remaining * $goal['price'] * 100 * $span / $goal['days']);
            if ($portion === 0) {
                continue;
            }

            $reserve += $portion;
            $goals[] = [$goal['title'], $span];
        }

        $cash = $balance - $bills;
        $free = $cash - $reserve;
        $gap = max(0, $cost - $free);
        $date = null;
        $needed = $gap;
        foreach ($future as [$day, $amount]) {
            $needed -= $amount;
            if ($gap > 0 && $needed <= 0) {
                $date = $day;
                break;
            }
        }

        // Only the extra loss caused by the purchase, split proportionally.
        $lost = min($reserve, max(0, $cash)) - min($reserve, max(0, $cash - $cost));
        $delays = [];
        if ($lost > 0) {
            foreach ($goals as [$title, $span]) {
                $delays[] = ['title' => $title, 'days' => (int) ceil($lost * $span / $reserve)];
            }
        }

        return [
            'status' => $cost > $cash ? 'over' : ($cost >= $free ? 'tight' : 'fits'),
            'balance' => $balance / 100,
            'bills' => $bills / 100,
            'reserve' => $reserve / 100,
            'before' => max(0, $free) / 100 / $days,
            'after' => max(0, $free - $cost) / 100 / $days,
            'limit' => max(0, $free) / 100,
            'gap' => $gap / 100,
            'date' => $date,
            'delays' => $delays,
        ];
    }
}
