<?php

use Illuminate\Support\Facades\DB;

// The tests run on :memory:, where WAL does not apply, so these open the app's sqlite config on a temporary file.
beforeEach(function () {
    $this->path = tempnam(sys_get_temp_dir(), 'plain-week-sqlite-');

    foreach (['first', 'second'] as $name) {
        config(["database.connections.{$name}" => [
            ...config('database.connections.sqlite'),
            'database' => $this->path,
        ]]);
    }
});

afterEach(function () {
    DB::purge('first');
    DB::purge('second');

    foreach (['', '-wal', '-shm'] as $suffix) {
        @unlink($this->path.$suffix);
    }
});

test('the sqlite connection uses write-ahead logging', function () {
    expect(DB::connection('first')->selectOne('pragma journal_mode')->journal_mode)->toBe('wal');
});

test('a transaction takes the write lock when it begins', function () {
    $first = DB::connection('first');
    $second = DB::connection('second');
    $second->statement('pragma busy_timeout = 0');

    // A reader beside the transaction is fine (WAL); a second writer is not, because BEGIN IMMEDIATE already holds
    // the lock before the first query runs.
    $first->transaction(function () use ($second) {
        expect($second->select('select 1'))->toHaveCount(1)
            ->and(fn () => $second->transaction(fn () => null))->toThrow(PDOException::class, 'database is locked');
    });
});
