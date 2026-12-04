<?php

use App\Sportsbook\Betting\Jackpot\PublishJackpot;
use App\Sportsbook\Enums\JackpotStatus;
use App\Sportsbook\Models\Competition;
use App\Sportsbook\Models\Jackpot;
use App\Sportsbook\Models\Sport;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;
use Tests\Support\SuggestJackpotFixtures as Suggest;

beforeEach(function () {
    $this->travelTo(Date::parse('2026-12-01 09:00', 'UTC'));
    config(['sportsbook.jackpot.min_matches' => 2, 'sportsbook.jackpot.max_matches' => 5]);

    $football = Sport::factory()->configured('football')->create();
    $this->league = Competition::factory()->synced()->for($football)->create();
    $this->other = Competition::factory()->synced()->for($football)->create();

    // 12:00 UTC on Sunday 6 December is 15:00 in Nairobi.
    $kickoff = Date::parse('2026-12-06 12:00', 'UTC');
    $this->fixtures = collect([
        Suggest::match($this->league, $kickoff, [0.34, 0.33, 0.33]),
        Suggest::match($this->league, $kickoff, [0.36, 0.32, 0.32]),
        Suggest::match($this->other, $kickoff, [0.40, 0.30, 0.30]),
        Suggest::match($this->other, $kickoff, [0.45, 0.30, 0.25]),
    ]);
});

test('without --draft it only prints the suggestion and writes nothing', function () {
    $this->artisan('sportsbook:suggest-jackpot', ['from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3])
        ->expectsOutputToContain('Chance all 3 favourites are right')
        ->assertSuccessful();

    expect(Jackpot::count())->toBe(0);
});

test('--draft creates a draft with the matches, cents and the prize pools moved down to N, N-1, N-2', function () {
    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3, '--draft' => true,
        '--staff-id' => '12', '--staff-name' => 'Jane Doe',
    ])->expectsConfirmation('Create the draft "Jackpot 6 Dec 2026" with these 3 matches?', 'yes')->assertSuccessful();

    $jackpot = Jackpot::sole();

    expect($jackpot)->status->toBe(JackpotStatus::Draft)
        ->name->toBe('Jackpot 6 Dec 2026')
        ->entry_price->toBe(9_900)
        ->void_limit->toBe(3)
        ->prize_tiers->toBe([['correct' => 3, 'pool' => 100_000_000], ['correct' => 2, 'pool' => 10_000_000], ['correct' => 1, 'pool' => 2_000_000]])
        ->and($jackpot->jackpotFixtures()->pluck('fixture_id')->sort()->values()->all())->toBe($this->fixtures->take(3)->pluck('id')->all());

    $log = Activity::query()->latest('id')->first();
    expect($log->properties['staff'])->toMatchArray(['id' => '12', 'name' => 'Jane Doe']);
});

test('--name and --force are honoured', function () {
    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 2, '--draft' => true, '--force' => true,
        '--name' => 'Sunday Special', '--prizes' => '1000,100', '--staff-id' => '12', '--staff-name' => 'Jane Doe',
    ])->assertSuccessful();

    expect(Jackpot::sole()->name)->toBe('Sunday Special');
});

test('a declined prompt creates nothing', function () {
    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3, '--draft' => true,
        '--staff-id' => '12', '--staff-name' => 'Jane Doe',
    ])->expectsConfirmation('Create the draft "Jackpot 6 Dec 2026" with these 3 matches?', 'no')->assertFailed();

    expect(Jackpot::count())->toBe(0);
});

test('without a terminal and without --force it refuses to draft', function () {
    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3, '--draft' => true,
        '--staff-id' => '12', '--staff-name' => 'Jane Doe', '--no-interaction' => true,
    ])->expectsOutputToContain('Not drafting')->assertFailed();

    expect(Jackpot::count())->toBe(0);
});

test('--publish creates the jackpot and opens it to entries, logged under the staff member', function () {
    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3, '--publish' => true,
        '--staff-id' => '12', '--staff-name' => 'Jane Doe',
    ])->expectsConfirmation('Create and publish "Jackpot 6 Dec 2026" with these 3 matches? Players can enter at once.', 'yes')->assertSuccessful();

    expect(Jackpot::sole())->status->toBe(JackpotStatus::Open)->published_at->not->toBeNull();

    $log = Activity::query()->where('event', 'jackpot-published')->sole();
    expect($log->properties['staff'])->toMatchArray(['id' => '12', 'name' => 'Jane Doe']);
});

