<?php

use App\Actions\Sync\SyncFormat;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

const FROM_COMPLETION = ['type' => 'daily', 'every' => 21, 'from' => 'completion'];

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->actingAs($this->user);
    $this->series = wireTask(['recurrence' => FROM_COMPLETION]);
    push([$this->series], SyncFormat::CompletionRules)->assertOk()->assertJsonPath('applied', [$this->series['id']]);
});

/**
 * The tasks a client of `$format` pulls from the start.
 *
 * @return list<array<string, mixed>>
 */
function pulledBy(SyncFormat $format): array
{
    return test()->getJson(route('sync.pull'), [SyncFormat::HEADER => (string) $format->value])->assertOk()->json('tasks');
}

test('format 4 gets the rule as pushed', function () {
    expect(pulledBy(SyncFormat::CompletionRules))->toBe([$this->series]);
});

test('formats 2 and 3 get a live plain daily rule, in the response only', function (SyncFormat $format) {
    expect(pulledBy($format))->toBe([[...$this->series, 'recurrence' => ['type' => 'daily', 'every' => 21]]])
        ->and(Task::sole()->recurrence)->toBe(FROM_COMPLETION)
        // After an update to format 4, a pull from 0 brings the rule with the same updated_at.
        ->and(pulledBy(SyncFormat::CompletionRules))->toBe([$this->series]);
})->with([SyncFormat::DailyRules, SyncFormat::Labels]);

test('format 1 still gets a tombstone', function () {
    expect(pulledBy(SyncFormat::Legacy)[0]['deleted_at'])->toBe($this->series['updated_at']);
});

test('older clients cannot write the series, but can write its exceptions', function (SyncFormat $format) {
    $edited = [...$this->series, 'text' => 'Edited', 'recurrence' => ['type' => 'daily', 'every' => 21], 'updated_at' => '2026-10-16T00:00:00.000Z'];
    $done = wireTask(['series_id' => $this->series['id'], 'occurrence_date' => '2026-10-15', 'done' => true, 'done_at' => '2026-10-16T00:00:00.000Z']);

    push([$edited, $done], $format)->assertOk()
        ->assertJsonPath('rejected', [$this->series['id']])
        ->assertJsonPath('applied', [$done['id']]);

    expect(Task::find($this->series['id'])->toRecord())->toBe($this->series);
})->with([SyncFormat::DailyRules, SyncFormat::Labels]);

test('a format 4 client can go back to the scheduled date', function () {
    push([[...$this->series, 'recurrence' => ['type' => 'daily', 'every' => 21], 'updated_at' => '2026-10-16T00:00:00.000Z']], SyncFormat::CompletionRules)
        ->assertJsonPath('applied', [$this->series['id']]);

    expect(Task::sole()->recurrence)->toBe(['type' => 'daily', 'every' => 21]);
});

test('an invalid from is a 422', function (array $recurrence) {
    push([wireTask(['recurrence' => $recurrence])], SyncFormat::CompletionRules)
        ->assertUnprocessable()->assertJsonValidationErrors('tasks.0.recurrence.from');
})->with([
    'unknown value' => [['type' => 'daily', 'every' => 21, 'from' => 'schedule']],
    'null' => [['type' => 'daily', 'every' => 21, 'from' => null]],
    'weekly' => [['type' => 'weekly', 'weekdays' => [1], 'from' => 'completion']],
    'monthly' => [['type' => 'monthly', 'day' => 1, 'from' => 'completion']],
]);
