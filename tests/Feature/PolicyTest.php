<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PolicyTest extends TestCase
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

    public function test_unauthenticated_requests_return_401(): void
    {
        $this->putJson("/api/tasks/{$this->task->id}", ['title' => 'Updated'])
            ->assertStatus(401);

        $this->deleteJson("/api/tasks/{$this->task->id}")
            ->assertStatus(401);

        $this->putJson("/api/projects/{$this->project->id}", ['name' => 'Updated'])
            ->assertStatus(401);

        $this->deleteJson("/api/projects/{$this->project->id}")
            ->assertStatus(401);
    }

    public function test_task_index_keeps_scope_and_filters_when_changing_page(): void
    {
        for ($i = 1; $i <= 21; $i++) {
            $lastTask = Task::create([
                'project_id' => $this->project->id,
                'assignee_id' => $this->assignee->id,
                'title' => "Release step {$i}",
                'status' => 'done',
            ]);
        }

        Task::create([
            'project_id' => $this->project->id,
            'assignee_id' => $this->otherMember->id,
            'title' => 'Release step for another member',
            'status' => 'done',
        ]);
        Task::create([
            'project_id' => $this->project->id,
            'assignee_id' => $this->assignee->id,
            'title' => 'Release follow-up',
            'status' => 'todo',
        ]);
        Task::create([
            'project_id' => $this->project->id,
            'assignee_id' => $this->assignee->id,
            'title' => 'Unrelated task',
            'status' => 'done',
        ]);

        $this->actingAs($this->assignee)
            ->getJson('/api/tasks?search=Release&status=done&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $lastTask->id)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('meta.total', 21);
    }

    public function test_admin_can_update_and_delete_any_task(): void
    {
        $this->actingAs($this->admin)
            ->putJson("/api/tasks/{$this->task->id}", [
                'title' => 'Admin Edited Task',
            ])
            ->assertStatus(200);

        $this->actingAs($this->admin)
            ->deleteJson("/api/tasks/{$this->task->id}")
            ->assertStatus(200);
    }

    public function test_project_owner_can_update_and_delete_task(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/tasks/{$this->task->id}", [
                'title' => 'Owner Edited Task',
            ])
            ->assertStatus(200);

        $this->actingAs($this->owner)
            ->deleteJson("/api/tasks/{$this->task->id}")
            ->assertStatus(200);
    }

    public function test_assignee_cannot_update_task_details_or_assign_but_can_update_status(): void
    {
        $this->actingAs($this->assignee)
            ->putJson("/api/tasks/{$this->task->id}", [
                'title' => 'Assignee Edited Task',
            ])
            ->assertStatus(403);

        $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/assign", [
                'assignee_id' => $this->otherMember->id,
            ])
            ->assertStatus(403);

        $this->actingAs($this->assignee)
            ->patchJson("/api/tasks/{$this->task->id}/status", [
                'status' => 'doing',
            ])
            ->assertStatus(200);
    }

    public function test_assignee_cannot_delete_task_returns_403(): void
    {
        $this->actingAs($this->assignee)
            ->deleteJson("/api/tasks/{$this->task->id}")
            ->assertStatus(403);
    }

    public function test_other_member_cannot_update_or_delete_task_returns_403(): void
    {
        $this->actingAs($this->otherMember)
            ->putJson("/api/tasks/{$this->task->id}", [
                'title' => 'Hacker Edited Task',
            ])
            ->assertStatus(403);

        $this->actingAs($this->otherMember)
            ->deleteJson("/api/tasks/{$this->task->id}")
            ->assertStatus(403);
    }

    public function test_admin_and_owner_can_update_and_delete_project(): void
    {
        $this->actingAs($this->owner)
            ->putJson("/api/projects/{$this->project->id}", [
                'name' => 'Owner Renamed Project',
            ])
            ->assertStatus(200);

        $this->actingAs($this->admin)
            ->deleteJson("/api/projects/{$this->project->id}")
            ->assertStatus(200);
    }

    public function test_other_member_cannot_update_or_delete_project_returns_403(): void
    {
        $this->actingAs($this->otherMember)
            ->putJson("/api/projects/{$this->project->id}", [
                'name' => 'Hacker Renamed Project',
            ])
            ->assertStatus(403);

        $this->actingAs($this->otherMember)
            ->deleteJson("/api/projects/{$this->project->id}")
            ->assertStatus(403);
    }

    public function test_user_cannot_escalate_role_via_profile_update(): void
    {
        $this->actingAs($this->otherMember)
            ->patchJson('/api/me', [
                'name' => 'Somchai',
                'role' => 'admin',
            ])
            ->assertStatus(200);

        $this->assertDatabaseHas('users', [
            'id' => $this->otherMember->id,
            'name' => 'Somchai',
            'role' => 'member',
        ]);
    }

    public function test_me_endpoint_returns_user_resource_without_password(): void
    {
        $response = $this->actingAs($this->otherMember)
            ->getJson('/api/me')
            ->assertStatus(200)
            ->assertJsonStructure([
                'data' => ['id', 'name', 'email', 'role', 'created_at'],
            ]);

        $this->assertArrayNotHasKey('password', $response->json('data'));
    }

    public function test_login_rate_limit_throttle(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', [
                'email' => 'wrong@test.com',
                'password' => 'wrong-pass',
            ])->assertStatus(401);
        }

        // 6th attempt should be blocked with 429
        $this->postJson('/api/login', [
            'email' => 'wrong@test.com',
            'password' => 'wrong-pass',
        ])->assertStatus(429);
    }

    public function test_other_member_cannot_view_task_or_project_returns_403(): void
    {
        $this->actingAs($this->otherMember)
            ->getJson("/api/tasks/{$this->task->id}")
            ->assertStatus(403);

        $this->actingAs($this->otherMember)
            ->getJson("/api/projects/{$this->project->id}")
            ->assertStatus(403);
    }

    public function test_project_task_filter_includes_all_project_tasks_for_admin_and_only_visible_tasks_for_member(): void
    {
        $sameNameProject = Project::create([
            'name' => $this->project->name,
            'owner_id' => $this->otherMember->id,
        ]);

        $otherTask = Task::create([
            'project_id' => $sameNameProject->id,
            'title' => 'Task in project with same name',
            'status' => 'todo',
            'assignee_id' => $this->assignee->id,
        ]);

        $unassignedTask = Task::create([
            'project_id' => $this->project->id,
            'title' => 'Unassigned task in the selected project',
            'status' => 'todo',
        ]);

        $url = "/api/tasks?project_id={$this->project->id}";
        $this->actingAs($this->admin)
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.1.id', $unassignedTask->id)
            ->assertJsonMissing(['title' => $otherTask->title]);

        $this->actingAs($this->assignee)
            ->getJson($url)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->task->id);
    }

    public function test_other_member_cannot_create_task_in_another_users_project_returns_403(): void
    {
        $this->actingAs($this->otherMember)
            ->postJson('/api/tasks', [
                'project_id' => $this->project->id,
                'title' => 'Unauthorized Task',
            ])
            ->assertStatus(403);
    }

    public function test_creating_project_sets_authenticated_user_as_owner(): void
    {
        $this->actingAs($this->otherMember)
            ->postJson('/api/projects', [
                'name' => 'My Owned Project',
                'description' => 'Owned by otherMember',
            ])
            ->assertStatus(201);

        $this->assertDatabaseHas('projects', [
            'name' => 'My Owned Project',
            'owner_id' => $this->otherMember->id,
        ]);
    }

    public function test_project_index_is_scoped_to_owner_and_assignee(): void
    {
        $this->actingAs($this->otherMember)
            ->getJson('/api/projects')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->assignee)
            ->getJson('/api/projects')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->actingAs($this->owner)
            ->getJson('/api/projects')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }
}
