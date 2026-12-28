<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\Describe;
use App\Mcp\Support\Planner;
use App\Mcp\Support\TaskOutput;
use App\Mcp\Support\WriteResult;
use App\Tasks\PlannerItem;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

#[Name('carry_over')]
#[Description('"Move unfinished tasks to today", like the planner\'s button: every task not done and dated before today (user\'s time zone) moves to today, after the tasks already there, oldest day first. Of recurring tasks, only the pending occurrence of one that repeats some days after it is done moves (it gets its own id); those on fixed dates never do. Returns today\'s date and the moved tasks.')]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class CarryOver extends WriteTool
{
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, Planner $planner): WriteResult
    {
        $today = $planner->today();
        $ids = fn (array $items) => array_values(array_map(fn (PlannerItem $item) => $item->id(), $items));
        // carryOverTasks only returns how many it moved: they are the tasks new in today's list (same transaction).
        $before = $ids($planner->tasks->listTasksIn($today));
        $count = $planner->tasks->carryOverTasks($today);
        $moved = array_values(array_filter(
            $planner->tasks->listTasksIn($today),
            fn (PlannerItem $item) => ! in_array($item->id(), $before, true),
        ));

        return new WriteResult(
            ['today' => $today, 'moved' => $count, 'tasks' => TaskOutput::items($moved, $planner->labels)],
            $count === 0
                ? null
                : 'Moved '.Describe::count($count, 'unfinished task').' to today ('.$planner->dateLabel($today).')',
            $ids($moved),
        );
    }
}
