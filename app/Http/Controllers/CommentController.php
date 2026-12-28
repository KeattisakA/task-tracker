<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreCommentRequest;
use App\Http\Resources\CommentResource;
use App\Models\Comment;
use App\Models\Task;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class CommentController extends Controller
{
    public function allComments(Request $request): AnonymousResourceCollection
    {
        $comments = Comment::whereHas('task', fn (Builder $tasks) => $tasks->visibleTo($request->user()))
            ->with('author:id,name')
            ->latest()->orderByDesc('id')
            ->paginate(10);

        return CommentResource::collection($comments);
    }

    public function index(Task $task): AnonymousResourceCollection
    {
        Gate::authorize('view', $task);

        $comments = $task->comments()
            ->with('author:id,name')
            ->latest()->orderByDesc('id')
            ->paginate(10);

        return CommentResource::collection($comments);
    }

    public function store(StoreCommentRequest $request, Task $task): JsonResponse
    {
        $comment = $task->comments()->create([
            'body' => $request->validated('body'),
            'user_id' => $request->user()->id,
        ]);
        $comment->setRelation('author', $request->user());

        return response()->json(new CommentResource($comment), 201);
    }

    public function destroy(Comment $comment): JsonResponse
    {
        Gate::authorize('delete', $comment);
        $comment->delete();

        return response()->json([
            'message' => 'Comment deleted successfully',
        ], 200);
    }
}
