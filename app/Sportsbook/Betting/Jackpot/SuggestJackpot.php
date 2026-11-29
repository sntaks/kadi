<?php

namespace App\Sportsbook\Betting\Jackpot;

use App\Sportsbook\Enums\MarketStatus;
use App\Sportsbook\Models\Fixture;
use App\Sportsbook\Models\Market;
use App\Sportsbook\Models\Selection;
use App\Sportsbook\Support\SportProfile;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Suggests the matches for a jackpot: the football matches in a window whose favourite is weakest, so the jackpot
 * is hard to win. Reads only; DraftJackpot makes the draft.
 *
 * A match counts when its 1X2 market is open, freshly priced by enough bookmakers and has all three probabilities.
 * Ranked by the favourite's probability (lowest first), then the higher entropy, the earlier kick-off and the id.
 */
class SuggestJackpot
{
    private const OUTCOMES = ['home', 'draw', 'away'];

    public function handle(CarbonImmutable $from, CarbonImmutable $to, SuggestRules $rules): JackpotSuggestion
    {
        $candidates = $this->candidates($from->utc(), $to->utc());

        $withinFavourite = array_values(array_filter($candidates, fn (SuggestedMatch $match): bool => $match->favourite <= $rules->maxFavourite));

        usort($withinFavourite, fn (SuggestedMatch $a, SuggestedMatch $b): int => [$a->favourite, -$a->entropy, $a->kicksOffAt->getTimestamp(), $a->fixtureId]
            <=> [$b->favourite, -$b->entropy, $b->kicksOffAt->getTimestamp(), $b->fixtureId]);

        $picked = [];
        $perLeague = [];
        $leagueFull = 0;

        foreach ($withinFavourite as $match) {
            if (count($picked) >= $rules->matches) {
                break;
            }

            if (($perLeague[$match->competitionId] ?? 0) >= $rules->maxPerLeague) {
                $leagueFull++;

                continue;
            }

            $perLeague[$match->competitionId] = ($perLeague[$match->competitionId] ?? 0) + 1;
            $picked[] = $match;
        }

        return new JackpotSuggestion(
            $rules,
            $picked,
            count($candidates),
            count($candidates) - count($withinFavourite),
            $leagueFull,
        );
    }

    /**
     * @return list<SuggestedMatch>
     */
    private function candidates(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $freshSince = now('UTC')->subHours((int) config('sportsbook.odds.stale_after_hours'));

        $fixtures = Fixture::query()
            ->upcoming()
            ->whereBetween('kicks_off_at', [$from, $to])
            ->whereHas('competition', fn (Builder $competitions) => SportProfile::scopeCompetitions($competitions->synced(), 'football'))
            ->whereHas('matchResultMarket', fn (Builder $markets) => $markets
                ->where('status', MarketStatus::Open)
                ->where('priced_at', '>=', $freshSince)
                ->where('bookmaker_count', '>=', (int) config('sportsbook.odds.minimum_bookmakers')))
            ->with(['competition', 'matchResultMarket.selections'])
            ->get();

        $matches = [];

        foreach ($fixtures as $fixture) {
            $match = $this->match($fixture);

            if ($match !== null) {
                $matches[] = $match;
            }
        }

        return $matches;
    }

    private function match(Fixture $fixture): ?SuggestedMatch
    {
        /** @var Market $market */
        $market = $fixture->matchResultMarket;
        $selections = $market->selections->keyBy('outcome');

        $raw = [];

        foreach (self::OUTCOMES as $outcome) {
            /** @var Selection|null $selection */
            $selection = $selections->get($outcome);

            if ($selection === null || $selection->fair_probability === null) {
                return null;
            }

            $raw[$outcome] = (float) $selection->fair_probability;
        }

        $total = array_sum($raw);

        if ($total <= 0) {
            return null;
        }

        /** @var array{home: float, draw: float, away: float} $probabilities */
        $probabilities = array_map(fn (float $probability): float => $probability / $total, $raw);

        $favourite = max($probabilities);
        /** @var 'home'|'draw'|'away' $pick */
        $pick = (string) array_search($favourite, $probabilities, true);
        $entropy = -array_sum(array_map(fn (float $probability): float => $probability > 0 ? $probability * log($probability) : 0.0, $probabilities));

        return new SuggestedMatch(
            fixtureId: $fixture->id,
            name: $fixture->name(),
            competitionId: $fixture->competition_id,
            competition: $fixture->competition->name,
            kicksOffAt: CarbonImmutable::instance($fixture->kicks_off_at),
            probabilities: $probabilities,
            prices: [
                'home' => $selections->get('home')?->price(),
                'draw' => $selections->get('draw')?->price(),
                'away' => $selections->get('away')?->price(),
            ],
            pick: $pick,
            favourite: $favourite,
            entropy: $entropy,
            bookmakers: (int) $market->bookmaker_count,
        );
    }
}
