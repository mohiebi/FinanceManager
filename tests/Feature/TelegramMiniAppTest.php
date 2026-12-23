<?php

use App\Models\Category;
use App\Models\User;

function miniLaunch(int $age = 0): string
{
    $fields = ['auth_date' => now()->timestamp - $age, 'user' => '{"id":555222,"first_name":"A & B"}'];
    $secret = hash_hmac('sha256', 'test-token', 'WebAppData', true);
    $fields['hash'] = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nuser={$fields['user']}", $secret);

    return http_build_query($fields);
}

beforeEach(function () {
    config(['telegraph.mini_app_token' => 'test-token']);
});

test('the public launch page loads the Telegram bridge and dashboard shell', function () {
    $this->get(route('telegram.app'))->assertOk()
        ->assertSee('https://telegram.org/js/telegram-web-app.js', false)
        ->assertInertia(fn ($page) => $page->component('TelegramMiniApp')
            ->where('endpoint', route('telegram.app.data', [], false)));
});

test('mini app rejects missing, modified, expired and unlinked launches', function () {
    $url = route('telegram.app.data');
    $this->getJson($url)->assertUnauthorized();
    $this->withToken(miniLaunch().'a')->getJson($url)->assertUnauthorized();
    $this->withToken(miniLaunch(901))->getJson($url)->assertUnauthorized();
    $this->withToken(miniLaunch())->getJson($url)->assertForbidden();
});

test('mini app writes only to the linked account and returns its monthly totals and history', function () {
    $user = User::factory()->withModules()->create(['telegram_chat_id' => '555222']);
    $other = User::factory()->create();
    $category = Category::factory()->create(['user_id' => $user->id, 'type' => 'cost']);
    $this->actingAs($other)->withToken(miniLaunch());
    $data = ['title' => 'Lunch', 'type' => 'cost', 'amount' => '12.30', 'currency' => 'usd', 'occurred_at' => $user->localToday()->toDateString(), 'category_id' => $category->id];
    $this->postJson(route('telegram.app.store'), $data)->assertSuccessful();
    expect($user->transactions()->count())->toBe(1);
    $this->getJson(route('telegram.app.data'))->assertOk()->assertJsonPath('totals.usd.cost', 1230)->assertJsonPath('rows.0.title', 'Lunch');
    $user->update(['telegram_chat_id' => null]);
    $this->getJson(route('telegram.app.data'))->assertForbidden();
});
