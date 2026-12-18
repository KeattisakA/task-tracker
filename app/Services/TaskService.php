<?php

namespace App\Services;

use App\Events\TaskAssigned;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class TaskService
{
    public function assign(Task $task, User $to): Task
    {
        $task->assignee()->associate($to);
        $task->save();
        $this->notifyAssignment($task);

        return $task;
    }

    public function notifyAssignment(Task $task): void
    {
        Log::info('Task assigned', [
            'task_id' => $task->id,
            'assignee_id' => $task->assignee_id,
            'by_user_id' => auth()->id(),
        ]);

        TaskAssigned::dispatch($task);
    }
}
