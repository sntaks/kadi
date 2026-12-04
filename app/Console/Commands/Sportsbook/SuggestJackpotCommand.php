<?php

namespace App\Console\Commands\Sportsbook;

use App\Sportsbook\Betting\Jackpot\DraftJackpot;
use App\Sportsbook\Betting\Jackpot\JackpotSuggestion;
use App\Sportsbook\Betting\Jackpot\PublishJackpot;
use App\Sportsbook\Betting\Jackpot\SuggestedMatch;
use App\Sportsbook\Betting\Jackpot\SuggestJackpot;
use App\Sportsbook\Betting\Jackpot\SuggestRules;
use App\Sportsbook\Support\StaffActor;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('sportsbook:suggest-jackpot
    {from : First kick-off: YYYY-MM-DD (from 00:00) or "YYYY-MM-DD HH:MM", Africa/Nairobi}
    {to : Last kick-off: YYYY-MM-DD (to 23:59:59) or "YYYY-MM-DD HH:MM", Africa/Nairobi}
    {--matches= : How many matches (default: the top prize tier in sportsbook.jackpot.prize_tiers)}
    {--max-favourite= : Leave out matches whose favourite is above this probability (default: sportsbook.jackpot.suggest.max_favourite)}
    {--max-per-league= : Most matches from one league (default: sportsbook.jackpot.suggest.max_per_league)}
    {--draft : Create a draft jackpot from the suggestion (publish it in GMS)}
    {--publish : Create the jackpot and publish it straight away, opening it to entries (implies --draft)}
    {--name= : Name of the draft (default: "Jackpot" and the first kick-off date)}
    {--entry-price= : With --draft/--publish: entry price in whole shillings (default: sportsbook.jackpot.entry_price)}
    {--prizes= : With --draft/--publish: prize pools in whole shillings, top first, for all right, one wrong, two wrong... e.g. 1000000,100000,20000 (default: sportsbook.jackpot.prize_tiers)}
    {--void-limit= : With --draft/--publish: most void matches before the jackpot is cancelled (default: sportsbook.jackpot.void_limit)}
    {--staff-id= : With --draft/--publish: the GMS staff id the jackpot is logged under}
    {--staff-name= : With --draft/--publish: the GMS staff name the jackpot is logged under}
    {--force : With --draft/--publish: do not ask for confirmation}')]
#[Description('Suggest the football matches with the weakest favourites for a jackpot, and optionally draft or publish it')]
class SuggestJackpotCommand extends Command
{
    /** Entry price in whole shillings. */
    private int $entryPrice;

    /** @var list<int> Prize pools in whole shillings, biggest first. */
    private array $pools;

    private int $voidLimit;

    public function handle(SuggestJackpot $suggest, DraftJackpot $draftJackpot, PublishJackpot $publishJackpot): int
    {
        $timezone = (string) config('sportsbook.timezone');

        $from = $this->parseWindowEdge((string) $this->argument('from'), false);
        $to = $this->parseWindowEdge((string) $this->argument('to'), true);

        if ($from === null || $to === null) {
            $this->error('Dates must be YYYY-MM-DD or "YYYY-MM-DD HH:MM" in '.$timezone.'.');

            return self::FAILURE;
        }

        if ($from->greaterThan($to)) {
            $this->error('The start of the window is after its end.');

            return self::FAILURE;
        }

        $rules = SuggestRules::fromConfig(
            $this->intOption('matches'),
            $this->floatOption('max-favourite'),
            $this->intOption('max-per-league'),
        );

        if ($rules->matches < 1 || $rules->maxPerLeague < 1 || $rules->maxFavourite <= 0 || $rules->maxFavourite > 1) {
            $this->error('--matches and --max-per-league must be at least 1, and --max-favourite between 0 and 1.');

            return self::FAILURE;
        }

        $publish = (bool) $this->option('publish');
        $draft = $publish || (bool) $this->option('draft');

        if ($draft && ! $this->draftOptionsAreValid($rules)) {
            return self::FAILURE;
        }

        $suggestion = $suggest->handle($from->utc(), $to->utc(), $rules);

        if ($suggestion->matches === []) {
            $this->error('No match qualifies: none in the window with open, fresh 1X2 odds from enough bookmakers and a favourite within the limit.');
            $this->line("Considered {$suggestion->considered}; {$suggestion->aboveMaxFavourite} above the favourite limit.");

            return self::FAILURE;
        }

        $this->printSuggestion($suggestion, $timezone);

        if (! $draft) {
            return self::SUCCESS;
        }

        if (! $suggestion->isComplete()) {
            $this->error('Only '.count($suggestion->matches)." matches pass the guardrails, {$rules->matches} are needed. Widen the window or relax --max-favourite / --max-per-league.");

            return self::FAILURE;
        }

        return $this->draft($suggestion, $draftJackpot, $publish ? $publishJackpot : null, $timezone);
    }

    private function draftOptionsAreValid(SuggestRules $rules): bool
    {
        $min = (int) config('sportsbook.jackpot.min_matches');
        $max = (int) config('sportsbook.jackpot.max_matches');

        if ($rules->matches < $min || $rules->matches > $max) {
            $this->error("A jackpot needs between {$min} and {$max} matches; --matches is {$rules->matches}.");

            return false;
        }

        if (trim((string) $this->option('staff-id')) === '' || trim((string) $this->option('staff-name')) === '') {
            $this->error('--draft and --publish need --staff-id and --staff-name, so the activity log names who made it.');

            return false;
        }

        return $this->termsAreValid($rules->matches);
    }

    /** Reads --entry-price, --prizes and --void-limit, falling back to config. */
    private function termsAreValid(int $matches): bool
    {
        $entryPrice = $this->option('entry-price') ?? (string) config('sportsbook.jackpot.entry_price');
        $voidLimit = $this->option('void-limit') ?? (string) config('sportsbook.jackpot.void_limit');

        if (! $this->isWholeNumber($entryPrice) || (int) $entryPrice < 1) {
            $this->error('--entry-price must be a whole number of shillings, at least 1.');

            return false;
        }

        if (! $this->isWholeNumber($voidLimit)) {
            $this->error('--void-limit must be a whole number.');

            return false;
        }

        if ($this->option('prizes') !== null) {
            $pools = array_map('trim', explode(',', (string) $this->option('prizes')));
        } else {
            $configured = (array) config('sportsbook.jackpot.prize_tiers');
            krsort($configured);
            $pools = array_map('strval', array_values($configured));
        }

        foreach ($pools as $index => $pool) {
            if (! $this->isWholeNumber($pool) || (int) $pool < 1 || ($index > 0 && (int) $pool >= (int) $pools[$index - 1])) {
                $this->error('--prizes must be whole shillings, biggest first and each smaller than the one before, e.g. 1000000,100000,20000.');

                return false;
            }
        }

        if (count($pools) > $matches) {
            $this->error('--prizes has '.count($pools)." tiers; a jackpot of {$matches} matches can have at most {$matches}.");

            return false;
        }

        $this->entryPrice = (int) $entryPrice;
        $this->pools = array_map('intval', $pools);
        $this->voidLimit = (int) $voidLimit;

        return true;
    }

    private function isWholeNumber(string $value): bool
    {
        return preg_match('/^\d+$/', $value) === 1;
    }

    private function draft(JackpotSuggestion $suggestion, DraftJackpot $draftJackpot, ?PublishJackpot $publishJackpot, string $timezone): int
    {
        $name = trim((string) $this->option('name')) !== ''
            ? trim((string) $this->option('name'))
            : 'Jackpot '.$suggestion->matches[0]->kicksOffAt->timezone($timezone)->format('j M Y');

        $tiers = $this->prizeTiers($suggestion->rules->matches);
        $this->line('Entry KSh '.number_format($this->entryPrice).'; prizes: '.implode(', ', array_map(fn (array $tier): string => "{$tier['correct']} right KSh ".number_format(intdiv($tier['pool'], 100)), $tiers))."; void limit {$this->voidLimit}.");

        if (! $this->option('force')) {
            if (! $this->input->isInteractive()) {
                $this->error(($publishJackpot ? 'Not publishing' : 'Not drafting').': confirm interactively, or pass --force.');

                return self::FAILURE;
            }

            $question = $publishJackpot
                ? "Create and publish \"{$name}\" with these {$suggestion->rules->matches} matches? Players can enter at once."
                : "Create the draft \"{$name}\" with these {$suggestion->rules->matches} matches?";

            if (! $this->confirm($question)) {
                $this->line('Nothing created.');

                return self::FAILURE;
            }
        }

        $staff = new StaffActor(trim((string) $this->option('staff-id')), trim((string) $this->option('staff-name')));

        try {
            $jackpot = $draftJackpot->handle([
                'name' => $name,
                'entry_price' => $this->entryPrice * 100,
                'void_limit' => $this->voidLimit,
                'prize_tiers' => $tiers,
                'fixture_ids' => array_map(fn (SuggestedMatch $match): int => $match->fixtureId, $suggestion->matches),
            ], null, $staff);
        } catch (ValidationException $exception) {
            $this->error(implode(' ', $exception->validator->errors()->all()));

            return self::FAILURE;
        }

        if ($publishJackpot === null) {
            $this->info("Draft jackpot #{$jackpot->id} \"{$jackpot->name}\" created. Check it and publish it in GMS.");

            return self::SUCCESS;
        }

        try {
            $publishJackpot->handle($jackpot, $staff);
        } catch (ValidationException $exception) {
            $this->error("Draft jackpot #{$jackpot->id} \"{$jackpot->name}\" was created but not published: ".implode(' ', $exception->validator->errors()->all()).' Fix it and publish it in GMS.');

            return self::FAILURE;
        }

        $this->info("Jackpot #{$jackpot->id} \"{$jackpot->name}\" published: it is taking entries now.");

        return self::SUCCESS;
    }

    /**
     * The pools (--prizes or config), biggest first, moved onto N, N-1, N-2 matches right. Whole shillings in, cents
     * out.
     *
     * @return list<array{correct: int, pool: int}>
     */
    private function prizeTiers(int $matches): array
    {
        $tiers = [];

        foreach ($this->pools as $index => $pool) {
            $tiers[] = ['correct' => $matches - $index, 'pool' => $pool * 100];
        }

        return $tiers;
    }

    private function printSuggestion(JackpotSuggestion $suggestion, string $timezone): void
    {
        $this->table(
            ['#', 'Match', 'League', 'Kick-off', '1', 'X', '2', 'Pick', 'Fav %', 'Books'],
            array_map(fn (SuggestedMatch $match, int $index): array => [
                $index + 1,
                $match->name,
                $match->competition,
                $match->kicksOffAt->timezone($timezone)->format('D j M H:i'),
                $match->prices['home'] ?? '-',
                $match->prices['draw'] ?? '-',
                $match->prices['away'] ?? '-',
                ['home' => '1', 'draw' => 'X', 'away' => '2'][$match->pick],
                number_format($match->favourite * 100, 1),
                $match->bookmakers,
            ], $suggestion->matches, array_keys($suggestion->matches)),
        );

        $count = count($suggestion->matches);

        $this->line("Considered {$suggestion->considered} matches: {$suggestion->aboveMaxFavourite} left out for a favourite above ".number_format($suggestion->rules->maxFavourite * 100, 1)."%, {$suggestion->leagueFull} skipped because their league already had {$suggestion->rules->maxPerLeague}.");
        $this->line('Favourite chance: average '.number_format($suggestion->averageFavourite() * 100, 1).'%, highest '.number_format($suggestion->highestFavourite() * 100, 1).'%.');
        $this->line('Expected correct: '.number_format($suggestion->expectedCorrect(), 2)." of {$count}.");
        $this->line("Chance all {$count} favourites are right: ".$this->percentage($suggestion->allFavouritesChance()).'.');

        if (! $suggestion->isComplete()) {
            $this->warn("Only {$count} of {$suggestion->rules->matches} matches qualify.");
        }
    }

    private function percentage(float $probability): string
    {
        return $probability >= 0.001 ? number_format($probability * 100, 2).'%' : sprintf('%.2e', $probability * 100).'%';
    }

    private function parseWindowEdge(string $value, bool $endOfWindow): ?CarbonImmutable
    {
        $timezone = (string) config('sportsbook.timezone');

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);

            return $date !== null && $date->format('Y-m-d') === $value
                ? ($endOfWindow ? $date->endOfDay() : $date)
                : null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $value) === 1) {
            $date = CarbonImmutable::createFromFormat('!Y-m-d H:i', $value, $timezone);

            return $date !== null && $date->format('Y-m-d H:i') === $value ? $date : null;
        }

        return null;
    }

    private function intOption(string $name): ?int
    {
        $value = $this->option($name);

        return $value === null || $value === '' ? null : (int) $value;
    }

    private function floatOption(string $name): ?float
    {
        $value = $this->option($name);

        return $value === null || $value === '' ? null : (float) $value;
    }
}
