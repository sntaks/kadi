<?php

namespace App\Sportsbook\Betting\Jackpot;

use Carbon\CarbonImmutable;

/**
 * One match SuggestJackpot picked. Probabilities are Kadi's fair probabilities scaled to add up to 1.
 */
final readonly class SuggestedMatch
{
    /**
     * @param  array{home: float, draw: float, away: float}  $probabilities
     * @param  array{home: ?string, draw: ?string, away: ?string}  $prices  Offered prices.
     * @param  'home'|'draw'|'away'  $pick  The favourite.
     */
    public function __construct(
        public int $fixtureId,
        public string $name,
        public int $competitionId,
        public string $competition,
        public CarbonImmutable $kicksOffAt,
        public array $probabilities,
        public array $prices,
        public string $pick,
        public float $favourite,
        public float $entropy,
        public int $bookmakers,
    ) {}
}
