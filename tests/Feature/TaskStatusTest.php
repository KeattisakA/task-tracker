<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskStatusTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $assignee;

    private User $otherMember;

    private Project $project;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::forceCreate([
            'name' => 'Admin User',
            'email' => 'admin@test.com',
            'password' => bcrypt('password'),
            'role' => 'admin',
        ]);

        $this->owner = User::create([
            'name' => 'Owner User',
            'email' => 'owner@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $this->assignee = User::create([
            'name' => 'Assignee User',
            'email' => 'assignee@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $this->otherMember = User::create([
            'name' => 'Other Member',
            'email' => 'other@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $this->project = Project::create([
            'owner_id' => $this->owner->id,
            'name' => 'Project Alpha',
            'description' => 'Test Project',
        ]);

        $this->task = Task::create([
            'project_id' => $this->project->id,
            'assignee_id' => $this->assignee->id,
            'title' => 'Task Alpha',
            'description' => 'Test Task',
            'status' => 'todo',
        ]);
    }

    public function test_unauthenticated_user_cannot_update_task_status_returns_401(): void
    {
        $this->patchJson("/api/tasks/{$this->task->id}/status", ['status' => 'doing'])
            ->assertStatus(401);
    }

    public function test_project_owner_can_update_task_status(): void
    {
        $this->actingAs($this->owner)
            ->patchJson("/api/tasks/{$this->task->id}/status", ['status' => 'doing'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'doing');

        $this->assertDatabaseHas('tasks', [
            'id' => $this->task->id,
            'status' => 'doing',
        ]);
    }

    public function test_assignee_can_update_task_status(): void
    {
        $this->actingAs($this->assignee)
            ->patchJson("/api/tasks/{$this->task->id}/status", ['status' => 'done'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'done');

        $this->assertDatabaseHas('tasks', [
            'id' => $this->task->id,
            'status' => 'done',
        ]);
    }

    public function test_admin_can_update_task_status(): void
    {
        $this->actingAs($this->admin)
            ->patchJson("/api/tasks/{$this->task->id}/status", ['status' => 'doing'])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'doing');
    }

    public function test_other_member_cannot_update_task_status_returns_403(): void
    {
        $this->actingAs($this->otherMember)
            ->patchJson("/api/tasks/{$this->task->id}/status", ['status' => 'done'])
            ->assertStatus(403);

        $this->assertDatabaseHas('tasks', [
            'id' => $this->task->id,
            'status' => 'todo',
        ]);
    }

    public function test_invalid_or_missing_status_returns_422(): void
    {
        $this->actingAs($this->owner)
            ->patchJson("/api/tasks/{$this->task->id}/status", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($this->owner)
            ->patchJson("/api/tasks/{$this->task->id}/status", ['status' => 'invalid'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }
}
