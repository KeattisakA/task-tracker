<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $assignee;

    private User $other;

    private Task $task;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->assignee = User::factory()->create();
        $this->other = User::factory()->create();
        $project = Project::create(['name' => 'Example', 'owner_id' => $this->owner->id]);
        $this->task = $project->tasks()->create(['title' => 'Review', 'assignee_id' => $this->assignee->id]);
    }

    public function test_guests_cannot_use_comment_routes(): void
    {
        $comment = $this->task->comments()->create(['body' => 'Existing']);

        $this->getJson('/api/comments')->assertUnauthorized();
        $this->getJson("/api/tasks/{$this->task->id}/comments")->assertUnauthorized();
        $this->postJson("/api/tasks/{$this->task->id}/comments", ['body' => 'Hello'])->assertUnauthorized();
        $this->deleteJson("/api/comments/{$comment->id}")->assertUnauthorized();
    }

    public function test_unrelated_member_cannot_read_post_or_delete_comments(): void
    {
        $comment = $this->task->comments()->create(['body' => 'Private']);
        $url = "/api/tasks/{$this->task->id}/comments";

        $this->actingAs($this->other);
        $this->getJson($url)->assertForbidden();
        $this->postJson($url, ['body' => 'Hello'])->assertForbidden();
        $this->postJson($url, [])->assertForbidden();
        $this->deleteJson("/api/comments/{$comment->id}")->assertForbidden();
        $this->getJson('/api/comments')->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->assertDatabaseCount('comments', 1);
        $this->assertModelExists($comment);
    }

    public function test_assignee_can_post_as_self_and_owner_can_read_author(): void
    {
        $url = "/api/tasks/{$this->task->id}/comments";
        $author = ['id' => $this->assignee->id, 'name' => $this->assignee->name];
        $response = $this->actingAs($this->assignee)->postJson($url, [
            'body' => 'Ready',
            'user_id' => $this->other->id,
            'task_id' => 999,
        ])->assertCreated()->assertJsonPath('author', $author)->assertJsonPath('body', 'Ready');

        $this->assertDatabaseHas('comments', [
            'id' => $response->json('id'),
            'user_id' => $this->assignee->id,
            'task_id' => $this->task->id,
        ]);
        $this->actingAs($this->owner)->getJson($url)->assertOk()
            ->assertJsonPath('data.0.author', $author)->assertJsonPath('meta.per_page', 10);
    }

    public function test_global_list_filters_tasks_before_pagination(): void
    {
        $this->task->comments()->create(['body' => 'Assigned', 'user_id' => $this->owner->id]);
        $owned = Project::create(['name' => 'Owned', 'owner_id' => $this->assignee->id]);
        $owned->tasks()->create(['title' => 'Mine'])->comments()->create(['body' => 'Owned']);
        $hidden = $this->task->project->tasks()->create(['title' => 'Unassigned']);
        $hidden->comments()->create(['body' => 'Hidden']);

        $this->actingAs($this->assignee)->getJson('/api/comments')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonCount(2, 'data')
            ->assertJsonFragment(['body' => 'Assigned'])->assertJsonFragment(['body' => 'Owned'])
            ->assertJsonMissing(['body' => 'Hidden'])->assertJsonFragment(['name' => $this->owner->name]);
    }

    public function test_assignee_can_delete_only_their_own_comment(): void
    {
        $mine = $this->task->comments()->create(['body' => 'Mine', 'user_id' => $this->assignee->id]);
        $other = $this->task->comments()->create(['body' => 'Other', 'user_id' => $this->owner->id]);

        $this->actingAs($this->assignee);
        $this->deleteJson("/api/comments/{$other->id}")->assertForbidden();
        $this->deleteJson("/api/comments/{$mine->id}")->assertOk();
        $this->assertModelExists($other);
        $this->assertModelMissing($mine);
    }

    public function test_project_owner_can_delete_others_comments_and_manage_legacy_comments(): void
    {
        $legacy = $this->task->comments()->create(['body' => 'Legacy']);
        $url = "/api/tasks/{$this->task->id}/comments";
        $this->actingAs($this->assignee)->deleteJson("/api/comments/{$legacy->id}")->assertForbidden();
        $this->actingAs($this->owner)->getJson($url)->assertOk()
            ->assertJsonStructure(['data' => [['author']]])->assertJsonPath('data.0.author', null);
        $other = $this->task->comments()->create(['body' => 'Other', 'user_id' => $this->assignee->id]);
        $this->deleteJson("/api/comments/{$legacy->id}")->assertOk();
        $this->deleteJson("/api/comments/{$other->id}")->assertOk();
        $this->assertDatabaseEmpty('comments');
    }

    public function test_admin_can_read_create_and_delete_across_projects(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $url = "/api/tasks/{$this->task->id}/comments";
        $comment = $this->task->comments()->create(['body' => 'Other', 'user_id' => $this->owner->id]);

        $this->actingAs($admin)->getJson('/api/comments')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.id', $comment->id);
        $this->postJson($url, ['body' => 'Admin'])->assertCreated()->assertJsonPath('author.id', $admin->id);
        $this->deleteJson("/api/comments/{$comment->id}")->assertOk();
        $this->assertModelMissing($comment);
    }

    public function test_deleting_author_preserves_comment_without_attributing_it_to_someone_else(): void
    {
        $url = "/api/tasks/{$this->task->id}/comments";
        $this->actingAs($this->assignee)->postJson($url, ['body' => 'Keep me'])->assertCreated();
        $this->assignee->delete();

        $this->assertDatabaseHas('comments', ['body' => 'Keep me', 'user_id' => null]);
        $this->actingAs($this->owner)->getJson($url)->assertOk()
            ->assertJsonPath('data.0.body', 'Keep me')->assertJsonPath('data.0.author', null);
    }

    public function test_owner_must_provide_a_valid_body(): void
    {
        $url = "/api/tasks/{$this->task->id}/comments";
        $this->actingAs($this->owner);
        $this->postJson($url, [])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson($url, ['body' => str_repeat('a', 1001)])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson($url, ['body' => 'Valid'])->assertCreated()->assertJsonPath('author.id', $this->owner->id);
    }
}
