<?php

namespace Tests\Support;

use App\Sportsbook\Enums\MarketStatus;
use App\Sportsbook\Models\Competition;
use App\Sportsbook\Models\Fixture;
use App\Sportsbook\Models\Market;
use App\Sportsbook\Models\Selection;
use Carbon\CarbonInterface;

/**
 * Builds a fixture with a 1X2 market for the jackpot suggestion tests. `$probabilities` are the fair probabilities
 * for home, draw and away (they need not add up to 1); null leaves that selection out.
 */
class SuggestJackpotFixtures
{
    /**
     * @param  array{0: ?float, 1: ?float, 2: ?float}  $probabilities
     * @param  array<string, mixed>  $market
     * @param  array<string, mixed>  $fixture
     */
    public static function match(Competition $competition, CarbonInterface $kicksOffAt, array $probabilities, array $market = [], array $fixture = []): Fixture
    {
        $fixture = Fixture::factory()->for($competition)->create([...$fixture, 'kicks_off_at' => $kicksOffAt]);
        $market = Market::factory()->for($fixture)->create([...['status' => MarketStatus::Open], ...$market]);

        foreach (['home', 'draw', 'away'] as $index => $outcome) {
            if ($probabilities[$index] !== null) {
                Selection::factory()->for($market)->create([
                    'outcome' => $outcome,
                    'fair_probability' => $probabilities[$index],
                    'feed_price' => round(1 / max($probabilities[$index], 0.01), 2),
                ]);
            }
        }

        return $fixture;
    }
}