test('--publish keeps the draft while another jackpot still takes entries', function () {
    Jackpot::factory()->open()->withMatches(3)->create(['name' => 'Weekend Jackpot']);

    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3, '--publish' => true, '--force' => true,
        '--staff-id' => '12', '--staff-name' => 'Jane Doe',
    ])->expectsOutputToContain('was created but not published: Weekend Jackpot is still taking entries')->assertFailed();

    expect(Jackpot::where('status', JackpotStatus::Draft)->count())->toBe(1);
});

test('--publish without staff details creates nothing', function () {
    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3, '--publish' => true, '--force' => true,
    ])->expectsOutputToContain('--staff-id')->assertFailed();

    expect(Jackpot::count())->toBe(0);
});

test('a jackpot that cannot be published stays a draft and the command fails', function () {
    $this->mock(PublishJackpot::class)->shouldReceive('handle')
        ->andThrow(ValidationException::withMessages(['jackpot' => 'A match has kicked off.']));

    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3, '--publish' => true, '--force' => true,
        '--staff-id' => '12', '--staff-name' => 'Jane Doe',
    ])->expectsOutputToContain('was created but not published')->assertFailed();

    expect(Jackpot::sole()->status)->toBe(JackpotStatus::Draft);
});

test('--entry-price, --prizes and --void-limit set the jackpot\'s terms', function () {
    $this->artisan('sportsbook:suggest-jackpot', [
        'from' => '2026-12-05', 'to' => '2026-12-07', '--matches' => 3, '--draft' => true, '--force' => true,
        '--entry-price' => '25', '--prizes' => '1000000,100000', '--void-limit' => '1',
        '--staff-id' => '12', '--staff-name' => 'Jane Doe',
    ])->expectsOutputToContain('Entry KSh 25; prizes: 3 right KSh 1,000,000, 2 right KSh 100,000; void limit 1.')->assertSuccessful();

    expect(Jackpot::sole())
        ->entry_price->toBe(2_500)
        ->void_limit->toBe(1)
        ->prize_tiers->toBe([['correct' => 3, 'pool' => 100_000_000], ['correct' => 2, 'pool' => 10_000_000]]);
});

test('a draft is refused for these inputs and nothing is created', function (array $options, string $message) {
    $this->artisan('sportsbook:suggest-jackpot', ['from' => '2026-12-05', 'to' => '2026-12-07', '--draft' => true, '--force' => true, '--staff-id' => '12', '--staff-name' => 'Jane Doe', ...$options])
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(Jackpot::count())->toBe(0);
})->with([
    'too few matches asked for' => [['--matches' => 1], 'between 2 and 5 matches'],
    'too many matches asked for' => [['--matches' => 6], 'between 2 and 5 matches'],
    'fewer matches pass than are needed' => [['--matches' => 5], 'Only 4 matches pass the guardrails'],
    'the league cap leaves too few' => [['--matches' => 4, '--max-per-league' => 1], 'Only 2 matches pass the guardrails'],
    'no staff id' => [['--matches' => 3, '--staff-id' => ''], '--staff-id'],
    'entry price of 0' => [['--matches' => 3, '--entry-price' => '0'], '--entry-price'],
    'entry price in cents' => [['--matches' => 3, '--entry-price' => '25.50'], '--entry-price'],
    'prizes not decreasing' => [['--matches' => 3, '--prizes' => '1000,1000'], '--prizes must be'],
    'prize not a number' => [['--matches' => 3, '--prizes' => '1000,abc'], '--prizes must be'],
    'more prize tiers than matches' => [['--matches' => 3, '--prizes' => '4000,3000,2000,1000'], 'at most 3'],
    'void limit not a number' => [['--matches' => 3, '--void-limit' => 'two'], '--void-limit'],
]);

test('bad input fails', function (string $from, string $to, string $message) {
    $this->artisan('sportsbook:suggest-jackpot', ['from' => $from, 'to' => $to])
        ->expectsOutputToContain($message)
        ->assertFailed();
})->with([
    'not a date' => ['next week', '2026-12-07', 'Dates must be'],
    'an impossible date' => ['2026-02-30', '2026-12-07', 'Dates must be'],
    'start after end' => ['2026-12-08', '2026-12-07', 'after its end'],
    'no match in the window' => ['2026-12-20', '2026-12-21', 'No match qualifies'],
]);

test('a date-time is read in Nairobi time', function () {
    // 15:00 Nairobi is the kick-off: a window ending at 14:59 misses it, one ending at 15:00 includes it.
    $this->artisan('sportsbook:suggest-jackpot', ['from' => '2026-12-06 00:00', 'to' => '2026-12-06 14:59'])->assertFailed();
    $this->artisan('sportsbook:suggest-jackpot', ['from' => '2026-12-06 00:00', 'to' => '2026-12-06 15:00', '--matches' => 4])->assertSuccessful();
});
