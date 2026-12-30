<?php

use App\Enums\Feature;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Support\PurchaseMath;
use App\Telegraph\TelegramHandler;
use DefStudio\Telegraph\Models\TelegraphChat;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->travelTo(now()->parse('2026-07-22 12:00:00'));
});

test('only signed in users can open the purchase planner', function () {
    $this->getJson(route('purchase-plan'))->assertUnauthorized();
});

test('purchase plan scopes all outstanding bills, goals and transactions to the user and period', function () {
    $user = User::factory()->withModules()->create(['calendar' => 'gregorian']);
    config(['services.tgju.enabled' => true]);
    Cache::put('asset-prices.tgju', ['usd' => 100, 'gold_750' => 200], now()->addMinutes(5));
    Transaction::factory()->income()->for($user)->create(['amount' => 20, 'currency' => 'usd', 'occurred_at' => '2026-07-01']);
    Transaction::factory()->income()->for($user)->create(['amount' => 300, 'occurred_at' => '2026-07-30']);
    Transaction::factory()->cost()->for($user)->create(['amount' => 100, 'occurred_at' => '2026-07-31']);
    Transaction::factory()->income()->for($user)->create(['occurred_at' => '2026-06-30']);
    Transaction::factory()->income()->create(['occurred_at' => '2026-07-22']);
    foreach (['2026-06-01', '2026-07-01', '2026-07-22', '2026-07-31', '2026-08-01', '2026-07-14'] as $due) {
        $bill = $user->bills()->create(['currency' => 'toman', 'amount' => 50, 'title' => 'Bill', 'recurrence_type' => 'one_time', 'due_date' => $due]);
        $bill->occurrences()->create(['due_date' => $due, 'paid_at' => $due === '2026-07-14' ? now() : null]);
    }
    $goal = SavingsGoal::factory()->for($user)->started(5, 20)->create();
    $user->investments()->create(['investment_asset_id' => $goal->investment_asset_id, 'asset_type' => 'gold_750', 'kind' => 'buy', 'quantity' => 1, 'occurred_at' => '2026-07-10']);

    $plan = $this->actingAs($user)->getJson(route('purchase-plan', ['currency' => 'toman']))
        ->assertOk()->assertJsonCount(7, 'rows')->assertJsonPath('days', 10)
        ->assertJsonCount(1, 'goals')->json();
    $result = PurchaseMath::simulate($plan, 1750);
    expect($result['balance'])->toEqual(1900)
        ->and($result['bills'])->toEqual(200)
        ->and($result['reserve'])->toEqual(200)
        ->and($result['date'])->toBe('2026-07-30')
        ->and($goal->fresh()->achieved_on)->toBeNull()
        ->and($user->transactions()->count())->toBe(4);
});

test('small asset prices are multiplied by goal quantity before currency rounding', function () {
    $user = User::factory()->withModules(Feature::Goals)->create(['calendar' => 'gregorian']);
    config(['services.tgju.enabled' => true]);
    Cache::put('asset-prices.tgju', ['usd' => 100000, 'gold_750' => 100], now()->addMinutes(5));
    SavingsGoal::factory()->for($user)->started(5, 10)->create(['target_quantity' => 5000]);

    $plan = $this->actingAs($user)->getJson(route('purchase-plan', ['currency' => 'usd']))->assertOk()->json();
    expect(PurchaseMath::simulate($plan, 1)['reserve'])->toEqual(5);
});

test('the Jalali period ends on the local last day and skips disabled modules', function () {
    $this->travelTo(now()->parse('2026-04-19 22:00:00 UTC'));
    $user = User::factory()->withoutModules(Feature::Goals, Feature::Bills)
        ->create(['calendar' => 'jalali', 'timezone' => 'Asia/Tehran']);
    foreach (['2026-03-20', '2026-03-21', '2026-04-20', '2026-04-21'] as $date) {
        Transaction::factory()->income()->for($user)->create(['occurred_at' => $date]);
    }
    SavingsGoal::factory()->for($user)->create();
    $bill = $user->bills()->create(['title' => 'Disabled', 'amount' => 80, 'currency' => 'toman', 'recurrence_type' => 'one_time', 'due_date' => '2026-04-20']);
    $bill->occurrences()->create(['due_date' => '2026-04-20']);
    $this->actingAs($user)->getJson(route('purchase-plan', ['currency' => 'toman']))
        ->assertOk()->assertJsonPath('days', 1)->assertJsonCount(2, 'rows')
        ->assertJsonPath('rows.1.future', null)->assertJsonCount(0, 'goals');
});

test('telegram can retry a price in Persian without recording a purchase', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]])]);
    $user = User::factory()->withModules(Feature::TelegramBot)->create(['telegram_chat_id' => '456777', 'locale' => 'fa', 'default_currency' => 'toman']);
    Transaction::factory()->income()->for($user)->create(['amount' => 5000, 'occurred_at' => now()]);
    $handler = new TelegramHandler;
    $chat = TelegraphChat::factory()->create(['chat_id' => $user->telegram_chat_id]);
    (new ReflectionProperty($handler, 'chat'))->setValue($handler, $chat);
    $handler->afford('-100');
    expect($chat->storage()->get('afford_user'))->toEqual($user->id);
    (new ReflectionMethod($handler, 'handleChatMessage'))->invoke($handler, str('۱٬۲۰۰'));
    $message = collect(Http::recorded())->last()[0]->data()['text'];
    expect($message)->toContain(__('purchase.fits', [], 'fa'))->toContain('1,200')
        ->and($chat->storage()->get('afford_user'))->toBeEmpty()
        ->and($user->transactions()->count())->toBe(1);
});
