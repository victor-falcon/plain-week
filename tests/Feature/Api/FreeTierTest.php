<?php

use App\Actions\Sync\SyncFormat;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeStripe;

uses(RefreshDatabase::class);

beforeEach(function () {
    usePassportKeys();
    enableSaas();
    // A Wednesday.
    $this->travelTo(new DateTimeImmutable('2026-12-02T12:00:00Z'));
    $this->user = User::factory()->create();
    $this->token = personalToken($this->user);
});

afterEach(fn () => FakeStripe::uninstall());

/**
 * Pushes over the app API with the free account's token.
 *
 * @param  list<array<string, mixed>>  $tasks
 */
function freePush(array $tasks): TestResponse
{
    return test()->postJson(route('api.sync.push'), ['tasks' => $tasks], apiAuth(test()->token));
}

/**
 * Creates `$count` tasks through the API, as the app would.
 *
 * @return list<array<string, mixed>>
 */
function createFreeTasks(int $count): array
{
    $tasks = array_map(fn () => wireTask(), range(1, $count));
    freePush($tasks)->assertOk()->assertJsonPath('limited', []);

    return $tasks;
}

test('a free account creates up to 50 tasks a week; the 51st is limited and not stored', function () {
    createFreeTasks(49);
    $last = wireTask();
    $over = wireTask();

    freePush([$last, $over])
        ->assertOk()
        ->assertJsonPath('applied', [$last['id']])
        ->assertJsonPath('rejected', [])
        ->assertJsonPath('limited', [$over['id']])
        ->assertJsonPath('free', ['weeklyLimit' => 50, 'createdThisWeek' => 50, 'resetsAt' => '2026-12-07T00:00:00Z']);

    expect(Task::find($over['id']))->toBeNull()
        ->and($this->user->tasks()->count())->toBe(50);

    $this->getJson(route('api.me'), apiAuth($this->token))
        ->assertJsonPath('account.free.createdThisWeek', 50);
});

test('at the limit, edits, completions, moves, deletes and label names still pass', function () {
    $tasks = createFreeTasks(50);
    $edited = [...$tasks[0], 'text' => 'Renamed', 'updated_at' => '2026-12-02T12:00:00.000Z'];
    $done = [...$tasks[1], 'done' => true, 'done_at' => '2026-12-02T12:00:00.000Z', 'updated_at' => '2026-12-02T12:00:00.000Z'];
    $moved = [...$tasks[2], 'date' => null, 'someday_column' => 1, 'updated_at' => '2026-12-02T12:00:00.000Z'];
    $deleted = [...$tasks[3], 'deleted_at' => '2026-12-02T12:00:00.000Z', 'updated_at' => '2026-12-02T12:00:00.000Z'];

    $this->postJson(route('api.sync.push'), [
        'tasks' => [$edited, $done, $moved, $deleted],
        'labels' => [['color' => 'mango', 'name' => 'Work', 'updated_at' => '2026-12-02T12:00:00.000Z']],
    ], apiAuth($this->token, SyncFormat::Labels))
        ->assertOk()
        ->assertJsonPath('applied', [$edited['id'], $done['id'], $moved['id'], $deleted['id']])
        ->assertJsonPath('limited', []);

    expect($this->user->taskLabels()->sole()->name)->toBe('Work');
});

test('deleting a task does not give its slot back', function () {
    $tasks = createFreeTasks(50);

    freePush([[...$tasks[0], 'deleted_at' => '2026-12-02T12:00:00.000Z', 'updated_at' => '2026-12-02T12:00:00.000Z']])
        ->assertJsonPath('free.createdThisWeek', 50);

    $new = wireTask();
    freePush([$new])->assertJsonPath('limited', [$new['id']]);
});

test('a series counts as one task and its exception rows never count', function () {
    createFreeTasks(49);
    $series = wireTask(['recurrence' => ['type' => 'weekly', 'weekdays' => [3]], 'date' => '2026-12-02']);
    $exception = wireTask(['series_id' => $series['id'], 'occurrence_date' => '2026-12-09', 'date' => '2026-12-10']);

    freePush([$series, $exception])
        ->assertOk()
        ->assertJsonPath('applied', [$series['id'], $exception['id']])
        ->assertJsonPath('limited', [])
        ->assertJsonPath('free.createdThisWeek', 50);

    // At the limit, a new exception of the series (moving one occurrence) still passes.
    $another = wireTask(['series_id' => $series['id'], 'occurrence_date' => '2026-12-16', 'date' => '2026-12-17']);
    freePush([$another])->assertJsonPath('applied', [$another['id']])->assertJsonPath('limited', []);
});

test('an exception row only skips the count when it points at one of the user\'s series', function () {
    createFreeTasks(50);
    $stranger = Task::factory()->create(['recurrence' => ['type' => 'weekly', 'weekdays' => [1]]]);
    $plain = Task::query()->where('user_id', $this->user->id)->firstOrFail();
    $exception = fn (string $seriesId) => wireTask(['series_id' => $seriesId, 'occurrence_date' => '2026-12-09', 'date' => '2026-12-10']);

    $unknown = $exception('0199e7a4-0000-7000-8000-000000000000');
    $foreign = $exception($stranger->id);
    $notASeries = $exception($plain->id);

    freePush([$unknown, $foreign, $notASeries])
        ->assertOk()
        ->assertJsonPath('applied', [])
        ->assertJsonPath('limited', [$unknown['id'], $foreign['id'], $notASeries['id']]);
});

