<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\TaskController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Reject malformed IDs before implicit model binding reaches the database.
Route::patterns([
    'task' => '[0-9]+',
    'project' => '[0-9]+',
    'comment' => '[0-9]+',
    'attachment' => '[0-9]+',
]);

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/register', [AuthController::class, 'register']);
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
Route::get('/public/attachments/{attachment}/download', [AttachmentController::class, 'signedDownload'])
    ->middleware('signed')
    ->name('attachments.signed-download');

Route::middleware('auth:sanctum')->group(function () {

    Route::get('/tasks/done-count', [TaskController::class, 'doneCount']);
    Route::apiResource('tasks', TaskController::class);
    Route::apiResource('projects', ProjectController::class);

    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/users', [AuthController::class, 'users']);
    Route::match(['get', 'post'], '/me', [AuthController::class, 'me']);
    Route::patch('/me', [AuthController::class, 'updateProfile']);
    Route::get('/comments', [CommentController::class, 'allComments']);

    Route::get('/tasks/{task}/comments', [CommentController::class, 'index']);
    Route::post('/tasks/{task}/comments', [CommentController::class, 'store']);
    Route::delete('/comments/{comment}', [CommentController::class, 'destroy']);

    Route::post('/tasks/{task}/assign', [TaskController::class, 'assign']);
    Route::patch('/tasks/{task}/status', [TaskController::class, 'updateStatus']);

    Route::post('/projects/{project}/report', [ProjectController::class, 'generateReport']);
    Route::get('/projects/{project}/reports/{report}/download', [ProjectController::class, 'downloadReport'])
        ->whereUuid('report')
        ->name('projects.reports.download');

    Route::get('/tasks/{task}/attachments', [AttachmentController::class, 'index']);
    Route::post('/tasks/{task}/attachments', [AttachmentController::class, 'store']);
    Route::get('/attachments/{attachment}/download', [AttachmentController::class, 'download']);
    Route::get('/attachments/{attachment}/signed-url', [AttachmentController::class, 'signedUrl']);
    Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy']);

}
);
