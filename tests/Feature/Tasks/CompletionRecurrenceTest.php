<?php

use App\Models\Task;
use App\Models\User;
use App\Tasks\InvalidTaskChange;
use App\Tasks\ItemKind;
use App\Tasks\Occurrence;
use App\Tasks\Scope;
use App\Tasks\TaskOccurrences;
use App\Tasks\TaskRepository;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;

// Repeat after completion. The derivation cases have the same names as the client's, so both sides agree; where the
// client also shows projections ("ghosts"), the server returns the pending occurrence only.

uses(RefreshDatabase::class);

const HAIRCUT = ['type' => 'daily', 'every' => 21, 'from' => 'completion'];

beforeEach(function () {
    $this->user = User::factory()->create(['timezone' => 'Europe/Madrid']);
    $this->tasks = TaskRepository::for($this->user);
    $this->travelTo(CarbonImmutable::parse('2026-12-28 12:00:00', 'UTC'));
});

/**
 * A series on 2026-12-19, every 21 days after done unless told otherwise.
 *
 * @param  array<string, mixed>  $rule
 * @param  array<string, mixed>  $overrides
 */
function haircut(array $rule = [], array $overrides = []): Task
{
    return Task::factory()->for(test()->user)->create([
        'id' => '01900000-0000-7000-8000-000000000001', 'text' => 'Haircut', 'date' => '2026-12-19',
        'recurrence' => [...HAIRCUT, ...$rule], ...$overrides,
    ]);
}

/**
 * An exception row of the series; `$doneAt` marks it done then.
 *
 * @param  array<string, mixed>  $overrides
 */
function cut(Task $series, string $occurrenceDate, ?string $doneAt = null, array $overrides = []): Task
{
    return Task::factory()->for(test()->user)->create([
        'text' => 'Haircut', 'date' => $occurrenceDate, 'series_id' => $series->id, 'occurrence_date' => $occurrenceDate,
        'done' => $doneAt !== null, 'done_at' => $doneAt, 'updated_at' => '2026-12-20T10:00:00.000Z', ...$overrides,
    ]);
}

/**
 * The undone items the planner has from 2026-12-01 to a year later, as dates.
 *
 * @return list<string>
 */
