<?php

use App\Sportsbook\Betting\Jackpot\SuggestJackpot;
use App\Sportsbook\Betting\Jackpot\SuggestRules;
use App\Sportsbook\Enums\FixtureStatus;
use App\Sportsbook\Enums\MarketStatus;
use App\Sportsbook\Models\Competition;
use App\Sportsbook\Models\Sport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Tests\Support\SuggestJackpotFixtures as Suggest;

beforeEach(function () {
    $this->travelTo(Date::parse('2026-12-01 09:00', 'UTC'));

    $this->football = Sport::factory()->configured('football')->create();
    $this->league = Competition::factory()->synced()->for($this->football)->create(['name' => 'Premier League']);
    $this->from = CarbonImmutable::parse('2026-12-05 00:00', 'UTC');
    $this->to = CarbonImmutable::parse('2026-12-07 23:59:59', 'UTC');
    $this->kickoff = CarbonImmutable::parse('2026-12-06 15:00', 'UTC');
    $this->suggest = fn (?SuggestRules $rules = null) => app(SuggestJackpot::class)->handle($this->from, $this->to, $rules ?? new SuggestRules(17, 0.5, 3));
});

test('only synced football is suggested', function () {
    $match = Suggest::match($this->league, $this->kickoff, [0.4, 0.3, 0.3]);
    Suggest::match(Competition::factory()->synced()->for(Sport::factory()->configured('basketball'))->create(), $this->kickoff, [0.4, 0.3, 0.3]);
    Suggest::match(Competition::factory()->for($this->football)->create(), $this->kickoff, [0.4, 0.3, 0.3]);

    expect(array_column(($this->suggest)()->matches, 'fixtureId'))->toBe([$match->id]);
});

test('a match without fresh, open, well-priced 1X2 odds is left out', function (array $market, array $fixture, array $probabilities) {
    Suggest::match($this->league, $this->kickoff, $probabilities, $market, $fixture);
    $kept = Suggest::match($this->league, $this->kickoff, [0.4, 0.3, 0.3]);

    expect(array_column(($this->suggest)()->matches, 'fixtureId'))->toBe([$kept->id]);
})->with([
    'suspended' => [['status' => MarketStatus::Suspended], [], [0.4, 0.3, 0.3]],
    'priced too long ago' => [['priced_at' => Date::parse('2026-11-30 06:00', 'UTC')], [], [0.4, 0.3, 0.3]],
    'never priced' => [['priced_at' => null], [], [0.4, 0.3, 0.3]],
    'too few bookmakers' => [['bookmaker_count' => 2], [], [0.4, 0.3, 0.3]],
    'cancelled' => [[], ['status' => FixtureStatus::Cancelled], [0.4, 0.3, 0.3]],
    'a selection missing' => [[], [], [0.4, 0.3, null]],
    'a probability missing' => [[], [], [0.4, null, 0.3]],
]);

test('a match that has kicked off is left out', function () {
    $window = Date::parse('2026-11-30 00:00', 'UTC');
    Suggest::match($this->league, Date::parse('2026-12-01 08:00', 'UTC'), [0.4, 0.3, 0.3]);

    $suggestion = app(SuggestJackpot::class)->handle(CarbonImmutable::instance($window), $this->to, new SuggestRules(17, 0.5, 3));

    expect($suggestion->matches)->toBe([]);
});

test('probabilities are scaled to add up to 1', function () {
    Suggest::match($this->league, $this->kickoff, [0.5, 0.3, 0.4]);

    $match = ($this->suggest)(new SuggestRules(17, 0.6, 3))->matches[0];

    expect($match->pick)->toBe('home')
        ->and($match->favourite)->toEqualWithDelta(0.5 / 1.2, 1e-9)
        ->and(array_sum($match->probabilities))->toEqualWithDelta(1.0, 1e-9);
});

test('the weakest favourite comes first, then the higher entropy, the earlier kick-off and the lower id', function () {
    $strong = Suggest::match($this->league, $this->kickoff, [0.48, 0.27, 0.25]);
    $flatter = Suggest::match($this->league, $this->kickoff, [0.4, 0.3, 0.3]);
    $lopsided = Suggest::match($this->league, $this->kickoff, [0.4, 0.4, 0.2]);
    $later = Suggest::match($this->league, $this->kickoff->addHour(), [0.4, 0.3, 0.3]);
    $sameTime = Suggest::match($this->league, $this->kickoff, [0.4, 0.3, 0.3]);

    $ids = array_column(($this->suggest)(new SuggestRules(17, 0.5, 10))->matches, 'fixtureId');

    expect($ids)->toBe([$flatter->id, $sameTime->id, $later->id, $lopsided->id, $strong->id]);
});

test('a full league is skipped and the list is filled from further down, not cut short', function () {
    $other = Competition::factory()->synced()->for($this->football)->create();
    $a = collect([0.34, 0.35, 0.36])->map(fn (float $favourite) => Suggest::match($this->league, $this->kickoff, [$favourite, (1 - $favourite) / 2, (1 - $favourite) / 2]));
    $b = collect([0.45, 0.46])->map(fn (float $favourite) => Suggest::match($other, $this->kickoff, [$favourite, (1 - $favourite) / 2, (1 - $favourite) / 2]));

    $suggestion = ($this->suggest)(new SuggestRules(4, 0.5, 2));

    expect(array_column($suggestion->matches, 'fixtureId'))->toBe([$a[0]->id, $a[1]->id, $b[0]->id, $b[1]->id])
        ->and($suggestion->isComplete())->toBeTrue()
        ->and($suggestion->leagueFull)->toBe(1);
});

test('a favourite above the limit is left out and counted', function () {
    $kept = Suggest::match($this->league, $this->kickoff, [0.5, 0.3, 0.2]);
    Suggest::match($this->league, $this->kickoff, [0.51, 0.3, 0.19]);

    $suggestion = ($this->suggest)(new SuggestRules(17, 0.5, 3));

    expect(array_column($suggestion->matches, 'fixtureId'))->toBe([$kept->id])
        ->and($suggestion->considered)->toBe(2)
        ->and($suggestion->aboveMaxFavourite)->toBe(1)
        ->and($suggestion->isComplete())->toBeFalse();
});

test('the window includes both ends and nothing outside them', function () {
    $atStart = Suggest::match($this->league, $this->from, [0.4, 0.3, 0.3]);
    $atEnd = Suggest::match($this->league, $this->to, [0.4, 0.3, 0.3]);
    Suggest::match($this->league, $this->from->subSecond(), [0.4, 0.3, 0.3]);
    Suggest::match($this->league, $this->to->addSecond(), [0.4, 0.3, 0.3]);

    expect(array_column(($this->suggest)()->matches, 'fixtureId'))->toEqualCanonicalizing([$atStart->id, $atEnd->id]);
});

test('the figures follow from the favourites picked', function () {
    Suggest::match($this->league, $this->kickoff, [0.5, 0.3, 0.2]);
    Suggest::match($this->league, $this->kickoff, [0.4, 0.3, 0.3]);

    $suggestion = ($this->suggest)();

    expect($suggestion->expectedCorrect())->toEqualWithDelta(0.9, 1e-9)
        ->and($suggestion->averageFavourite())->toEqualWithDelta(0.45, 1e-9)
        ->and($suggestion->highestFavourite())->toEqualWithDelta(0.5, 1e-9)
        ->and($suggestion->allFavouritesChance())->toEqualWithDelta(0.2, 1e-9);
});
