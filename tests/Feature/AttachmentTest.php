<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttachmentTest extends TestCase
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
        config(['filesystems.default' => 'local']);
        Storage::fake('local');

        $this->owner = User::forceCreate([
            'name' => 'Owner User',
            'email' => 'owner@test.com',
            'password' => bcrypt('password'),
            'role' => 'member',
        ]);

        $this->assignee = User::forceCreate([
            'name' => 'Assignee User',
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
            'title' => 'Test Task',
            'description' => 'Test Task Description',
            'status' => 'todo',
        ]);
    }

    public function test_user_with_permission_can_upload_attachment(): void
    {
        $file = UploadedFile::fake()->create('document.pdf', 1024, 'application/pdf');

        $response = $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => $file,
            ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => ['id', 'task_id', 'original_name', 'size', 'created_at'],
            ]);

        $attachment = $this->task->attachments()->first();
        $this->assertNotNull($attachment);
        $this->assertEquals('document.pdf', $attachment->original_name);
        Storage::disk(config('filesystems.default'))->assertExists($attachment->path);
    }

    public function test_assignee_cannot_delete_an_owners_file(): void
    {
        $id = $this->actingAs($this->owner)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => UploadedFile::fake()->create('owner.pdf', 100, 'application/pdf'),
                'uploaded_by' => $this->assignee->id,
            ])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('attachments', ['id' => $id, 'uploaded_by' => $this->owner->id]);
        $this->actingAs($this->assignee)->deleteJson("/api/attachments/$id")->assertForbidden();
        $this->actingAs($this->owner)->deleteJson("/api/attachments/$id")->assertOk();
    }

    public function test_reassignment_does_not_transfer_file_deletion_rights(): void
    {
        $id = $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => UploadedFile::fake()->create('report.pdf', 100, 'application/pdf'),
            ])->assertCreated()->json('data.id');

        $this->task->update(['assignee_id' => $this->otherMember->id]);
        $this->actingAs($this->assignee)->deleteJson("/api/attachments/$id")->assertForbidden();
        $this->actingAs($this->otherMember)->deleteJson("/api/attachments/$id")->assertForbidden();
        $this->assertDatabaseHas('attachments', ['id' => $id]);
    }

    public function test_upload_fails_when_file_exceeds_size_or_wrong_mime(): void
    {
        // 6 MB file (exceeds 5120 KB limit)
        $largeFile = UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf');

        $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => $largeFile,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);

        // Invalid extension (.exe)
        $exeFile = UploadedFile::fake()->create('danger.exe', 500, 'application/x-msdownload');

        $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => $exeFile,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['file']);
    }

    public function test_other_member_cannot_upload_attachment_returns_403(): void
    {
        $file = UploadedFile::fake()->create('document.pdf', 500, 'application/pdf');

        $this->actingAs($this->otherMember)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => $file,
            ])
            ->assertStatus(403);
    }

    public function test_authorized_user_can_download_and_delete_attachment(): void
    {
        $file = UploadedFile::fake()->create('notes.docx', 800, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        $uploadResponse = $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => $file,
            ]);

        $attachmentId = $uploadResponse->json('data.id');
        $attachment = $this->task->attachments()->find($attachmentId);

        // Download by owner
        $this->actingAs($this->owner)
            ->get("/api/attachments/{$attachment->id}/download")
            ->assertStatus(200);

        // The current assignee uploaded this file.
        $this->actingAs($this->assignee)
            ->deleteJson("/api/attachments/{$attachment->id}")
            ->assertStatus(200);

        // Assert removed from DB and disk
        $this->assertDatabaseMissing('attachments', ['id' => $attachment->id]);
        Storage::disk(config('filesystems.default'))->assertMissing($attachment->path);
    }

    public function test_authorized_user_can_get_s3_temporary_signed_url(): void
    {
        Storage::fake('s3')->buildTemporaryUrlsUsing(
            fn ($path, $expires) => 'https://files.example.test/'.$path.'?expires='.$expires->getTimestamp()
        );
        $this->freezeTime();
        config(['filesystems.default' => 's3']);

        $file = UploadedFile::fake()->create('report.pdf', 500, 'application/pdf');

        $uploadResponse = $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => $file,
            ]);

        $uploadResponse->assertStatus(201)
            ->assertJsonStructure([
                'data' => ['id', 'task_id', 'original_name', 'size', 'created_at'],
            ]);

        $attachmentId = $uploadResponse->json('data.id');

        $response = $this->actingAs($this->owner)
            ->getJson("/api/attachments/{$attachmentId}/signed-url");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'download_url',
                'expires_in',
            ]);

        $path = $this->task->attachments()->findOrFail($attachmentId)->path;
        $expected = 'https://files.example.test/'.$path.'?expires='.now()->addMinutes(15)->timestamp;
        $response->assertJsonPath('download_url', $expected);

        // Test download endpoint with S3 returns signed url
        $downloadResponse = $this->actingAs($this->owner)
            ->getJson("/api/attachments/{$attachmentId}/download");

        $downloadResponse->assertOk()->assertJsonPath('download_url', $expected);
        $this->get("/api/attachments/{$attachmentId}/download?redirect=1")->assertRedirect($expected);
    }

    public function test_guest_cannot_request_a_link_or_download_by_id(): void
    {
        $id = $this->createAttachment()->id;

        $this->getJson("/api/attachments/$id/signed-url")->assertUnauthorized();
        $this->getJson("/api/attachments/$id/download")->assertUnauthorized();
        $this->get("/api/public/attachments/$id/download")->assertForbidden();
    }

    public function test_unsigned_public_route_cannot_redirect_to_s3(): void
    {
        config(['filesystems.default' => 's3']);
        Storage::fake('s3');
        $id = $this->createAttachment()->id;

        $this->get("/api/public/attachments/$id/download")->assertForbidden();
    }

    public function test_unrelated_member_cannot_request_a_link_or_download(): void
    {
        $id = $this->createAttachment()->id;

        $this->actingAs($this->otherMember);
        $this->getJson("/api/attachments/$id/signed-url")->assertForbidden();
        $this->getJson("/api/attachments/$id/download")->assertForbidden();
    }

    public function test_assignee_can_issue_a_local_link_valid_for_fifteen_minutes(): void
    {
        $this->freezeTime();
        $id = $this->createAttachment()->id;

        $url = $this->actingAs($this->assignee)
            ->getJson("/api/attachments/$id/signed-url")
            ->assertOk()
            ->assertJsonPath('expires_in', '15 minutes')
            ->json('download_url');

        $this->app['auth']->forgetGuards();
        $this->assertGuest();
        $this->travel(14)->minutes();
        $this->travel(59)->seconds();
        $this->get($url)->assertOk()
            ->assertDownload('notes.pdf')
            ->assertStreamedContent('private notes');
        $this->travel(2)->seconds();
        $this->get($url)->assertForbidden();
    }

    public function test_signed_link_cannot_be_reused_for_another_attachment_or_modified(): void
    {
        $id = $this->createAttachment()->id;
        $otherId = $this->createAttachment('other.pdf')->id;
        $url = $this->actingAs($this->owner)
            ->getJson("/api/attachments/$id/signed-url")
            ->assertOk()->json('download_url');

        $this->app['auth']->forgetGuards();
        $this->get(str_replace("/$id/download", "/$otherId/download", $url))->assertForbidden();
        $this->get($url.'&extra=1')->assertForbidden();
        $extended = preg_replace('/expires=\d+/', 'expires='.now()->addDay()->timestamp, $url);
        $this->get($extended)->assertForbidden();
    }

    private function createAttachment(string $name = 'notes.pdf'): Attachment
    {
        $path = "tasks/{$this->task->id}/$name";
        Storage::disk()->put($path, 'private notes');

        return $this->task->attachments()->create([
            'uploaded_by' => $this->owner->id,
            'path' => $path,
            'original_name' => $name,
            'size' => strlen('private notes'),
        ]);
    }
}
