<?php

use App\Support\PurchaseMath;

test('purchase estimates match the shared browser scenarios', function () {
    $vectors = json_decode(file_get_contents(__DIR__.'/../fixtures/purchase-vectors.json'), true, flags: JSON_THROW_ON_ERROR);
    foreach ($vectors['cases'] as $case) {
        expect(PurchaseMath::simulate($vectors['plan'], $case['price']))->toEqual($case['expected']);
    }
});

test('missing quotes never make obligations appear free', function () {
    $plan = ['days' => 1, 'rows' => [], 'goals' => [], 'available' => false];
    expect(PurchaseMath::simulate($plan, 1))->toBeNull();
    $plan['available'] = true;
    $plan['goals'][] = ['target' => 1, 'holdings' => [], 'price' => 0];
    expect(PurchaseMath::simulate($plan, 1))->toBeNull();
});
