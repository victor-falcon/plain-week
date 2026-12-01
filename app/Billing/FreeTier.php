<?php

namespace App\Billing;

use App\Models\Task;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Free accounts on the app API (SaaS mode): an account without a plan syncs, but may create at most
 * `saas.free_weekly_task_limit` tasks per ISO week (Monday to Sunday in its time zone). Created means
 * {@see Task::startsCounting()}: edits, completions, deletes, tombstones and exception rows never count.
 * The web sync stays paid-only (`EnsureHasAccess`).
 */
class FreeTier
{
    /**
     * Whether the limit applies to the account: SaaS mode on and no plan.
     */
    public static function appliesTo(User $user): bool
    {
        return config('saas.enabled') && ! $user->hasAccess();
    }

    public static function weeklyLimit(): int
    {
        return config()->integer('saas.free_weekly_task_limit');
    }

    /**
     * How many more tasks the account may create this week.
     */
    public static function remaining(User $user): int
    {
        return max(0, self::weeklyLimit() - self::createdThisWeek($user));
    }

    public static function createdThisWeek(User $user): int
    {
        [$start, $end] = self::week($user);

        return $user->tasks()->where('counted_at', '>=', $start)->where('counted_at', '<', $end)->count();
    }

    /**
     * What the apps show (`GET /api/v1/me`, a free push): the limit, the count and when the week starts over.
     *
     * @return array{weeklyLimit: int, createdThisWeek: int, resetsAt: string}
     */
    public static function summary(User $user): array
    {
        return [
            'weeklyLimit' => self::weeklyLimit(),
            'createdThisWeek' => self::createdThisWeek($user),
            'resetsAt' => self::week($user)[1]->toIso8601ZuluString(),
        ];
    }

    /**
     * The current ISO week in the user's time zone, as UTC instants: [Monday 00:00, next Monday 00:00).
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private static function week(User $user): array
    {
        $start = CarbonImmutable::now($user->timezoneOrDefault())->startOfWeek(CarbonImmutable::MONDAY);

        return [$start->utc(), $start->addWeek()->utc()];
    }
}
