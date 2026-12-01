<?php

use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeStripe;

uses(RefreshDatabase::class);

// A free account on the web sync (SaaS mode, no plan): the same weekly limit as the app API, and tasks made before
// signing up never count.

beforeEach(function () {
    enableSaas();
    // A Wednesday; the account signed up at noon.
    $this->travelTo(new DateTimeImmutable('2026-12-02T12:00:00Z'));
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
});

afterEach(fn () => FakeStripe::uninstall());

/**
 * A task made after signing up.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function newTask(array $overrides = []): array
{
    return wireTask(['created_at' => '2026-12-02T12:30:00.000Z', 'updated_at' => '2026-12-02T12:30:00.000Z', ...$overrides]);
}

/**
 * A task a guest made on this device before signing up.
 *
 * @return array<string, mixed>
 */
function guestTask(): array
{
    return wireTask(['created_at' => '2026-12-02T11:00:00.000Z', 'updated_at' => '2026-12-02T11:00:00.000Z']);
}

test('a free account syncs on the web: 5 new tasks a week, the 6th is limited and not stored', function () {
    $tasks = array_map(fn () => newTask(), range(1, 6));

    push($tasks)
        ->assertOk()
        ->assertJsonPath('applied', array_column(array_slice($tasks, 0, 5), 'id'))
        ->assertJsonPath('limited', [$tasks[5]['id']])
        ->assertJsonPath('free', ['weeklyLimit' => 5, 'createdThisWeek' => 5, 'resetsAt' => '2026-12-07T00:00:00Z']);

    expect(Task::find($tasks[5]['id']))->toBeNull();
    $this->getJson(route('sync.pull'))->assertOk()->assertJsonCount(5, 'tasks');
});

test('a guest\'s tasks pushed by the first sync after signing up never count and are never limited', function () {
    $guest = array_map(fn () => guestTask(), range(1, 8));

    push($guest)
        ->assertOk()
        ->assertJsonCount(8, 'applied')
        ->assertJsonPath('limited', [])
        ->assertJsonPath('free.createdThisWeek', 0);

    expect(Task::find($guest[0]['id'])->counted_at->getTimestamp())->toBe(0);

    // The week's 5 new tasks are still all there.
    push(array_map(fn () => newTask(), range(1, 5)))->assertJsonPath('limited', [])->assertJsonPath('free.createdThisWeek', 5);
});

test('editing, completing or deleting and restoring a guest\'s task never counts it', function () {
    $guest = guestTask();
    push([$guest])->assertJsonPath('free.createdThisWeek', 0);

    $at = fn (string $time) => "2026-12-02T{$time}.000Z";
    push([[...$guest, 'text' => 'Renamed', 'updated_at' => $at('13:00:00')]])->assertJsonPath('free.createdThisWeek', 0);
    push([[...$guest, 'done' => true, 'done_at' => $at('13:01:00'), 'updated_at' => $at('13:01:00')]])
        ->assertJsonPath('free.createdThisWeek', 0);
    push([[...$guest, 'deleted_at' => $at('13:02:00'), 'updated_at' => $at('13:02:00')]])->assertJsonPath('free.createdThisWeek', 0);
    push([[...$guest, 'deleted_at' => null, 'updated_at' => $at('13:03:00')]])
        ->assertJsonPath('applied', [$guest['id']])
        ->assertJsonPath('free.createdThisWeek', 0);
});

test('a guest\'s task deleted before signing up does not count when brought back', function () {
    $tombstone = [...guestTask(), 'deleted_at' => '2026-12-02T11:30:00.000Z'];
    push([$tombstone])->assertJsonPath('applied', [$tombstone['id']]);

    push([[...$tombstone, 'deleted_at' => null, 'updated_at' => '2026-12-02T13:00:00.000Z']])
        ->assertJsonPath('applied', [$tombstone['id']])
        ->assertJsonPath('free.createdThisWeek', 0);
});

test('at the limit, a guest\'s task still goes through', function () {
    push(array_map(fn () => newTask(), range(1, 5)))->assertJsonPath('free.createdThisWeek', 5);
    $guest = guestTask();
    $new = newTask();

    push([$guest, $new])
        ->assertJsonPath('applied', [$guest['id']])
        ->assertJsonPath('limited', [$new['id']]);
});

test('a series counts once and its exceptions never do', function () {
    $series = newTask(['recurrence' => ['type' => 'weekly', 'weekdays' => [3]], 'date' => '2026-12-02']);
    $exception = newTask(['series_id' => $series['id'], 'occurrence_date' => '2026-12-09', 'date' => '2026-12-10']);

    push([$series, $exception])
        ->assertJsonPath('applied', [$series['id'], $exception['id']])
        ->assertJsonPath('free.createdThisWeek', 1);
});

test('an account with a plan is never limited and the response is unchanged', function () {
    $this->actingAs(User::factory()->create(['lifetime_purchased_at' => now()]));

    push(array_map(fn () => newTask(), range(1, 8)))
        ->assertOk()
        ->assertJsonCount(8, 'applied')
        ->assertJsonMissingPath('limited')
        ->assertJsonMissingPath('free');
});

test('a task made at the very instant the account was created counts', function () {
    $task = newTask(['created_at' => '2026-12-02T12:00:00.000Z']);

    push([$task])->assertJsonPath('applied', [$task['id']])->assertJsonPath('free.createdThisWeek', 1);
});

test('a guest\'s tasks pushed while the account had a plan do not count once it lapses', function () {
    $subscriber = weeklySubscriber();
    $this->actingAs($subscriber);
    push([guestTask()])->assertOk()->assertJsonMissingPath('free');

    $subscriber->subscription('default')->forceFill(['stripe_status' => 'canceled', 'ends_at' => now()->subMinute()])->save();

    push([])->assertJsonPath('free.createdThisWeek', 0);
});
