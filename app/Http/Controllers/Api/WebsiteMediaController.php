<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Website;
use App\Models\WebsiteMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Throwable;

class WebsiteMediaController extends Controller
{
    public function index(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('view', $website);

        return response()->json([
            'media' => $website->media()
                ->latest()
                ->get()
                ->map(fn (WebsiteMedia $media): array => $this->toResource($media)),
            'can_manage' => Gate::allows('manageMedia', $website),
        ]);
    }

    public function store(Request $request, Website $website): JsonResponse
    {
        Gate::authorize('manageMedia', $website);

        $attributes = $request->validate([
            'file' => ['required', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:10240'],
        ]);

        $file = $attributes['file'];
        $path = $file->storePublicly("websites/{$website->id}/media", 'public');
        if (! is_string($path) || $path === '') {
            return response()->json(['message' => 'The image could not be stored.'], 500);
        }

        $originalName = mb_substr(basename($file->getClientOriginalName()), 0, 255);
        try {
            $media = $website->media()->create([
                'uploaded_by_id' => $request->user()->id,
                'path' => $path,
                'original_name' => $originalName,
                'title' => mb_substr(pathinfo($originalName, PATHINFO_FILENAME), 0, 255),
                'alt_text' => '',
                'mime_type' => $file->getMimeType() ?: 'application/octet-stream',
                'size' => $file->getSize(),
            ]);
        } catch (Throwable $error) {
            Storage::disk('public')->delete($path);
            throw $error;
        }

        return response()->json(['media' => $this->toResource($media)], 201);
    }

    public function update(Request $request, Website $website, WebsiteMedia $media): JsonResponse
    {
        Gate::authorize('manageMedia', $website);
        abort_unless($media->website_id === $website->id, 404);

        $attributes = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'alt_text' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);
        $description = trim($attributes['description'] ?? '');

        $media->update([
            'title' => trim($attributes['title']),
            'alt_text' => trim($attributes['alt_text'] ?? ''),
            'description' => $description !== '' ? $description : null,
        ]);

        return response()->json(['media' => $this->toResource($media->refresh())]);
    }

    public function destroy(Request $request, Website $website, WebsiteMedia $media): JsonResponse
    {
        Gate::authorize('manageMedia', $website);
        abort_unless($media->website_id === $website->id, 404);

        if (! Storage::disk('public')->delete($media->path)) {
            return response()->json(['message' => 'The image could not be removed from storage.'], 500);
        }

        $media->delete();

        return response()->json(['message' => 'Image deleted successfully.']);
    }

    private function toResource(WebsiteMedia $media): array
    {
        return [
            'id' => (string) $media->id,
            'website_id' => (string) $media->website_id,
            'original_name' => $media->original_name,
            'title' => $media->title ?: pathinfo($media->original_name, PATHINFO_FILENAME),
            'alt_text' => $media->alt_text ?? '',
            'description' => $media->description ?? '',
            'mime_type' => $media->mime_type,
            'size' => (int) $media->size,
            'url' => Storage::disk('public')->url($media->path),
            'created_at' => $media->created_at?->toISOString(),
        ];
    }
}
