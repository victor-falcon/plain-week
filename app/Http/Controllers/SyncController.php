<?php

namespace App\Http\Controllers;

use App\Actions\Sync\PullTasks;
use App\Actions\Sync\PushTasks;
use App\Actions\Sync\SyncFormat;
use App\Billing\FreeTier;
use App\Http\Requests\Sync\PullRequest;
use App\Http\Requests\Sync\PushRequest;
use App\Http\Resources\TaskResource;
use App\Jobs\SyncGoogleCalendar;
use App\Models\TaskLabel;
use App\Models\User;
use Illuminate\Http\JsonResponse;

class SyncController extends Controller
{
    /**
     * Apply a batch of client records. A free account (only the app API lets one through, see {@see FreeTier}) gets
     * its new tasks limited, and the response adds `limited` and `free`.
     */
    public function push(PushRequest $request, PushTasks $pushTasks): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $free = FreeTier::appliesTo($user);
        $result = $pushTasks->handle($user, $request->records(), SyncFormat::fromRequest($request), $request->labels(), $free);

        // Google Calendar is a paid feature: a calendar connected while the account had a plan is not fed by free syncs.
        if ($result['applied'] !== [] && ! $free) {
            SyncGoogleCalendar::dispatchFor($user, SyncGoogleCalendar::DEBOUNCE_SECONDS);
        }

        if (! $free) {
            unset($result['limited']);

            return response()->json($result);
        }

        return response()->json([...$result, 'free' => FreeTier::summary($user)]);
    }

    /**
     * Return the user's changes after the given cursor.
     */
    public function pull(PullRequest $request, PullTasks $pullTasks): JsonResponse
    {
        $format = SyncFormat::fromRequest($request);
        $result = $pullTasks->handle($request->user(), $request->cursor(), $request->limit(), $format);

        return response()->json([
            'tasks' => TaskResource::collection($result['tasks']),
            ...$format->understandsLabels()
                ? ['labels' => $result['labels']->map(fn (TaskLabel $label) => $label->toRecord())->values()]
                : [],
            'cursor' => $result['cursor'],
            'has_more' => $result['has_more'],
        ]);
    }
}
