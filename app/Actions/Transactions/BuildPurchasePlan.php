<?php

namespace App\Actions\Transactions;

use App\Actions\Goals\BuildGoalProgress;
use App\Enums\AssetType;
use App\Enums\Currency;
use App\Enums\Feature;
use App\Enums\TransactionType;
use App\Models\BillOccurrence;
use App\Models\User;
use App\Services\AssetPriceService;
use App\Support\CalendarDates;
use App\Support\FrontendLocalization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class BuildPurchasePlan
{
    public function __construct(
        private readonly AssetPriceService $prices,
        private readonly CurrencyConverter $converter,
        private readonly BuildGoalProgress $goals,
    ) {}

    /**
     * Monetary values stay sealed for vault users. Only public prices and dates
     * are needed to prepare the same simulation in the browser.
     *
     * @return array{days:int, rows:list<array<string,mixed>>, goals:list<array<string,mixed>>, rates:array<string,float>, available:bool}
     */
    public function handle(User $user, Currency $currency): array
    {
        $today = $user->localToday();
        $calendar = FrontendLocalization::normalizeCalendar($user->calendar);
        $start = CalendarDates::monthStart($today, $calendar);
        $end = $start->addDays(CalendarDates::daysInMonth($today, $calendar) - 1);
        $days = (int) $today->diffInDays($end) + 1;
        $vault = $user->vaultIsArmed();
        $rows = [];
        $features = $user->featureSet();

        $transactions = $user->transactions()
            ->whereBetween('occurred_at', [$start->toDateString(), $end->toDateString()])
            ->orderBy('occurred_at')->get();

        foreach ($transactions as $transaction) {
            $income = $transaction->type === TransactionType::Income;
            $date = $transaction->occurred_at->toDateString();
            $rows[] = [
                'kind' => $income ? 'income' : 'cost',
                'future' => $income && $date > $today->toDateString() ? $date : null,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency->value,
            ];
        }

        if ($features->enabled(Feature::Bills)) {
            $due = BillOccurrence::query()->whereNull('paid_at')
                ->where('due_date', '<=', $end->toDateString())
                ->whereHas('bill', fn (Builder $query) => $query->where('user_id', $user->id)->where('is_active', true))
                ->with('bill')->get();

            foreach ($due as $occurrence) {
                $rows[] = [
                    'kind' => 'bill',
                    'future' => null,
                    'amount' => $occurrence->bill->amount,
                    'currency' => $occurrence->bill->currency,
                ];
            }
        }

        $rates = [];
        $available = true;
        foreach ($rows as &$row) {
            $from = Currency::tryFrom((string) $row['currency']);
            if ($from === $currency) {
                continue;
            }

            $rates['tomanPerUsd'] ??= $this->prices->priceFor(AssetType::Usd);
            $needsEuro = $from === Currency::Eur || $currency === Currency::Eur;
            if ($needsEuro) {
                $rates['tomanPerEur'] ??= $this->prices->priceFor(AssetType::Eur);
            }

            if (! $from || $rates['tomanPerUsd'] <= 0 || ($needsEuro && $rates['tomanPerEur'] <= 0)) {
                $available = false;
                break;
            }

            if (! $vault) {
                $row['amount'] = $this->converter->convert($row['amount'], $from, $currency);
                $row['currency'] = $currency->value;
            }
        }
        unset($row);

        $goals = $features->enabled(Feature::Goals) ? $this->goalTargets($user, $today, $currency) : [];

        $rates += ['tomanPerUsd' => 0.0, 'tomanPerEur' => 0.0];

        return compact('days', 'rows', 'goals', 'rates', 'available');
    }

    /** @return list<array{title:mixed,target:mixed,holdings:array,price:float,days:int}> */
    private function goalTargets(User $user, CarbonImmutable $today, Currency $currency): array
    {
        $goals = $this->goals->goalsFor($user)->whereNull('achieved_on');
        if ($goals->isEmpty()) {
            return [];
        }

        $holdings = $user->investments()->whereIn('investment_asset_id', $goals->pluck('investment_asset_id'))
            ->where('occurred_at', '<=', $today->toDateString())->get()->groupBy('investment_asset_id');

        // Preserve sub-cent unit prices until the goal quantity is applied.
        $tomanPerUnit = match ($currency) {
            Currency::Toman => 1.0,
            Currency::Usd => $this->prices->priceFor(AssetType::Usd),
            Currency::Eur => $this->prices->priceFor(AssetType::Eur),
        };
        $targets = [];
        foreach ($goals as $goal) {
            $deadline = CarbonImmutable::parse($goal->target_date->toDateString(), $today->timezone);
            $targets[] = [
                'title' => $goal->title,
                'target' => $goal->target_quantity,
                'holdings' => $holdings->get($goal->investment_asset_id, collect())->pluck('quantity')->all(),
                'price' => $tomanPerUnit > 0 ? $this->prices->priceFor($goal->asset) / $tomanPerUnit : 0.0,
                'days' => max(1, (int) $today->diffInDays($deadline)),
            ];
        }

        return $targets;
    }
}
