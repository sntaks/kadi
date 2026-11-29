<?php

namespace App\Sportsbook\Betting\Jackpot;

/**
 * The result of SuggestJackpot: the matches that came out on top (weakest favourite first) and what was left out.
 */
final readonly class JackpotSuggestion
{
    /**
     * @param  list<SuggestedMatch>  $matches
     * @param  int  $considered  Matches in the window with fresh 1X2 odds from enough bookmakers and all three probabilities.
     * @param  int  $aboveMaxFavourite  Of those, left out because the favourite is above the limit.
     * @param  int  $leagueFull  Of those, skipped because their league already had its share.
     */
    public function __construct(
        public SuggestRules $rules,
        public array $matches,
        public int $considered,
        public int $aboveMaxFavourite,
        public int $leagueFull,
    ) {}

    public function isComplete(): bool
    {
        return count($this->matches) === $this->rules->matches;
    }

    public function averageFavourite(): float
    {
        return $this->matches === [] ? 0.0 : $this->expectedCorrect() / count($this->matches);
    }

    public function highestFavourite(): float
    {
        return $this->matches === [] ? 0.0 : max(array_map(fn (SuggestedMatch $match): float => $match->favourite, $this->matches));
    }

    /** How many of the favourites are expected to win, in total. */
    public function expectedCorrect(): float
    {
        return array_sum(array_map(fn (SuggestedMatch $match): float => $match->favourite, $this->matches));
    }

    /** The chance that every favourite wins (the matches taken as independent). */
    public function allFavouritesChance(): float
    {
        return $this->matches === [] ? 0.0 : array_product(array_map(fn (SuggestedMatch $match): float => $match->favourite, $this->matches));
    }
}
