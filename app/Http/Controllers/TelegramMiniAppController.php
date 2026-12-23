<?php

namespace App\Http\Controllers;

use App\Enums\Currency;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\TransactionResource;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TelegramMiniAppController extends Controller
{
    public function show(): Response
    {
        return Inertia::render('TelegramMiniApp', [
            'endpoint' => route('telegram.app.data', [], false),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $user = $request->user();
        $today = $user->localToday();
        $history = $user->transactions()->with('category')->latest('occurred_at')->latest('id')->simplePaginate(25);
        $payload = [
            'rows' => TransactionResource::collection($history->items())->resolve($request),
            'more' => $history->hasMorePages(),
        ];

        if ($history->currentPage() === 1) {
            $totals = [];
            foreach ($user->transactions()->whereBetween('occurred_at', [$today->startOfMonth()->toDateString(), $today->toDateString()])->cursor() as $row) {
                $currency = $row->currency->value;
                $totals[$currency] ??= ['cost' => 0, 'income' => 0];
                $totals[$currency][$row->type->value] += (int) round((float) $row->amount * 100);
            }
            $payload += [
                'today' => $today->toDateString(),
                'currency' => $user->default_currency ?: Currency::Usd->value,
                'currencies' => Currency::cases(),
                'totals' => $totals,
                'categories' => CategoryResource::groupedByType(Category::availableFor($user)->with('parent')->get(), $request),
            ];
        }

        return response()->json($payload);
    }
}
