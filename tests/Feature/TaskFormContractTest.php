<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskFormContractTest extends TestCase
{
    use RefreshDatabase;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();
        $this->actingAs($user);
        $this->project = Project::create(['name' => 'Launch', 'owner_id' => $user->id]);
    }

    public function test_task_can_be_created_edited_completed_and_deleted(): void
    {
        $id = $this->postJson('/api/tasks', [
            'project_id' => $this->project->id,
            'title' => 'Review',
            'assignee_id' => null,
        ])->assertCreated()->json('id');

        $this->putJson("/api/tasks/$id", ['title' => 'Review changes', 'description' => null])
            ->assertOk()->assertJsonPath('title', 'Review changes');
        $this->patchJson("/api/tasks/$id/status", ['status' => 'done'])
            ->assertOk()->assertJsonPath('data.status', 'done');
        $this->getJson("/api/tasks?project_id={$this->project->id}&status=done")
            ->assertOk()->assertJsonPath('data.0.id', $id);
        $this->deleteJson("/api/tasks/$id")->assertOk();
        $this->getJson("/api/tasks/$id")->assertNotFound();
    }

    public function test_invalid_task_fields_return_validation_messages(): void
    {
        $this->postJson('/api/tasks', [
            'project_id' => $this->project->id,
            'title' => str_repeat('x', 256),
            'status' => 'unknown',
            'due_date' => today()->subDay()->toDateString(),
        ])->assertUnprocessable()->assertJsonValidationErrors(['title', 'status', 'due_date']);
    }

    public function test_due_date_can_be_updated_preserved_and_cleared(): void
    {
        $date = today()->addDays(2)->toDateString();
        $id = $this->postJson('/api/tasks', [
            'project_id' => $this->project->id,
            'title' => 'Launch',
        ])->assertCreated()->json('id');

        $this->putJson("/api/tasks/$id", ['due_date' => $date])->assertOk()->assertJsonPath('due_date', $date);
        $this->putJson("/api/tasks/$id", ['title' => 'Launch plan'])->assertOk();
        $this->putJson("/api/tasks/$id", ['due_date' => today()->subDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('due_date');
        $this->getJson('/api/tasks')->assertOk()->assertJsonPath('data.0.due_date', $date);
        $this->putJson("/api/tasks/$id", ['due_date' => null])->assertOk();
        $this->assertDatabaseHas('tasks', ['id' => $id, 'due_date' => null]);
    }

    public function test_selected_due_date_is_returned_when_reopening_a_task(): void
    {
        $date = today()->addWeek()->toDateString();
        $id = $this->postJson('/api/tasks', [
            'project_id' => $this->project->id,
            'title' => 'Review',
            'due_date' => $date,
        ])->assertCreated()->json('id');

        $this->getJson("/api/tasks/$id")->assertOk()->assertJsonPath('data.due_date', $date);
    }
}
