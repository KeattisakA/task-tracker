<?php

namespace App\Http\Controllers;

use App\Http\Resources\AttachmentResource;
use App\Models\Attachment;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttachmentController extends Controller
{
    private const LINK_MINUTES = 15;

    public function index(Task $task): AnonymousResourceCollection
    {
        Gate::authorize('view', $task);

        $attachments = $task->attachments()
            ->latest()->orderByDesc('id')
            ->paginate(10);

        return AttachmentResource::collection($attachments);
    }

    public function store(Request $request, Task $task)
    {
        Gate::authorize('uploadAttachment', $task);

        $request->validate([
            'file' => ['required', 'file', 'max:5120', 'mimes:pdf,jpg,png,docx'],
        ]);

        $file = $request->file('file');
        $disk = config('filesystems.default');
        $path = $file->store("tasks/{$task->id}", $disk);

        $attachment = $task->attachments()->create([
            'uploaded_by' => $request->user()->id,
            'path' => $path,
            'original_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
        ]);

        return (new AttachmentResource($attachment))
            ->response()
            ->setStatusCode(201);
    }

    public function download(Request $request, Attachment $attachment): StreamedResponse|JsonResponse|RedirectResponse
    {
        Gate::authorize('view', $attachment->task);

        if (config('filesystems.default') !== 's3') {
            return $this->streamFile($attachment);
        }

        if ($request->boolean('redirect')) {
            return redirect()->away($this->makeSignedUrl($attachment))
                ->header('Cache-Control', 'private, no-store');
        }

        return $this->linkResponse($attachment);
    }

    public function signedUrl(Attachment $attachment): JsonResponse
    {
        Gate::authorize('view', $attachment->task);

        return $this->linkResponse($attachment);
    }

    public function signedDownload(string $attachment): StreamedResponse
    {
        // Resolve the attachment only after the signed middleware validates the URL.
        return $this->streamFile(Attachment::findOrFail($attachment));
    }

    public function destroy(Attachment $attachment)
    {
        Gate::authorize('deleteAttachment', [$attachment->task, $attachment]);
        Storage::disk(config('filesystems.default'))->delete($attachment->path);
        $attachment->delete();

        return response()->json([
            'message' => 'Attachment deleted successfully',
        ], 200);
    }

    private function streamFile(Attachment $attachment): StreamedResponse
    {
        return Storage::disk()->download($attachment->path, $attachment->original_name, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function linkResponse(Attachment $attachment): JsonResponse
    {
        return response()->json([
            'download_url' => $this->makeSignedUrl($attachment),
            'expires_in' => self::LINK_MINUTES.' minutes',
        ])->header('Cache-Control', 'private, no-store');
    }

    private function makeSignedUrl(Attachment $attachment): string
    {
        $expiresAt = now()->addMinutes(self::LINK_MINUTES);

        if (config('filesystems.default') !== 's3') {
            return URL::temporarySignedRoute(
                'attachments.signed-download',
                $expiresAt,
                ['attachment' => $attachment->getKey()]
            );
        }

        return Storage::disk('s3')->temporaryUrl(
            $attachment->path,
            $expiresAt,
            [
                'ResponseCacheControl' => 'private, no-store',
                'ResponseContentDisposition' => 'attachment; filename="'.$attachment->original_name.'"',
            ]
        );
    }
}
