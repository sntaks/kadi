<?php

use App\Sportsbook\Catalogue\MarketTabs;
use App\Sportsbook\Enums\MarketType;
use App\Sportsbook\Models\Market;
use App\Sportsbook\Models\Selection;

test('a handicap line without odds is left out, and its tab too when no line is priced', function () {
    $fixture = pricedFixture();
    $priced = Market::factory()->for($fixture)->create(['type' => MarketType::Spreads, 'key' => 'spreads:-0.5', 'line' => -0.5]);
    Selection::factory()->for($priced)->create(['outcome' => 'home', 'feed_price' => '1.90']);
    Selection::factory()->for($priced)->create(['outcome' => 'away', 'feed_price' => '1.95']);
    $empty = Market::factory()->for($fixture)->create(['type' => MarketType::Spreads, 'key' => 'spreads:-1.5', 'line' => -1.5]);
    Selection::factory()->for($empty)->create(['outcome' => 'home', 'feed_price' => null]);
    Selection::factory()->for($empty)->create(['outcome' => 'away', 'feed_price' => null]);

    $tabs = MarketTabs::group($fixture->markets()->with('selections')->get());

    expect($tabs['handicap']->pluck('id')->all())->toBe([$priced->id]);

    $priced->selections()->update(['feed_price' => null]);

    expect(MarketTabs::group($fixture->markets()->with('selections')->get())->keys()->all())->toBe(['main']);
});
