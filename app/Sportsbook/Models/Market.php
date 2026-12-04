<?php

namespace App\Sportsbook\Models;

use App\Sportsbook\Enums\MarketSource;
use App\Sportsbook\Enums\MarketStatus;
use App\Sportsbook\Enums\MarketType;
use App\Sportsbook\Enums\SuspensionReason;
use App\Sportsbook\Support\SportProfile;
use Carbon\CarbonImmutable;
use Database\Factories\Sportsbook\Models\MarketFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One bettable market on a fixture, e.g. 1X2 or Over/Under 2.5. The key is unique per fixture.
 *
 * @property int $id
 * @property int $fixture_id
 * @property MarketType $type
 * @property string|null $line
 * @property string $key
 * @property MarketSource $source
 * @property MarketStatus $status
 * @property SuspensionReason|null $suspension_reason
 * @property int $bookmaker_count
 * @property CarbonImmutable|null $priced_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['fixture_id', 'type', 'line', 'key', 'source', 'status', 'suspension_reason', 'bookmaker_count', 'priced_at'])]
class Market extends SportsbookModel
{
    protected $table = 'sb_markets';

    /** @use HasFactory<MarketFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => MarketType::class,
            'line' => 'decimal:2',
            'source' => MarketSource::class,
            'status' => MarketStatus::class,
            'suspension_reason' => SuspensionReason::class,
            'priced_at' => 'datetime',
        ];
    }

    /**
     * The unique key for a market of this type and line, e.g. "h2h", "totals:2.5" or "spreads:-1.5".
     */
    public static function keyFor(MarketType $type, ?float $line = null): string
    {
        return $line === null ? $type->value : $type->value.':'.self::formatLine($line);
    }

    /**
     * A line as players read it: "2.5", "-1.5", "0". With $signed, positive lines get a "+" ("+1.5"), as handicaps do.
     */
    public static function formatLine(float|string $line, bool $signed = false): string
    {
        $text = rtrim(rtrim(number_format((float) $line, 2, '.', ''), '0'), '.');
        $text = $text === '-0' || $text === '' ? '0' : $text;

        return $signed && (float) $line > 0 ? "+{$text}" : $text;
    }

    /**
     * A quarter line (2.25, -0.75): half the stake on each neighbouring line, so a bet can half win or half lose.
     * Not offered yet (plan §10.3); whole and half lines settle as win, lose or void.
     */
    public static function isQuarterLine(float|string $line): bool
    {
        return ((int) round(abs((float) $line) * 4)) % 2 === 1;
    }

    /**
     * @return BelongsTo<Fixture, $this>
     */
    public function fixture(): BelongsTo
    {
        return $this->belongsTo(Fixture::class);
    }

    /**
     * Selections in the order players read them: 1, X, 2 and Over before Under. Without an explicit order the
     * database returns them in index order (away, draw, home), which reverses the 1X2.
     *
     * @return HasMany<Selection, $this>
     */
    public function selections(): HasMany
    {
        return $this->hasMany(Selection::class)
            ->orderByRaw("case outcome when 'home' then 1 when 'draw' then 2 when 'away' then 3 when 'over' then 4 when 'under' then 5 else 6 end")
            ->orderBy('id');
    }

    public function name(): string
    {
        $label = $this->type === MarketType::MatchResult && ! $this->hasDraw() ? __('Winner') : $this->type->label();

        // A team's goal line is named by the team: "Manchester City goals 1.5".
        if (in_array($this->type, [MarketType::HomeTeamTotals, MarketType::AwayTeamTotals], true)) {
            $team = $this->type === MarketType::HomeTeamTotals ? $this->fixture?->home_team : $this->fixture?->away_team;

            return __(':team goals', ['team' => $team ?? __('Team')]).' '.self::formatLine((string) $this->line);
        }

        // A handicap is named by the home side's line: "Handicap -1.5" (home -1.5, away +1.5).
        return $this->line === null ? $label : $label.' '.self::formatLine($this->line, signed: $this->type === MarketType::Spreads);
    }

    /**
     * Whether this match result is a 1X2 (football) or a two-way Winner (basketball). Read from loaded selections
     * when the page has them, so lists don't load each fixture's sport.
     */
    public function hasDraw(): bool
    {
        if ($this->relationLoaded('selections') && $this->selections->isNotEmpty()) {
            return $this->selections->contains('outcome', 'draw');
        }

        return SportProfile::forCompetition($this->fixture?->competition)->hasDraw;
    }

    public function isDerived(): bool
    {
        return $this->source === MarketSource::Derived;
    }

    public function isOpen(): bool
    {
        return $this->status === MarketStatus::Open;
    }

    public function suspend(SuspensionReason $reason): void
    {
        $this->update(['status' => MarketStatus::Suspended, 'suspension_reason' => $reason]);
    }

    public function reopen(): void
    {
        $this->update(['status' => MarketStatus::Open, 'suspension_reason' => null]);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->where('status', MarketStatus::Open);
    }

    /**
     * Markets with odds: at least one selection, and every selection priced (feed or override).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function priced(Builder $query): void
    {
        $query->whereHas('selections')
            ->whereDoesntHave('selections', fn (Builder $selections) => $selections->whereNull('feed_price')->whereNull('override_price'));
    }

    /** Whether players can see odds for every selection (selections loaded). */
    public function isPriced(): bool
    {
        return $this->selections->isNotEmpty() && $this->selections->every(fn (Selection $selection): bool => $selection->price() !== null);
    }
}
