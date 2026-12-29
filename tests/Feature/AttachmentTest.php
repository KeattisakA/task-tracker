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

    public function test_assignee_sees_only_this_tasks_files_and_can_delete_only_their_own(): void
    {
        $this->freezeTime();
        $ownerFile = $this->createAttachment();
        $mine = $this->createAttachment('ของฉัน.pdf', $this->assignee);
        $otherTask = $this->project->tasks()->create(['title' => 'Another task', 'assignee_id' => $this->assignee->id]);
        $otherTask->attachments()->create(['path' => 'private/other.pdf', 'original_name' => 'other.pdf', 'size' => 4]);

        $this->actingAs($this->assignee)->getJson("/api/tasks/{$this->task->id}/attachments")
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $mine->id)
            ->assertJsonPath('data.0.task_id', $this->task->id)
            ->assertJsonPath('data.0.original_name', 'ของฉัน.pdf')
            ->assertJsonPath('data.0.size', $mine->size)
            ->assertJsonPath('data.0.created_at', $mine->created_at->toJSON())
            ->assertJsonPath('data.0.can_delete', true)
            ->assertJsonPath('data.1.id', $ownerFile->id)
            ->assertJsonPath('data.1.can_delete', false)
            ->assertJsonMissingPath('data.0.path')
            ->assertJsonMissingPath('data.0.uploaded_by')
            ->assertJsonMissingPath('data.0.download_url');
    }

    public function test_list_marks_other_users_files_and_legacy_files_deletable_for_owner_and_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->createAttachment('shared.pdf', $this->assignee);
        $this->createAttachment('legacy.pdf')->update(['uploaded_by' => null]);
        $url = "/api/tasks/{$this->task->id}/attachments";

        foreach ([$this->owner, $admin] as $viewer) {
            $this->actingAs($viewer)->getJson($url)->assertOk()
                ->assertJsonPath('data.0.can_delete', true)
                ->assertJsonPath('data.1.can_delete', true);
        }

        $this->actingAs($this->assignee)->getJson($url)->assertOk()
            ->assertJsonPath('data.0.original_name', 'legacy.pdf')
            ->assertJsonPath('data.0.can_delete', false);
    }

    public function test_attachment_list_denies_guests_and_users_assigned_only_to_another_task(): void
    {
        $this->createAttachment();
        $this->project->tasks()->create(['title' => 'Other task', 'assignee_id' => $this->otherMember->id]);
        $url = "/api/tasks/{$this->task->id}/attachments";

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($this->otherMember)->getJson($url)->assertForbidden()->assertJsonMissingPath('data');
    }

    public function test_empty_attachment_list_and_missing_task_have_different_responses(): void
    {
        $this->actingAs($this->owner)->getJson("/api/tasks/{$this->task->id}/attachments")
            ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
        $this->getJson('/api/tasks/999999/attachments')->assertNotFound();
    }

    public function test_attachment_list_paginates_newest_first_without_per_file_queries(): void
    {
        $this->freezeTime();
        foreach (range(1, 10) as $number) {
            $this->createAttachment("file-$number.pdf");
        }
        $this->travel(-1)->minute();
        $oldest = $this->createAttachment('oldest.pdf');

        $url = "/api/tasks/{$this->task->id}/attachments";
        $this->actingAs($this->assignee);
        // Each page loads the task, project, attachment count and page of files.
        $this->expectsDatabaseQueryCount(8);
        $this->getJson($url)->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0.original_name', 'file-10.pdf')
            ->assertJsonPath('data.9.original_name', 'file-1.pdf')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 11);
        $this->getJson($url.'?page=2')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $oldest->id);
    }

    public function test_user_with_permission_can_upload_attachment(): void
    {
        $file = UploadedFile::fake()->create('document.pdf', 1024, 'application/pdf');

        $response = $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/attachments", [
                'file' => $file,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.can_delete', true)
            ->assertJsonStructure([
                'data' => ['id', 'task_id', 'original_name', 'size', 'created_at'],
            ]);

        $attachment = $this->task->attachments()->first();
        $this->assertNotNull($attachment);
        $this->assertEquals('document.pdf', $attachment->original_name);
        Storage::disk(config('filesystems.default'))->assertExists($attachment->path);
    }

    public function test_exactly_five_megabytes_can_be_uploaded_listed_and_downloaded(): void
    {
        $bytes = 5 * 1024 * 1024;
        $content = str_pad("%PDF-1.4\n", $bytes - 6)."%%EOF\n";
        $file = UploadedFile::fake()->createWithContent('report.pdf', $content);
        $url = "/api/tasks/{$this->task->id}/attachments";

        $id = $this->actingAs($this->assignee)->postJson($url, ['file' => $file])
            ->assertCreated()
            ->assertJsonPath('data.size', $bytes)
            ->assertJsonPath('data.can_delete', true)
            ->json('data.id');

        $this->actingAs($this->owner)->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.size', $bytes);
        $this->get("/api/attachments/$id/download")
            ->assertOk()->assertDownload('report.pdf')->assertStreamedContent($content);
    }

    public function test_one_byte_over_five_megabytes_is_rejected_without_saving_a_file(): void
    {
        $content = str_pad("%PDF-1.4\n", 5 * 1024 * 1024 + 1);
        $file = UploadedFile::fake()->createWithContent('large.pdf', $content);
        $this->actingAs($this->assignee)
            ->postJson("/api/tasks/{$this->task->id}/attachments", ['file' => $file])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');

        $this->assertDatabaseCount('attachments', 0);
        $this->assertSame([], Storage::disk('local')->allFiles());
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
        $url = "/api/tasks/{$this->task->id}/attachments";
        $this->actingAs($this->assignee)->getJson($url)->assertForbidden();
        $this->actingAs($this->otherMember)->getJson($url)->assertOk()
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.can_delete', false);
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

    private function createAttachment(string $name = 'notes.pdf', ?User $uploader = null): Attachment
    {
        $path = "tasks/{$this->task->id}/$name";
        Storage::disk()->put($path, 'private notes');

        return $this->task->attachments()->create([
            'uploaded_by' => ($uploader ?? $this->owner)->id,
            'path' => $path,
            'original_name' => $name,
            'size' => strlen('private notes'),
        ]);
    }
}