test('the exceptions of a series refused by the limit are refused too', function () {
    createFreeTasks(50);
    $series = wireTask(['recurrence' => ['type' => 'weekly', 'weekdays' => [3]], 'date' => '2026-12-02']);
    $exception = wireTask(['series_id' => $series['id'], 'occurrence_date' => '2026-12-09', 'date' => '2026-12-10']);

    freePush([$series, $exception])->assertJsonPath('limited', [$series['id'], $exception['id']]);
});

test('below the limit an exception of an unknown series takes a slot', function () {
    $orphan = wireTask(['series_id' => '0199e7a4-0000-7000-8000-000000000000', 'occurrence_date' => '2026-12-09']);

    freePush([$orphan])->assertJsonPath('applied', [$orphan['id']])->assertJsonPath('free.createdThisWeek', 1);
});

test('a new tombstone does not count, but bringing it back to life does', function () {
    createFreeTasks(50);
    $tombstone = wireTask(['deleted_at' => '2026-12-02T12:00:00.000Z']);

    freePush([$tombstone])->assertJsonPath('applied', [$tombstone['id']])->assertJsonPath('limited', []);

    $revived = [...$tombstone, 'deleted_at' => null, 'updated_at' => '2026-12-02T13:00:00.000Z'];
    freePush([$revived])->assertJsonPath('applied', [])->assertJsonPath('limited', [$tombstone['id']]);

    expect(Task::find($tombstone['id'])->deleted_at)->not->toBeNull();
});

test('the week starts on Monday in the user\'s time zone', function () {
    // Sunday 23:30 in Madrid (22:30 UTC): still the week of the first 50.
    $this->user->forceFill(['timezone' => 'Europe/Madrid'])->save();
    $this->travelTo(new DateTimeImmutable('2026-12-06T22:30:00Z'));
    createFreeTasks(50);

    $early = wireTask();
    freePush([$early])->assertJsonPath('limited', [$early['id']]);

    // Monday 00:00 in Madrid is Sunday 23:00 UTC: a new week.
    $this->travelTo(new DateTimeImmutable('2026-12-06T23:00:00Z'));
    freePush([$early])
        ->assertJsonPath('applied', [$early['id']])
        ->assertJsonPath('free', ['weeklyLimit' => 50, 'createdThisWeek' => 1, 'resetsAt' => '2026-12-13T23:00:00Z']);
});

test('tasks created while the account had a plan never count, nor do their later edits', function () {
    $tasks = array_map(fn () => wireTask(), range(1, 50));
    $subscriber = weeklySubscriber();
    $token = personalToken($subscriber);
    $this->postJson(route('api.sync.push'), ['tasks' => $tasks], apiAuth($token))
        ->assertOk()
        ->assertJsonMissingPath('limited')
        ->assertJsonMissingPath('free');

    // The subscription ends: the account is free now, and its 50 tasks were created this week.
    $subscriber->subscription('default')->forceFill(['stripe_status' => 'canceled', 'ends_at' => now()->subMinute()])->save();
    $edited = [...$tasks[0], 'text' => 'Still mine', 'updated_at' => '2026-12-02T12:00:00.000Z'];
    $new = wireTask();

    $this->postJson(route('api.sync.push'), ['tasks' => [$edited, $new]], apiAuth($token))
        ->assertOk()
        ->assertJsonPath('applied', [$edited['id']])
        ->assertJsonPath('limited', [$new['id']]);
});

test('a free account still gets 402 on the web sync', function () {
    $this->actingAs($this->user);

    push([wireTask()])->assertPaymentRequired();
    $this->getJson(route('sync.pull'))->assertPaymentRequired();
});

test('an account with a plan has no limit and the push response is unchanged', function () {
    $user = User::factory()->create(['lifetime_purchased_at' => now()]);
    $token = personalToken($user);
    $tasks = array_map(fn () => wireTask(), range(1, 60));

    $this->postJson(route('api.sync.push'), ['tasks' => $tasks], apiAuth($token))
        ->assertOk()
        ->assertJsonCount(60, 'applied')
        ->assertJsonMissingPath('limited')
        ->assertJsonMissingPath('free');

    $this->getJson(route('api.me'), apiAuth($token))->assertJsonPath('account.free', null);
});

test('a self-hosted instance has no limit', function () {
    config(['saas.enabled' => false]);
    $tasks = array_map(fn () => wireTask(), range(1, 60));

    freePush($tasks)->assertOk()->assertJsonCount(60, 'applied')->assertJsonMissingPath('limited');
    $this->getJson(route('api.me'), apiAuth($this->token))->assertJsonPath('account.free', null);
});

test('the server-side count never reaches the wire', function () {
    $task = createFreeTasks(1)[0];

    $this->getJson(route('api.sync.pull'), apiAuth($this->token))
        ->assertOk()
        ->assertJsonMissingPath('tasks.0.counted_at')
        ->assertJsonPath('tasks.0.id', $task['id']);
});
