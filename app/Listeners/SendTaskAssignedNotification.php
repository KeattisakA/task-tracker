<?php

namespace App\Listeners;

use App\Events\TaskAssigned;
use App\Notifications\TaskAssignedNotification;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Log;

class SendTaskAssignedNotification
{
    /**
     * Create the event listener.
     */
    public function __construct() {}

    /**
     * Handle the event.
     */
    public function handle(TaskAssigned $event): void
    {
        $assignee = $event->task->assignee;

        if ($assignee) {
            $assignee->notify(
                new TaskAssignedNotification($event->task)
            );

            $context = [
                'task_id' => $event->task->id,
                'assignee_id' => $assignee->id,
            ];

            Log::channel('job')->info('Task assigned notification queued', $context);
            Log::channel('email')->info('Task assigned notification queued', $context);
        }
    }

    public function handleSent(NotificationSent $event): void
    {
        if (! $event->notification instanceof TaskAssignedNotification) {
            return;
        }

        Log::channel($event->channel === 'mail' ? 'email' : 'job')
            ->info('Task assigned notification sent', [
                'channel' => $event->channel,
                'task_id' => $event->notification->task->id,
                'assignee_id' => $event->notifiable->getKey(),
            ]);
    }
}
