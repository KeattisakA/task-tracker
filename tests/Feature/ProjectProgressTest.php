<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_progress_counts_only_tasks_visible_to_the_viewer(): void
    {
        $owner = User::factory()->create(['role' => 'member']);
        $member = User::factory()->create(['role' => 'member']);
        $admin = User::factory()->create(['role' => 'admin']);
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'Release']);
        $project->tasks()->createMany([
            ['title' => 'First', 'status' => 'done', 'assignee_id' => $member->id],
            ['title' => 'Next', 'status' => 'todo', 'assignee_id' => $member->id],
            ['title' => 'Private', 'status' => 'done', 'assignee_id' => $owner->id],
        ]);

        foreach ([[$owner, 3, 2], [$member, 2, 1], [$admin, 3, 2]] as [$viewer, $total, $done]) {
            $this->actingAs($viewer)->getJson('/api/projects')->assertOk()
                ->assertJsonPath('data.0.tasks_count', $total)
                ->assertJsonPath('data.0.done_tasks_count', $done)
                ->assertJsonMissingPath('data.0.tasks');
            $this->getJson('/api/tasks')->assertOk()->assertJsonCount($total, 'data');
        }

        $this->actingAs(User::factory()->create(['role' => 'member']))
            ->getJson('/api/projects')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_header_counts_completed_tasks_across_pages_and_projects_for_each_viewer(): void
    {
        $owner = User::factory()->create(['role' => 'member']);
        $member = User::factory()->create(['role' => 'member']);
        $admin = User::factory()->create(['role' => 'admin']);
        $other = User::factory()->create(['role' => 'member']);
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'Release']);
        $second = Project::create(['owner_id' => $member->id, 'name' => 'Other']);
        for ($i = 0; $i < 21; $i++) {
            $project->tasks()->create(['title' => "Task $i", 'status' => 'done']);
        }
        $project->tasks()->create(['title' => 'Assigned', 'status' => 'done', 'assignee_id' => $member->id]);
        $project->tasks()->create(['title' => 'Pending', 'status' => 'todo', 'assignee_id' => $member->id]);
        $second->tasks()->create(['title' => 'Private', 'status' => 'done']);

        $this->getJson('/api/tasks/done-count')->assertUnauthorized();
        foreach ([[$owner, 22], [$member, 2], [$admin, 23], [$other, 0]] as [$viewer, $expected]) {
            $this->actingAs($viewer)->getJson('/api/tasks/done-count')
                ->assertOk()->assertExactJson(['done_count' => $expected]);
        }
    }

    public function test_empty_project_has_zero_counts(): void
    {
        $owner = User::factory()->create();
        Project::create(['owner_id' => $owner->id, 'name' => 'Empty']);
        $this->actingAs($owner)->getJson('/api/projects')->assertOk()
            ->assertJsonPath('data.0.tasks_count', 0)
            ->assertJsonPath('data.0.done_tasks_count', 0);
    }
}
