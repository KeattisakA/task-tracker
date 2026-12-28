<?php

namespace App\Jobs;

use App\Models\Project;
use App\Models\ProjectReport;
use App\Models\User;
use App\Services\ProjectReportCsv;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class GenerateProjectReport implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public Project $project, public string $reportId) {}

    public function handle(ProjectReportCsv $csv): void
    {
        $report = ProjectReport::where('project_id', $this->project->id)->find($this->reportId);
        if (! $report || $report->status !== 'queued') {
            return;
        }

        $viewer = User::find($report->user_id);
        if (! $viewer || ! $viewer->can('view', $this->project)) {
            $report->update(['status' => 'failed']);

            return;
        }

        $context = ['project_id' => $this->project->id, 'report_id' => $report->id];
        Log::channel('job')->info('Report generation started', $context);

        try {
            $contents = $csv->render($this->project, $viewer);
            if (! Storage::disk('local')->put($report->path(), $contents)) {
                throw new RuntimeException('Cannot save the project report.');
            }

            $report->update([
                'status' => 'ready',
                'full_project' => ProjectReport::coversWholeProject($this->project, $viewer),
            ]);
            Log::channel('job')->info('Report generated', $context);
        } catch (Throwable $exception) {
            Log::channel('job')->error('Report failed', $context + ['error' => $exception->getMessage()]);

            throw $exception;
        }
    }

    public function failed(Throwable $exception): void
    {
        ProjectReport::whereKey($this->reportId)->where('status', 'queued')->update(['status' => 'failed']);
        Log::channel('job')->error('Report job failed permanently', [
            'project_id' => $this->project->id,
            'report_id' => $this->reportId,
            'error' => $exception->getMessage(),
        ]);
    }
}
