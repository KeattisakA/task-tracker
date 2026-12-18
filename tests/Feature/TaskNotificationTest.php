<?php

namespace Tests\Feature;

use App\Events\TaskAssigned;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskAssignedNotification;
use App\Services\TaskService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class TaskNotificationTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $assignee;

    private User $otherMember;

    private Project $project;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::forceCreate([
            'name' => 'Project Owner',
            'email' => 'owner@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $this->assignee = User::forceCreate([
            'name' => 'Assigned Developer',
            'email' => 'assignee@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $this->otherMember = User::forceCreate([
            'name' => 'Other Member',
            'email' => 'other@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $this->project = Project::create([
            'owner_id' => $this->owner->id,
            'name' => 'Test Project',
            'description' => 'Test Project Description',
        ]);

        $this->task = Task::create([
            'project_id' => $this->project->id,
            'assignee_id' => $this->assignee->id,
            'title' => 'Design API Architecture',
            'description' => 'Create REST endpoints',
            'status' => 'pending',
        ]);
    }

    public function test_task_has_assignee_relationship(): void
    {
        $this->assertInstanceOf(User::class, $this->task->assignee);
        $this->assertEquals($this->assignee->id, $this->task->assignee->id);
    }

    public function test_task_assigned_event_dispatches_and_triggers_listener_notification(): void
    {
        Notification::fake();

        // Dispatch Event
        TaskAssigned::dispatch($this->task);

        // Assert notification was sent to assignee
        Notification::assertSentTo(
            $this->assignee,
            TaskAssignedNotification::class,
            function (TaskAssignedNotification $notification) {
                return $notification->task->id === $this->task->id;
            }
        );
    }

    public function test_task_assigned_notification_structure(): void
    {
        $notification = new TaskAssignedNotification($this->task);

        $channels = $notification->via($this->assignee);
        $this->assertEquals(['mail', 'database'], $channels);

        $mail = $notification->toMail($this->assignee);
        $this->assertEquals('Task Assigned: Design API Architecture', $mail->subject);
        $this->assertContains("Task: Design API Architecture (#{$this->task->id})", $mail->introLines);

        $data = $notification->toArray($this->assignee);
        $this->assertEquals([
            'task_id' => $this->task->id,
            'title' => 'Design API Architecture',
        ], $data);
    }

    public function test_creating_task_with_assignee_queues_and_processes_mail_and_database_notifications(): void
    {
        config(['queue.default' => 'database', 'mail.default' => 'array']);
        $mailTransport = Mail::mailer('array')->getSymfonyTransport();
        $payload = ['project_id' => $this->project->id, 'title' => 'New assigned task'];

        $this->actingAs($this->owner)
            ->postJson('/api/tasks', $payload)
            ->assertCreated();
        $this->assertDatabaseCount('jobs', 0);

        $response = $this->postJson('/api/tasks', [
            ...$payload,
            'assignee_id' => $this->assignee->id,
        ])->assertCreated()->assertJsonPath('assignee.id', $this->assignee->id);

        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('notifications', 0);

        $this->artisan('queue:work', [
            'connection' => 'database',
            '--stop-when-empty' => true,
            '--sleep' => 0,
        ])->assertExitCode(0);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('notifications', 1);
        $this->assertSame($response->json('id'), $this->assignee->notifications()->sole()->data['task_id']);
        $this->assertCount(1, $mailTransport->messages());
    }

    public function test_assign_endpoint_updates_assignee_and_dispatches_notification(): void
    {
        Notification::fake();

        $response = $this->actingAs($this->owner)
            ->postJson("/api/tasks/{$this->task->id}/assign", [
                'assignee_id' => $this->otherMember->id,
            ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Task assigned successfully',
            ]);

        $this->assertDatabaseHas('tasks', [
            'id' => $this->task->id,
            'assignee_id' => $this->otherMember->id,
        ]);

        Notification::assertSentTo(
            $this->otherMember,
            TaskAssignedNotification::class
        );
    }

    public function test_assign_endpoint_validates_assignee_id(): void
    {
        $this->actingAs($this->owner)
            ->postJson("/api/tasks/{$this->task->id}/assign", [
                'assignee_id' => 99999,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['assignee_id']);
    }

    public function test_assign_endpoint_unauthorized_user_forbidden(): void
    {
        $this->actingAs($this->otherMember)
            ->postJson("/api/tasks/{$this->task->id}/assign", [
                'assignee_id' => $this->otherMember->id,
            ])
            ->assertStatus(403);
    }

    public function test_task_service_assigns_user_and_dispatches_event(): void
    {
        Event::fake([TaskAssigned::class]);

        $this->task->load('assignee');
        $service = new TaskService;
        $updatedTask = $service->assign($this->task, $this->otherMember);

        $this->assertEquals($this->otherMember->id, $updatedTask->assignee_id);
        $this->assertTrue($updatedTask->assignee->is($this->otherMember));
        $this->assertDatabaseHas('tasks', [
            'id' => $this->task->id,
            'assignee_id' => $this->otherMember->id,
        ]);

        Event::assertDispatched(TaskAssigned::class, function ($event) {
            return $event->task->id === $this->task->id;
        });
    }
}
