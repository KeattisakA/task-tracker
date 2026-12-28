<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Http\Resources\ProjectResource;
use App\Jobs\GenerateProjectReport;
use App\Models\Project;
use App\Models\ProjectReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProjectController extends Controller
{
    public function index(Request $request)
    {
        $project = Project::with('owner')
            ->withCount([
                'tasks' => fn ($tasks) => $tasks->visibleTo($request->user()),
                'tasks as done_tasks_count' => fn ($tasks) => $tasks->visibleTo($request->user())->where('status', 'done'),
            ])
            ->when(
                $request->user()->role !== 'admin',
                fn ($q) => $q->where(function ($sub) use ($request) {
                    $sub->where('owner_id', $request->user()->id)
                        ->orWhereHas('tasks', fn ($t) => $t->where('assignee_id', $request->user()->id));
                }),
            )
            ->when($request->search, fn ($q, $search) => $q->where('name', 'like', "%{$search}%"))
            ->paginate(20);

        return ProjectResource::collection($project);
    }

    public function store(StoreProjectRequest $request)
    {
        $project = Project::create([
            ...$request->validated(),
            'owner_id' => $request->user()->id,
        ]);
        $project->load(['owner']);

        return response()->json($project, 201);
    }

    public function show(Project $project)
    {
        Gate::authorize('view', $project);
        $project->load('owner');

        return new ProjectResource($project);
    }

    public function update(UpdateProjectRequest $request, Project $project)
    {
        Gate::authorize('update', $project);
        $project->update($request->validated());
        $project->load(['owner']);

        return response()->json($project);
    }

    public function destroy(Project $project)
    {
        Gate::authorize('delete', $project);
        $project->delete();

        return response()->json(['message' => 'Project deleted successfully']);
    }

    public function generateReport(Request $request, Project $project): JsonResponse
    {
        Gate::authorize('view', $project);

        $report = ProjectReport::create([
            'project_id' => $project->id,
            'user_id' => $request->user()->id,
        ]);

        try {
            GenerateProjectReport::dispatch($project, $report->id);
        } catch (Throwable $exception) {
            $report->update(['status' => 'failed']);
            throw $exception;
        }

        return response()->json([
            'message' => 'Project report generation has been queued.',
            'report_id' => $report->id,
            'download_url' => route('projects.reports.download', [$project, $report]),
        ], 202);
    }

    public function downloadReport(Request $request, Project $project, string $report): JsonResponse|StreamedResponse
    {
        Gate::authorize('view', $project);

        $record = ProjectReport::where('project_id', $project->id)
            ->where('user_id', $request->user()->id)
            ->findOrFail($report);

        abort_if($record->full_project && ! ProjectReport::coversWholeProject($project, $request->user()), 403);

        if ($record->status === 'queued') {
            return response()->json(['status' => 'queued'], 202, [
                'Retry-After' => '2',
                'Cache-Control' => 'private, no-store',
            ]);
        }

        if ($record->status === 'failed') {
            return response()->json(['status' => 'failed', 'message' => 'Request a new report.'], 409);
        }

        $disk = Storage::disk('local');
        abort_unless($disk->exists($record->path()), 404);

        return $disk->download($record->path(), "project-{$project->id}-{$record->id}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
