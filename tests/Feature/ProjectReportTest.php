<?php

namespace Tests\Feature;

use App\Jobs\GenerateProjectReport;
use App\Models\Project;
use App\Models\ProjectReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class ProjectReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(now()->setDate(2026, 12, 28)->setTime(9, 30));
    }

    public function test_owner_downloads_a_csv_with_only_this_projects_counts_and_overdue_open_tasks(): void
    {
        $owner = User::factory()->create();
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'เว็บ, "รุ่น 2"']);
        $project->tasks()->createMany([
            ['title' => 'Late', 'status' => 'todo', 'due_date' => '2026-12-27'],
            ['title' => 'Today', 'status' => 'doing', 'due_date' => '2026-12-28'],
            ['title' => 'Finished', 'status' => 'done', 'due_date' => '2026-12-20'],
            ['title' => 'Unscheduled', 'status' => 'todo'],
        ]);
        $another = Project::create(['owner_id' => $owner->id, 'name' => 'Other']);
        $another->tasks()->create(['title' => 'Excluded', 'status' => 'done']);

        $url = $this->requestReport($owner, $project);
        $this->assertSame([
            (string) $project->id, 'เว็บ, "รุ่น 2"', '2026-12-28T09:30:00+07:00', 'project',
            '4', '2', '1', '1', '1', '25',
        ], $this->downloadRow($url));
        $this->getJson(str_replace("/projects/{$project->id}/", "/projects/{$another->id}/", $url))->assertNotFound();
    }

    public function test_empty_project_reports_zero_progress_and_neutralizes_spreadsheet_formulas(): void
    {
        $owner = User::factory()->create();
        $project = Project::create(['owner_id' => $owner->id, 'name' => '  =1+2']);
        $row = $this->downloadRow($this->requestReport($owner, $project));

        $this->assertSame("'  =1+2", $row[1]);
        $this->assertSame(['0', '0', '0', '0', '0', '0'], array_slice($row, 4));
    }

    public function test_member_and_admin_receive_separate_snapshots_and_cannot_share_urls(): void
    {
        $member = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $project = Project::create(['owner_id' => User::factory()->create()->id, 'name' => 'Release']);
        $project->tasks()->createMany([
            ['title' => 'Assigned', 'assignee_id' => $member->id, 'status' => 'done'],
            ['title' => 'Other', 'status' => 'doing', 'due_date' => '2026-12-27'],
        ]);

        $adminUrl = $this->requestReport($admin, $project);
        $memberUrl = $this->requestReport($member, $project);
        $this->getJson($adminUrl)->assertNotFound();
        $this->assertSame(['assigned', '1', '0', '0', '1', '0', '100'], array_slice($this->downloadRow($memberUrl), 3));
        $this->actingAs($admin);
        $this->assertSame(['project', '2', '0', '1', '1', '1', '50'], array_slice($this->downloadRow($adminUrl), 3));
        $this->actingAs(User::factory()->create())->getJson($adminUrl)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->getJson($memberUrl)->assertUnauthorized();
    }

    public function test_full_report_is_blocked_after_owner_becomes_an_assignee(): void
    {
        $owner = User::factory()->create();
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'Transfer']);
        $project->tasks()->create(['title' => 'Still visible', 'assignee_id' => $owner->id]);
        $url = $this->requestReport($owner, $project);
        $project->update(['owner_id' => User::factory()->create()->id]);

        $this->getJson($url)->assertForbidden();
        $project->tasks()->update(['assignee_id' => null]);
        $this->getJson($url)->assertForbidden();
    }

    public function test_pending_job_cannot_generate_a_report_after_access_is_revoked(): void
    {
        Queue::fake();
        $member = User::factory()->create();
        $project = Project::create(['owner_id' => User::factory()->create()->id, 'name' => 'Limited']);
        $task = $project->tasks()->create(['title' => 'Assigned', 'assignee_id' => $member->id]);
        $url = $this->requestReport($member, $project);
        $this->getJson($url)->assertAccepted()->assertJsonPath('status', 'queued');
        $task->update(['assignee_id' => null]);

        $job = Queue::pushed(GenerateProjectReport::class)->sole();
        app()->call([$job, 'handle']);
        $this->assertDatabaseHas('project_reports', ['user_id' => $member->id, 'status' => 'failed']);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->getJson($url)->assertForbidden();
    }

    public function test_permanent_failure_is_reported_without_exposing_internal_errors(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'Failed']);
        $url = $this->requestReport($owner, $project);
        Queue::pushed(GenerateProjectReport::class)->sole()->failed(new RuntimeException('internal path'));

        $this->getJson($url)->assertConflict()->assertJsonPath('status', 'failed')->assertDontSee('internal path');
    }

    public function test_regenerating_preserves_the_previous_file_and_a_missing_file_returns_404(): void
    {
        $owner = User::factory()->create();
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'History']);
        $first = $this->requestReport($owner, $project);
        $project->tasks()->create(['title' => 'New', 'status' => 'todo']);
        $second = $this->requestReport($owner, $project);

        $this->assertNotSame($first, $second);
        $this->assertSame('0', $this->downloadRow($first)[4]);
        $this->assertSame('1', $this->downloadRow($second)[4]);
        Storage::disk('local')->delete(Storage::disk('local')->allFiles());
        $this->getJson($second)->assertNotFound();
    }

    public function test_database_worker_turns_a_pending_request_into_a_downloadable_csv(): void
    {
        config(['queue.default' => 'database']);
        $owner = User::factory()->create();
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'Async']);
        $url = $this->requestReport($owner, $project);
        $this->getJson($url)->assertAccepted()->assertHeader('Retry-After', '2');
        $this->assertDatabaseCount('jobs', 1);
        $project->tasks()->create(['title' => 'Added before worker ran', 'status' => 'done']);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])
            ->assertExitCode(0);

        $this->assertDatabaseEmpty('jobs');
        $this->assertDatabaseEmpty('failed_jobs');
        $this->assertSame(['1', '0', '0', '1', '0', '100'], array_slice($this->downloadRow($url), 4));
    }

    public function test_pruning_removes_only_files_and_records_without_a_project_or_requester(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->create(['role' => 'admin']);
        $project = Project::create(['owner_id' => $owner->id, 'name' => 'Keep']);
        $other = Project::create(['owner_id' => $owner->id, 'name' => 'Remove']);
        $url = $this->requestReport($owner, $project);
        $this->requestReport($owner, $other);
        $this->requestReport($admin, $project);
        $this->assertCount(3, Storage::disk('local')->allFiles());
        $other->delete();
        $admin->delete();

        $this->artisan('model:prune', ['--model' => [ProjectReport::class]])->assertExitCode(0);

        $this->assertDatabaseCount('project_reports', 1);
        $this->assertCount(1, Storage::disk('local')->allFiles());
        $this->actingAs($owner);
        $this->assertSame('Keep', $this->downloadRow($url)[1]);
    }

    private function requestReport(User $user, Project $project): string
    {
        $response = $this->actingAs($user)->postJson("/api/projects/{$project->id}/report")
            ->assertAccepted()->assertJsonStructure(['report_id', 'download_url']);
        $this->assertDatabaseHas('project_reports', [
            'id' => $response->json('report_id'),
            'project_id' => $project->id,
            'user_id' => $user->id,
        ]);

        return $response->json('download_url');
    }

    private function downloadRow(string $url): array
    {
        $response = $this->get($url)->assertOk()->assertDownload()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $csv = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        [$header, $row] = explode("\r\n", substr($csv, 3));
        $this->assertSame('project_id,project_name,generated_at,scope,total,todo,doing,done,overdue,completion_percent', $header);

        return str_getcsv($row, ',', '"', '');
    }
}
