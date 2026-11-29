<?php

namespace App\Sportsbook\Betting\Jackpot;

/**
 * What SuggestJackpot looks for: how many matches, the highest favourite probability allowed (0 to 1) and the most
 * matches from one league.
 */
final readonly class SuggestRules
{
    public function __construct(
        public int $matches,
        public float $maxFavourite,
        public int $maxPerLeague,
    ) {}

    public static function fromConfig(?int $matches = null, ?float $maxFavourite = null, ?int $maxPerLeague = null): self
    {
        $tiers = array_keys((array) config('sportsbook.jackpot.prize_tiers'));

        return new self(
            $matches ?? (int) max($tiers ?: [(int) config('sportsbook.jackpot.max_matches')]),
            $maxFavourite ?? (float) config('sportsbook.jackpot.suggest.max_favourite'),
            $maxPerLeague ?? (int) config('sportsbook.jackpot.suggest.max_per_league'),
        );
    }
}
