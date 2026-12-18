<?php

namespace App\Http\Controllers;

use App\Http\Requests\AssignTaskRequest;
use App\Http\Requests\StoreTaskRequest;
use App\Http\Requests\UpdateTaskRequest;
use App\Http\Requests\UpdateTaskStatusRequest;
use App\Http\Resources\TaskResource;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TaskController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string'],
            'status' => ['nullable', 'in:todo,doing,done'],
            'project_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = $filters['search'] ?? null;
        $status = $filters['status'] ?? null;
        $projectId = $filters['project_id'] ?? null;

        $tasks = Task::with(['project.owner', 'comments', 'assignee'])
            ->when(
                $request->user()->role !== 'admin',
                fn ($q) => $q->where(function ($sub) use ($request) {
                    $sub->where('assignee_id', $request->user()->id)
                        ->orWhereHas('project', fn ($p) => $p->where('owner_id', $request->user()->id));
                }),
            )
            ->when($search !== null, fn ($q) => $q->where('title', 'like', "%{$search}%"))
            ->when($status !== null, fn ($q) => $q->where('status', $status))
            ->when($projectId !== null, fn ($q) => $q->where('project_id', $projectId))
            ->orderBy('id')
            ->paginate(20)
            ->withQueryString();

        return TaskResource::collection($tasks);
    }

    public function store(StoreTaskRequest $request, TaskService $service)
    {
        $project = Project::findOrFail($request->validated('project_id'));
        Gate::authorize('update', $project);

        $task = Task::create($request->validated());
        $task->load(['project.owner', 'assignee']);

        if ($task->assignee_id !== null) {
            $service->notifyAssignment($task);
        }

        return response()->json($task, 201);
    }

    public function show(Task $task)
    {
        Gate::authorize('view', $task);
        $task->load(['project.owner', 'comments', 'assignee']);

        return new TaskResource($task);
    }

    public function update(UpdateTaskRequest $request, Task $task)
    {
        Gate::authorize('update', $task);

        if ($request->filled('project_id') && (int) $request->validated('project_id') !== (int) $task->project_id) {
            $targetProject = Project::findOrFail($request->validated('project_id'));
            Gate::authorize('update', $targetProject);
        }

        $task->update($request->validated());
        $task->load(['project.owner', 'assignee']);

        return response()->json($task);
    }

    public function destroy(Task $task)
    {
        Gate::authorize('delete', $task);
        $task->delete();

        return response()->json(['message' => 'Task deleted successfully']);
    }

    public function assign(
        AssignTaskRequest $request,
        Task $task,
        TaskService $service,
    ) {
        Gate::authorize('assign', $task);
        $to = User::findOrFail($request->assignee_id);

        $assigned = $service->assign($task, $to);
        $assigned->load(['project.owner', 'assignee']);

        return (new TaskResource($assigned))
            ->additional(['message' => 'Task assigned successfully']);
    }

    public function updateStatus(UpdateTaskStatusRequest $request, Task $task)
    {
        Gate::authorize('updateStatus', $task);
        $task->update(['status' => $request->validated('status')]);
        $task->load(['project.owner', 'assignee']);

        return (new TaskResource($task))
            ->additional(['message' => 'Task status updated successfully']);
    }
}
