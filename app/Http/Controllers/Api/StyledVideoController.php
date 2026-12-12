<?php

namespace App\Http\Controllers\Api;

use App\Enums\PostStatus;
use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Receives a finished video from the video styler and turns it into a post
 * that waits for approval: the user picks the accounts on the edit page and
 * publishes from there.
 */
class StyledVideoController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $token = (string) config('services.styler.token');

        if ($token === '' || ! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Invalid token.'], 401);
        }

        $validated = $request->validate([
            'video' => ['required', 'file', 'mimetypes:video/mp4,video/quicktime', 'max:'.((int) config('filesystems.max_upload_mb', 1024) * 1024)],
            'srt' => ['nullable', 'file', 'max:2048'],
            'title' => ['nullable', 'string', 'max:255'],
        ]);

        $owner = User::query()->oldest('id')->first();

        if ($owner === null) {
            return response()->json(['message' => 'No user exists yet.'], 409);
        }

        /** @var UploadedFile $video */
        $video = $validated['video'];
        $subtitles = isset($validated['srt']) ? $this->subtitleText($validated['srt']) : '';

        $post = $owner->posts()->create([
            'title' => $validated['title'] ?? Str::limit($subtitles, 90, ''),
            'caption' => $subtitles,
            'media_path' => $video->store('media', 'public'),
            'media_type' => Post::MEDIA_VIDEO,
            'media_mime' => $video->getMimeType(),
            'options' => [],
            'stagger_seconds' => 60,
            'status' => PostStatus::AwaitingApproval,
        ]);

        return response()->json([
            'id' => $post->id,
            'review_url' => route('posts.edit', $post),
        ], 201);
    }

    /**
     * The spoken text of an SRT file, as one paragraph (a first draft of the caption).
     */
    private function subtitleText(UploadedFile $file): string
    {
        $lines = preg_split('/\R/u', (string) file_get_contents($file->getRealPath())) ?: [];

        $text = collect($lines)
            ->map(fn (string $line) => trim($line))
            ->reject(fn (string $line) => $line === '' || ctype_digit($line) || str_contains($line, '-->'))
            ->implode(' ');

        return Str::limit($text, 2000, '');
    }
}
