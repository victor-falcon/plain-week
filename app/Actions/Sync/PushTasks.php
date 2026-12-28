<?php

namespace App\Actions\Sync;

use App\Billing\FreeTier;
use App\Models\Task;
use App\Models\TaskLabel;
use App\Models\User;
use App\Tasks\RecurrenceRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class PushTasks
{
    /**
     * Upsert client records for the user with last-write-wins on `updated_at`.
     *
     * Records whose id belongs to another user are rejected, and so are records without the recurrence keys (clients
     * from before v0.0.2) for a stored series or exception, and records from clients that do not understand daily
     * rules (v0.0.3 and older) for a stored daily series, and records from clients before format 4 for a stored series
     * that repeats from completion: those clients cannot represent them. Records older than the stored row are skipped silently (they are neither applied nor rejected). Every applied record gets a fresh, globally increasing version.
     *
     * Label records ({@see TaskLabel}) follow the same last-write-wins rule, keyed by the user and the color, and take
     * their versions from the same block. They are not reported in `applied` (which lists task ids).
     *
     * With `$limitNewTasks` (a free account, {@see FreeTier}), a record that would create a task once the
     * week's limit is reached is not stored and goes to `limited` (a key only present then); the rest of the batch is
     * applied as usual. The count is taken inside the transaction, after the version lock, so concurrent pushes cannot
     * both take the last slot.
     *
     * A row never counted whose client `created_at` is earlier than the account's (a guest's tasks, pushed by the first
     * sync after signing up) is stored as never counting ({@see Task::markNeverCounted()}), with or without the limit:
     * it is never limited, and later edits do not count it either.
     *
     * @param  list<array<string, mixed>>  $records  Validated wire records.
     * @param  list<array{color: string, name: string, updated_at: string}>  $labels  Validated label records.
     * @return array{applied: list<string>, rejected: list<string>, limited?: list<string>, cursor: int}
     */
    public function handle(User $user, array $records, SyncFormat $format, array $labels, bool $limitNewTasks = false): array
    {
        $applied = [];
        $rejected = [];
        $limited = [];

        if ($records !== [] || $labels !== []) {
            DB::transaction(function () use ($user, $records, $labels, $format, $limitNewTasks, &$applied, &$rejected, &$limited) {
                $nextVersion = SyncVersions::reserve(count($records) + count($labels));
                $allowance = $limitNewTasks ? FreeTier::remaining($user) : null;

                // With the limit, also the series the exception rows point at: only a real series exempts them.
                $ids = array_column($records, 'id');
                $ids = $allowance === null ? $ids : [...$ids, ...array_filter(array_column($records, 'series_id'))];

                /** @var array<string, Task> $stored */
                $stored = Task::query()
                    ->whereIn('id', array_unique($ids))
                    ->get()
                    ->keyBy('id')
                    ->all();

                foreach ($records as $record) {
                    $id = $record['id'];
                    $task = $stored[$id] ?? null;

                    if ($task !== null && ($task->user_id !== $user->id || $this->isLegacyWrite($record, $task, $format))) {
                        $rejected[] = $id;

                        continue;
                    }

                    if ($task !== null && CarbonImmutable::parse($record['updated_at'], 'UTC')->lt($task->updated_at)) {
                        continue;
                    }

                    // Made before the account existed (a guest's tasks, pushed by the first sync): never counted.
                    $predatesAccount = $task?->counted_at === null && $this->predatesAccount($record, $user);
                    $creates = ! $predatesAccount && $allowance !== null && $this->createsTask($record, $task, $user, $stored);

                    if ($creates) {
                        if ($allowance === 0) {
                            $limited[] = $id;

                            continue;
                        }

                        $allowance--;
                    }

                    $task ??= new Task;
                    $task->fill($record);

                    // A standalone row is stamped by the model; an exception row whose series is unknown is stamped here.
                    if ($predatesAccount) {
                        $task->markNeverCounted();
                    } elseif ($creates) {
                        $task->counted_at ??= CarbonImmutable::now();
                    }

                    $task->user_id = $user->id;
                    $task->version = $nextVersion++;
                    $task->save();

                    $stored[$id] = $task;
                    $applied[] = $id;
                }

                $this->upsertLabels($user, $labels, $nextVersion);
            });
        }

        return [
            'applied' => array_values(array_unique($applied)),
            'rejected' => array_values(array_unique($rejected)),
            ...$limitNewTasks ? ['limited' => array_values(array_unique($limited))] : [],
            'cursor' => max((int) $user->tasks()->max('version'), (int) $user->taskLabels()->max('version')),
        ];
    }

    /**
     * Last-write-wins upsert of the user's label names; the name is stored trimmed.
     *
     * @param  list<array{color: string, name: string, updated_at: string}>  $labels
     */
    private function upsertLabels(User $user, array $labels, int $nextVersion): void
    {
        if ($labels === []) {
            return;
        }

        /** @var array<string, TaskLabel> $stored */
        $stored = $user->taskLabels()
            ->whereIn('color', array_column($labels, 'color'))
            ->get()
            ->keyBy(fn (TaskLabel $label) => $label->color->value)
            ->all();

        foreach ($labels as $record) {
            $label = $stored[$record['color']] ?? null;

            if ($label !== null && CarbonImmutable::parse($record['updated_at'], 'UTC')->lt($label->updated_at)) {
                continue;
            }

            $label ??= new TaskLabel;
            $label->fill([...$record, 'name' => trim($record['name'])]);
            $label->user_id = $user->id;
            $label->version = $nextVersion++;
            $label->save();
        }
    }

    /**
     * Whether applying the record makes the row a task the user created, for the free limit: a row never counted that
     * becomes live, unless it is an exception row of one of the user's stored series ({@see Task::startsCounting()}).
     * An exception row pointing at anything else (an unknown id, a series refused earlier in this batch) counts like a
     * new task, so a client cannot dodge the limit by setting `series_id`.
     *
     * @param  array<string, mixed>  $record
     * @param  array<string, Task>  $stored  Rows by id, the batch's own and the series its records point at.
     */
    private function createsTask(array $record, ?Task $task, User $user, array $stored): bool
    {
        if ($task?->counted_at !== null || $record['deleted_at'] !== null) {
            return false;
        }

        // Records without the recurrence keys (old clients) keep the stored row's.
        $seriesId = array_key_exists('series_id', $record) ? $record['series_id'] : $task?->series_id;

        if ($seriesId === null) {
            return true;
        }

        $series = $stored[$seriesId] ?? null;

        return $series === null || $series->user_id !== $user->id || $series->recurrence === null;
    }

    /**
     * Whether the record says it was made before the account existed. Trusts the client's `created_at`: a custom client
     * could backdate it (an accepted risk, see docs/saas.md).
     *
     * @param  array<string, mixed>  $record
     */
    private function predatesAccount(array $record, User $user): bool
    {
        return $user->created_at !== null && CarbonImmutable::parse($record['created_at'], 'UTC')->lt($user->created_at);
    }

    /**
     * Whether an old client writes to a row it cannot represent.
     *
     * @param  array<string, mixed>  $record
     */
    private function isLegacyWrite(array $record, Task $task, SyncFormat $format): bool
    {
        if (! array_key_exists('recurrence', $record)) {
            return $task->recurrence !== null || $task->series_id !== null;
        }

        if (! $format->understandsCompletionRules() && RecurrenceRule::countsFromCompletion($task->recurrence)) {
            return true;
        }

        return ! $format->understandsDailyRules() && ($task->recurrence['type'] ?? null) === 'daily';
    }
}