function pendingDates(): array
{
    return array_values(app(TaskOccurrences::class)
        ->forUser(test()->user, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-12-01'))
        ->reject(fn (Occurrence $item) => $item->done)
        ->map(fn (Occurrence $item) => $item->date)
        ->all());
}

/**
 * @return array<string, mixed>
 */
function stored(string $id): array
{
    return Task::query()->findOrFail($id)->toRecord();
}

describe('derivation', function () {
    test('scheduled series unchanged', function () {
        $series = haircut(overrides: ['recurrence' => ['type' => 'daily', 'every' => 21, 'until' => '2027-02-01']]);
        cut($series, '2026-12-19', '2026-12-28T10:00:00.000Z');

        expect(pendingDates())->toBe(['2027-01-09', '2027-01-30']);
    });

    test('first pending = series.date', function () {
        haircut();

        expect(pendingDates())->toBe(['2026-12-19']);
    });

    test('completed late -> done day + N', function () {
        cut(haircut(), '2026-12-19', '2026-12-28T10:00:00.000Z');

        expect(pendingDates())->toBe(['2027-01-18']);
    });

    test('completed early -> done day + N', function () {
        cut(haircut(), '2026-12-19', '2026-12-15T10:00:00.000Z');

        expect(pendingDates())->toBe(['2027-01-05']);
    });

    test('first one completed early -> done day + N, before series.date', function () {
        cut(haircut(['every' => 2], ['date' => '2027-01-01']), '2027-01-01', '2026-12-28T10:00:00.000Z');

        $onDay = app(TaskOccurrences::class)->forUser($this->user, CarbonImmutable::parse('2026-12-28'), CarbonImmutable::parse('2026-12-30'));

        expect(pendingDates())->toBe(['2026-12-30'])
            ->and($onDay->pluck('date')->all())->toBe(['2026-12-30'])
            ->and($this->tasks->listTasksIn('2026-12-30'))->toHaveCount(1);
    });

    test('next date already used -> one day later', function () {
        cut(haircut(overrides: ['date' => '2027-01-18']), '2027-01-18', '2026-12-28T10:00:00.000Z');

        expect(pendingDates())->toBe(['2027-01-19']);
    });

    test('until = series.date -> nothing after the first one', function () {
        $series = haircut(['every' => 2, 'until' => '2027-01-01'], ['date' => '2027-01-01']);
        expect(pendingDates())->toBe(['2027-01-01']);

        cut($series, '2027-01-01', '2026-12-28T10:00:00.000Z');
        expect(pendingDates())->toBe([]);
    });

    test('completed twice in one day with N=1', function () {
        $series = haircut(['every' => 1]);
        cut($series, '2026-12-19', '2026-12-19T09:00:00.000Z');
        cut($series, '2026-12-20', '2026-12-19T10:00:00.000Z');

        expect(pendingDates())->toBe(['2026-12-21']);
    });

    test('un-complete', function () {
        $series = haircut();
        $done = $this->tasks->updateTask("{$series->id}:2026-12-19", ['done' => true]);
        expect(pendingDates())->toBe(['2027-01-18']);

        $this->tasks->toggleDone($done->id());
        expect(pendingDates())->toBe(['2026-12-19'])->and(Task::count())->toBe(2);
    });

    test('skipped (deleted) occurrence', function () {
        $series = haircut();
        $this->tasks->deleteTask("{$series->id}:2026-12-19");

        expect(pendingDates())->toBe(['2027-01-09']);
    });

    test('a done occurrence deleted later still counts from the day it was done', function () {
        cut(haircut(), '2026-12-19', '2026-12-28T10:00:00.000Z', ['deleted_at' => '2026-12-29T10:00:00.000Z']);

        expect(pendingDates())->toBe(['2027-01-18']);
    });

    test('moved pending', function () {
        $series = haircut();
        $this->tasks->moveTask("{$series->id}:2026-12-19", '2026-12-30');

        expect(pendingDates())->toBe(['2026-12-30']);
    });

    test('pending in Someday', function () {
        $series = haircut();
        $moved = $this->tasks->moveTask("{$series->id}:2026-12-19", null);

        expect(pendingDates())->toBe([])
            ->and($this->tasks->queries()->pending($series->id)->id())->toBe($moved->id());
    });

    test('several undone exceptions', function () {
        $series = haircut();
        cut($series, '2027-01-18', overrides: ['date' => '2027-01-20']);
        $first = cut($series, '2026-12-19');

        expect(pendingDates())->toBe(['2026-12-19', '2027-01-20'])
            ->and($this->tasks->queries()->pending($series->id)->id())->toBe($first->id);
    });

    test('until before next', function () {
        cut(haircut(['until' => '2027-01-17']), '2026-12-19', '2026-12-28T10:00:00.000Z');

        expect(pendingDates())->toBe([]);
    });

    test('overdue pending and N=1: only the pending occurrence, no ghosts', function () {
        haircut(['every' => 1]);

        expect(pendingDates())->toBe(['2026-12-19']);
    });

    test('duplicate exceptions', function () {
        $series = haircut();
        cut($series, '2026-12-19');
        cut($series, '2026-12-19', '2026-12-28T10:00:00.000Z', ['updated_at' => '2026-12-28T10:00:00.000Z']);

        expect(pendingDates())->toBe(['2027-01-18']);
    });

    test('done_at near midnight in a non-UTC zone', function () {
        // 00:30 on the 29th in Madrid.
        cut(haircut(), '2026-12-19', '2026-12-28T23:30:00.000Z');

        expect(pendingDates())->toBe(['2027-01-19']);
    });

    test('a completion far outside the range still counts', function () {
        cut(haircut(), '2026-12-19', '2026-12-28T10:00:00.000Z');
        $items = app(TaskOccurrences::class)->forUser($this->user, CarbonImmutable::parse('2027-01-18'), CarbonImmutable::parse('2027-01-18'));

        expect($items->pluck('id')->all())->toBe(['01900000-0000-7000-8000-000000000001:2027-01-18'])
            ->and($this->tasks->listTasksIn('2027-01-18'))->toHaveCount(1)
            ->and($this->tasks->listTasksIn('2027-01-09'))->toBe([]);
    });
});

describe('mutations', function () {
    test('a later date that is not pending is refused, naming the pending one', function (Closure $change) {
        $series = haircut();

        expect(fn () => $change($this->tasks, "{$series->id}:2027-01-09"))
            ->toThrow(InvalidTaskChange::class, "{$series->id}:2026-12-19")
            ->and(Task::count())->toBe(1);
    })->with([
        'complete' => [fn (TaskRepository $tasks, string $id) => $tasks->toggleDone($id)],
        'move' => [fn (TaskRepository $tasks, string $id) => $tasks->moveTask($id, '2027-01-10')],
        'edit' => [fn (TaskRepository $tasks, string $id) => $tasks->updateTask($id, ['text' => 'x'], Scope::Future)],
        'delete' => [fn (TaskRepository $tasks, string $id) => $tasks->deleteTask($id)],
        'duplicate' => [fn (TaskRepository $tasks, string $id) => $tasks->duplicateTask($id)],
        'repeat' => [fn (TaskRepository $tasks, string $id) => $tasks->setRecurrence($id, null)],
    ]);

    test('from is kept in canonical form and only allowed on daily rules', function () {
        $task = $this->tasks->createTask(['text' => 'Haircut', 'date' => '2026-12-19']);
        $item = $this->tasks->setRecurrence($task['id'], ['from' => 'completion', 'every' => 21, 'type' => 'daily', 'until' => null]);

        expect(stored($task['id'])['recurrence'])->toBe(HAIRCUT)
            ->and($item->id())->toBe("{$task['id']}:2026-12-19")
            ->and(fn () => $this->tasks->setRecurrence($task['id'], ['type' => 'weekly', 'weekdays' => [1], 'from' => 'completion']))
            ->toThrow(InvalidTaskChange::class)
            ->and(fn () => $this->tasks->setRecurrence($task['id'], ['type' => 'daily', 'every' => 1, 'from' => 'schedule']))
            ->toThrow(InvalidTaskChange::class);
    });

    test('carry over moves the overdue pending item only, once, past until too', function () {
        $series = haircut(['until' => '2026-12-20']);
        haircut(overrides: ['id' => '01900000-0000-7000-8000-000000000002', 'recurrence' => ['type' => 'daily', 'every' => 1]]);

        expect($this->tasks->carryOverTasks('2026-12-28'))->toBe(1)
            ->and($this->tasks->carryOverTasks('2026-12-28'))->toBe(0)
            ->and($this->tasks->carryOverTasks('2026-12-29'))->toBe(1);

        $row = Task::query()->where('series_id', $series->id)->sole();
        expect($row->date)->toBe('2026-12-29')->and($row->occurrence_date)->toBe('2026-12-19');
    });

    test('a future edit on the pending item keeps what was done and starts where it is shown', function () {
        $series = haircut();
        $done = cut($series, '2026-12-19', '2026-12-28T10:00:00.000Z');
        $moved = $this->tasks->moveTask("{$series->id}:2027-01-18", '2027-01-20');

        $item = $this->tasks->updateTask($moved->id(), ['text' => 'Barber'], Scope::Future);

        expect($item->kind)->toBe(ItemKind::Occurrence)
            ->and($item->task['date'])->toBe('2027-01-20')
            ->and($item->seriesId())->not->toBe($series->id)
            ->and(stored($item->seriesId())['recurrence'])->toBe(HAIRCUT)
            ->and(stored($done->id)['deleted_at'])->toBeNull()
            ->and(pendingDates())->toBe(['2027-01-20']);

        // The old series stays ended whatever happens to its history.
        $this->tasks->deleteTask($done->id);
        expect(pendingDates())->toBe(['2027-01-20']);
    });

    test('a future edit on the untouched first occurrence reuses the series', function () {
        $series = haircut();
        $item = $this->tasks->updateTask("{$series->id}:2026-12-19", ['text' => 'Barber'], Scope::Future);

        expect($item->id())->toBe("{$series->id}:2026-12-19")->and(Task::sole()->text)->toBe('Barber');
    });

    test('a future edit on a done item keeps it done, and the next date follows from it', function () {
        $series = haircut(['until' => '2027-01-18']);
        $first = cut($series, '2026-12-19', '2026-12-20T10:00:00.000Z');
        $later = cut($series, '2027-01-10', '2026-12-28T10:00:00.000Z', ['date' => '2026-12-28']);

        $item = $this->tasks->updateTask($first->id, ['text' => 'Barber'], Scope::Future);

        expect($item->id())->toBe($first->id)
            ->and($item->task['done'])->toBeTrue()
            ->and(stored($later->id)['series_id'])->toBe($item->seriesId())
            ->and(stored($series->id)['deleted_at'])->not->toBeNull()
            ->and(pendingDates())->toBe(['2027-01-18']);
    });

    test('a future edit on a pending item in Someday leaves it there', function () {
        $series = haircut();
        $moved = $this->tasks->moveTask("{$series->id}:2026-12-19", null);
        $item = $this->tasks->updateTask($moved->id(), ['text' => 'Barber'], Scope::Future);

        expect($item->task['date'])->toBeNull()
            ->and($this->tasks->queries()->pending($item->seriesId())->id())->toBe($moved->id())
            ->and(pendingDates())->toBe([]);
    });

    test('changing the rule on a done occurrence of a scheduled series counts from it', function () {
        $series = haircut(overrides: ['recurrence' => ['type' => 'daily', 'every' => 7]]);
        cut($series, '2026-12-19', '2026-12-19T10:00:00.000Z');
        $done = cut($series, '2026-12-26', '2026-12-28T10:00:00.000Z');

        $this->tasks->setRecurrence($done->id, HAIRCUT);

        expect(pendingDates())->toBe(['2027-01-18'])
            ->and(stored($series->id)['recurrence']['until'])->toBe('2026-12-25')
            ->and(Task::query()->where('done', true)->whereNull('deleted_at')->count())->toBe(2);
    });

    test('stopping or deleting from the pending item on keeps what was done', function (Closure $end, array $pending) {
        $series = haircut();
        $done = cut($series, '2026-12-19', '2026-12-28T10:00:00.000Z');

        $end($this->tasks, "{$series->id}:2027-01-18", $series->id);

        expect(stored($done->id)['deleted_at'])->toBeNull()->and(pendingDates())->toBe($pending);
    })->with([
        'delete' => [fn (TaskRepository $tasks, string $id) => $tasks->deleteTask($id, Scope::Future), []],
        'stop repeating' => [fn (TaskRepository $tasks, string $id) => $tasks->setRecurrence($id, null), ['2027-01-18']],
        'stop repeating by the series' => [fn (TaskRepository $tasks, string $id, string $series) => $tasks->setRecurrence($series, null), ['2027-01-18']],
    ]);

    test('stopping at the first of several done early does not bring the ended series back', function () {
        $series = haircut(['every' => 1], ['date' => '2027-01-10']);
        $first = cut($series, '2027-01-10', '2026-12-20T10:00:00.000Z');
        cut($series, '2027-01-11', '2026-12-20T11:00:00.000Z');

        $this->tasks->setRecurrence($first->id, null);

        expect(pendingDates())->toBe([]);
    });

    test('a future edit on the first one, done early, keeps the next date', function () {
        $series = haircut(['every' => 2], ['date' => '2027-01-01']);
        $first = cut($series, '2027-01-01', '2026-12-26T10:00:00.000Z');
        // Its occurrence date is before the first one's.
        $second = cut($series, '2026-12-28', '2026-12-28T10:00:00.000Z');

        $item = $this->tasks->updateTask($first->id, ['text' => 'Barber'], Scope::Future);

        expect(stored($second->id)['series_id'])->toBe($item->seriesId())
            ->and(pendingDates())->toBe(['2026-12-30']);
    });

    test('a future edit on a done item keeps a later skipped date skipped', function () {
        $series = haircut();
        $done = cut($series, '2026-12-19', '2026-12-19T10:00:00.000Z');
        $this->tasks->deleteTask("{$series->id}:2027-01-09");
        $this->tasks->updateTask($done->id, ['text' => 'Barber'], Scope::Future);

        expect(pendingDates())->toBe(['2027-01-30']);
    });

    test('a deleted series comes back with its history and pending item', function () {
        $series = haircut();
        cut($series, '2026-12-19', '2026-12-28T10:00:00.000Z');
        $this->tasks->moveTask("{$series->id}:2027-01-18", '2027-01-20');

        $this->tasks->deleteTask($series->id);
        expect(pendingDates())->toBe([]);

        $this->tasks->restoreTask($series->id);
        expect(pendingDates())->toBe(['2027-01-20'])->and(Task::query()->whereNull('deleted_at')->count())->toBe(3);
    });

    test('what was done stays in backups when a scheduled series is replaced from its first date', function () {
        $series = haircut(overrides: ['recurrence' => ['type' => 'daily', 'every' => 7]]);
        $done = cut($series, '2026-12-26', '2026-12-26T10:00:00.000Z');

        $this->tasks->setRecurrence("{$series->id}:2026-12-19", HAIRCUT);

        expect(stored($done->id))->series_id->toBeNull()->done->toBeTrue()
            ->and(pendingDates())->toBe(['2026-12-19']);
    });

    test('taking only a done item out of the series does not move its next date', function () {
        $series = haircut();
        $done = cut($series, '2026-12-19', '2026-12-28T10:00:00.000Z');
        $this->tasks->setRecurrence($done->id, null, Scope::This);

        expect(stored($done->id)['series_id'])->toBeNull()->and(pendingDates())->toBe(['2027-01-18']);
    });

    test('export and import keep the rule and its next date', function () {
        cut(haircut(), '2026-12-19', '2026-12-28T10:00:00.000Z');
        $rows = Task::query()->get()->map(fn (Task $task) => $task->toRecord())->all();
        $other = User::factory()->create(['timezone' => 'Europe/Madrid']);
        TaskRepository::for($other)->import(['format' => 'plain-week', 'version' => 1, 'tasks' => $rows]);

        expect($other->tasks()->whereNotNull('recurrence')->sole()->recurrence)->toBe(HAIRCUT)
            ->and(TaskRepository::for($other)->listTasksIn('2027-01-18'))->toHaveCount(1);
    });
});

// Same names as the client's cases (resources/js/lib/db/completion.test.ts); undo only exists there.
describe('a done task that is given a rule', function () {
    beforeEach(function () {
        $this->monthly = ['type' => 'monthly', 'day' => 5];
        // A plain task on 19 Dec, done on 28 Dec.
        $this->donePlain = function (): array {
            $task = $this->tasks->createTask(['text' => 'Haircut', 'date' => '2026-12-19']);

            return $this->tasks->toggleDone($task['id'])->task;
        };
        // Everything shown until the end of February, by date (✓ done).
        $this->shown = fn (): array => app(TaskOccurrences::class)
            ->forUser($this->user, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2027-02-28'))
            ->sortBy('date')
            ->map(fn (Occurrence $item) => ($item->done ? '✓' : '').$item->date)
            ->values()
            ->all();
    });

    test('stays done and counts a completion rule from the day it was done', function () {
        $task = ($this->donePlain)();
        $item = $this->tasks->setRecurrence($task['id'], HAIRCUT);

        expect($item->kind)->toBe(ItemKind::Exception)
            ->and($item->task)->toMatchArray([
                'series_id' => $task['id'], 'occurrence_date' => '2026-12-19', 'date' => '2026-12-19',
                'done' => true, 'done_at' => $task['done_at'],
            ])
            ->and(($this->shown)())->toBe(['✓2026-12-19', '2027-01-18'])
            ->and(Task::count())->toBe(2)
            // Not a new task for the free tier.
            ->and(Task::query()->findOrFail($item->id())->counted_at)->toBeNull();
    });

    test('counts from its own date when done_at is missing', function () {
        $task = ($this->donePlain)();
        Task::query()->whereKey($task['id'])->update(['done_at' => null]);
        $this->tasks->setRecurrence($task['id'], HAIRCUT);

        expect(($this->shown)())->toBe(['✓2026-12-19', '2027-01-09']);
    });

    test('stays done in a scheduled series that turns to completion', function () {
        $series = haircut(overrides: ['recurrence' => ['type' => 'daily', 'every' => 7]]);
        $this->tasks->toggleDone("{$series->id}:2026-12-19");
        $this->tasks->moveTask("{$series->id}:2026-12-26", '2026-12-28');
        // A later one was changed, but not done.
        $this->tasks->updateTask("{$series->id}:2027-01-02", ['notes' => 'Short']);
        $done = $this->tasks->toggleDone("{$series->id}:2026-12-26");

        $item = $this->tasks->setRecurrence($done->id(), HAIRCUT);

        expect($item->id())->toBe($done->id())
            ->and($item->task)->toMatchArray(['done' => true, 'date' => '2026-12-28', 'done_at' => $done->task['done_at']])
            ->and(($this->shown)())->toBe(['✓2026-12-19', '✓2026-12-28', '2027-01-18']);
    });

    test('stays done with a rule on fixed dates', function () {
        $task = ($this->donePlain)();
        $item = $this->tasks->setRecurrence($task['id'], ['type' => 'daily', 'every' => 7, 'until' => '2027-01-02']);

        expect($item->task)->toMatchArray(['done' => true, 'done_at' => $task['done_at']])
            ->and(($this->shown)())->toBe(['✓2026-12-19', '2026-12-26', '2027-01-02']);
    });

    test('keeps its day when the rule skips it', function () {
        $this->tasks->setRecurrence(($this->donePlain)()['id'], $this->monthly);

        expect(($this->shown)())->toBe(['✓2026-12-19', '2027-01-05', '2027-02-05']);
    });

    test('stays when its series is deleted from the first date of a rule that skips its day', function () {
        $task = ($this->donePlain)();
        $done = $this->tasks->setRecurrence($task['id'], $this->monthly);
        $this->tasks->deleteTask("{$task['id']}:2027-01-05", Scope::Future);

        expect(stored($done->id()))->series_id->toBeNull()->deleted_at->toBeNull()
            ->and(($this->shown)())->toBe(['✓2026-12-19']);
    });

    test('stays done when a scheduled series gets another rule on fixed dates', function () {
        $series = haircut(overrides: ['recurrence' => ['type' => 'daily', 'every' => 7]]);
        $done = $this->tasks->toggleDone("{$series->id}:2026-12-19");
        $this->tasks->toggleDone("{$series->id}:2026-12-26");

        $item = $this->tasks->setRecurrence($done->id(), $this->monthly);

        expect($item->id())->toBe($done->id())->and($item->task['done'])->toBeTrue()
            ->and(($this->shown)())->toBe(['✓2026-12-19', '✓2026-12-26', '2027-01-05', '2027-02-05']);
    });

    test('stays done when only it leaves for a rule on fixed dates', function () {
        $series = haircut(overrides: ['recurrence' => ['type' => 'daily', 'every' => 7, 'until' => '2026-12-26']]);
        $done = $this->tasks->toggleDone("{$series->id}:2026-12-19");
        $this->tasks->setRecurrence($done->id(), $this->monthly, Scope::This);

        expect(($this->shown)())->toBe(['✓2026-12-19', '2026-12-26', '2027-01-05', '2027-02-05']);
    });

    test('keeps its checked subtasks, and the next one starts with none', function (array $rule) {
        $checked = ['id' => 's1', 'text' => 'Book', 'done' => true];
        $task = ($this->donePlain)();
        $this->tasks->updateTask($task['id'], ['subtasks' => [$checked]]);

        $item = $this->tasks->setRecurrence($task['id'], $rule);

        expect($item->task['subtasks'])->toBe([$checked])
            ->and(stored($task['id'])['subtasks'])->toBe([[...$checked, 'done' => false]]);
    })->with([
        'completion' => [HAIRCUT],
        'fixed dates' => [['type' => 'daily', 'every' => 7]],
    ]);

    test('keeps its checked subtasks when it changes series, and the next one starts with none', function (Scope $scope) {
        $checked = ['id' => 's1', 'text' => 'Book', 'done' => true];
        $series = haircut(overrides: ['recurrence' => ['type' => 'daily', 'every' => 7]]);
        $done = $this->tasks->toggleDone("{$series->id}:2026-12-19");
        $this->tasks->updateTask($done->id(), ['subtasks' => [$checked]]);

        $item = $this->tasks->setRecurrence($done->id(), HAIRCUT, $scope);
        // The same when its next change is for all future ones.
        $renamed = $this->tasks->updateTask($item->id(), ['text' => 'Barber'], Scope::Future);

        foreach ([$item, $renamed] as $result) {
            expect($result->task['subtasks'])->toBe([$checked])
                ->and(stored((string) $result->task['series_id'])['subtasks'])->toBe([[...$checked, 'done' => false]]);
        }
    })->with([Scope::This, Scope::Future]);
});
