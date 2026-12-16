<?php

namespace App\Http\Controllers\Api;

use App\Enums\TargetStatus;
use App\Http\Controllers\Controller;
use App\Models\Post;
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

    /**
     * Where a styled video ended up: the newest post with this title and, per account,
     * its status and link (YouTube watch link, Facebook permalink). The styler asks this
     * after an upload and writes the answer next to the video, so the links can be used
     * (e.g. on a website) without anyone copying them by hand.
     */
    public function links(Request $request): JsonResponse
    {
        $token = (string) config('services.styler.token');

        if ($token === '' || ! hash_equals($token, (string) $request->bearerToken())) {
            return response()->json(['message' => 'Invalid token.'], 401);
        }

        $title = (string) $request->validate(['title' => ['required', 'string', 'max:255']])['title'];

        $post = Post::query()->where('title', $title)->latest('id')->with('targets.socialAccount')->first();

        if ($post === null) {
            return response()->json(['message' => 'No post with this title yet.'], 404);
        }

        $targets = $post->targets->map(fn ($target): array => [
            'account' => $target->socialAccount?->name,
            'platform' => $target->socialAccount?->platform?->value,
            'status' => $target->status->value,
            'id' => $target->platform_post_id,
            'link' => $target->permalink,
        ])->values();

        return response()->json([
            'post' => $post->id,
            'title' => $post->title,
            'finished' => $post->targets->every(fn ($target): bool => in_array($target->status, [TargetStatus::Published, TargetStatus::Failed, TargetStatus::Manual], true)),
            'targets' => $targets,
        ]);
    }
}
