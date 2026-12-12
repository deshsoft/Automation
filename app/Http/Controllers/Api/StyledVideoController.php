<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Publishing\StyledVideoPoster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Receives a finished video from the video styler over HTTP and turns it into a post
 * (see StyledVideoPoster). The styler can also drop videos over FTP: styled:import.
 */
class StyledVideoController extends Controller
{
    public function store(Request $request, StyledVideoPoster $poster): JsonResponse
    {
        $token = (string) config('services.styler.token');

        if ($token === '' || ! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Invalid token.'], 401);
        }

        $validated = $request->validate([
            'video' => ['required', 'file', 'mimetypes:video/mp4,video/quicktime', 'max:'.((int) config('filesystems.max_upload_mb', 1024) * 1024)],
            'srt' => ['nullable', 'file', 'max:2048'],
            'title' => ['nullable', 'string', 'max:255'],
            'caption' => ['nullable', 'string', 'max:5000'],
            'accounts' => ['nullable', 'array'],
            'accounts.*' => ['string', 'max:255'],
            'scheduled_at' => ['nullable', 'date'],
        ]);

        $owner = User::query()->oldest('id')->first();

        if ($owner === null) {
            return response()->json(['message' => 'No user exists yet.'], 409);
        }

        /** @var UploadedFile $video */
        $video = $validated['video'];
        $subtitles = isset($validated['srt']) ? $poster->subtitleText((string) file_get_contents($validated['srt']->getRealPath())) : '';

        try {
            $poster->validateAccounts($owner, $validated['accounts'] ?? []);
        } catch (InvalidArgumentException $error) {
            return response()->json(['message' => $error->getMessage()], 422);
        }

        $post = $poster->create($owner, $video->store('media', 'public'), $video->getMimeType(), $validated, $subtitles);

        return response()->json([
            'id' => $post->id,
            'status' => $post->status->value,
            'scheduled_at' => $post->scheduled_at?->toIso8601String(),
            'review_url' => route('posts.edit', $post),
        ], 201);
    }
}
