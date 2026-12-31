<?php

namespace App\Http\Controllers;

use App\Actions\Transactions\BuildPurchasePlan;
use App\Support\CurrencyPreference;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PurchasePlanController extends Controller
{
    public function __invoke(Request $request, BuildPurchasePlan $plan): JsonResponse
    {
        return response()->json($plan->handle($request->user(), CurrencyPreference::resolve($request)))
            ->header('Cache-Control', 'private, no-store');
    }
}
