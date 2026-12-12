<?php

namespace App\Http\Controllers\Api;

use App\Enums\PostStatus;
use App\Enums\TargetStatus;
use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Publishing\PostDispatcher;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * Receives a finished video from the video styler and turns it into a post.
 * With no accounts it waits for approval (the user picks the accounts on the
 * edit page); with accounts it is scheduled for scheduled_at, or published now.
 */
class StyledVideoController extends Controller
{
    public function store(Request $request, PostDispatcher $dispatcher): JsonResponse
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
        $subtitles = isset($validated['srt']) ? $this->subtitleText($validated['srt']) : '';

        $accounts = $this->matchingAccounts($owner, $validated['accounts'] ?? []);

        if (filled($validated['accounts'] ?? []) && $accounts->isEmpty()) {
            return response()->json(['message' => 'None of these accounts was found: '.implode(', ', $validated['accounts'])], 422);
        }

        $scheduledAt = filled($validated['scheduled_at'] ?? null)
            ? Carbon::parse($validated['scheduled_at'], config('app.display_timezone'))->utc()
            : null;

        $status = match (true) {
            $accounts->isEmpty() => PostStatus::AwaitingApproval,
            $scheduledAt?->isFuture() === true => PostStatus::Scheduled,
            default => PostStatus::Publishing,
        };

        $post = $owner->posts()->create([
            'title' => $validated['title'] ?? Str::limit($subtitles, 90, ''),
            'caption' => filled($validated['caption'] ?? null) ? $validated['caption'] : $subtitles,
            'media_path' => $video->store('media', 'public'),
            'media_type' => Post::MEDIA_VIDEO,
            'media_mime' => $video->getMimeType(),
            'options' => [],
            'stagger_seconds' => 60,
            'status' => $status,
            'scheduled_at' => $status === PostStatus::Scheduled ? $scheduledAt : null,
        ]);

        foreach ($accounts as $account) {
            $post->targets()->create(['social_account_id' => $account->id, 'status' => TargetStatus::Pending]);
        }

        if ($status === PostStatus::Publishing) {
            $dispatcher->dispatch($post);
        }

        return response()->json([
            'id' => $post->id,
            'status' => $status->value,
            'scheduled_at' => $post->scheduled_at?->toIso8601String(),
            'review_url' => route('posts.edit', $post),
        ], 201);
    }

    /**
     * The owner's active accounts whose name matches one of the given names (case-insensitive).
     *
     * @param  array<int, string>  $names
     * @return Collection<int, SocialAccount>
     */
    private function matchingAccounts(User $owner, array $names): Collection
    {
        $wanted = collect($names)->map(fn (string $name) => mb_strtolower(trim($name)))->filter();

        if ($wanted->isEmpty()) {
            return new Collection;
        }

        return $owner->socialAccounts()->active()->get()
            ->filter(fn (SocialAccount $account) => $wanted->contains(mb_strtolower(trim((string) $account->name))))
            ->values();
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
