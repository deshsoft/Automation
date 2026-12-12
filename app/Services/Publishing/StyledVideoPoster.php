<?php

namespace App\Services\Publishing;

use App\Enums\PostStatus;
use App\Enums\TargetStatus;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Turns a finished video from the video styler into a post. With no accounts it
 * waits for approval (the user picks the accounts on the edit page); with
 * accounts it is scheduled for scheduled_at, or published now.
 */
class StyledVideoPoster
{
    public function __construct(private PostDispatcher $dispatcher) {}

    /**
     * @param  array{title?: ?string, caption?: ?string, accounts?: ?array<int, string>, scheduled_at?: ?string}  $settings
     *
     * @throws InvalidArgumentException when accounts are named but none of them exists
     */
    public function create(User $owner, string $mediaPath, ?string $mediaMime, array $settings, string $subtitles = ''): Post
    {
        $names = array_values(array_filter((array) ($settings['accounts'] ?? []), 'is_string'));
        $accounts = $this->matchingAccounts($owner, $names);

        if ($names !== [] && $accounts->isEmpty()) {
            throw new InvalidArgumentException('None of these accounts was found: '.implode(', ', $names));
        }

        $scheduledAt = filled($settings['scheduled_at'] ?? null)
            ? Carbon::parse($settings['scheduled_at'], config('app.display_timezone'))->utc()
            : null;

        $status = match (true) {
            $accounts->isEmpty() => PostStatus::AwaitingApproval,
            $scheduledAt?->isFuture() === true => PostStatus::Scheduled,
            default => PostStatus::Publishing,
        };

        $post = $owner->posts()->create([
            'title' => filled($settings['title'] ?? null) ? $settings['title'] : Str::limit($subtitles, 90, ''),
            'caption' => filled($settings['caption'] ?? null) ? $settings['caption'] : $subtitles,
            'media_path' => $mediaPath,
            'media_type' => Post::MEDIA_VIDEO,
            'media_mime' => $mediaMime,
            'options' => [],
            'stagger_seconds' => 60,
            'status' => $status,
            'scheduled_at' => $status === PostStatus::Scheduled ? $scheduledAt : null,
        ]);

        foreach ($accounts as $account) {
            $post->targets()->create(['social_account_id' => $account->id, 'status' => TargetStatus::Pending]);
        }

        if ($status === PostStatus::Publishing) {
            $this->dispatcher->dispatch($post);
        }

        return $post;
    }

    /**
     * Checks the named accounts before any file is stored.
     *
     * @param  array<int, string>  $names
     *
     * @throws InvalidArgumentException when accounts are named but none of them exists
     */
    public function validateAccounts(User $owner, array $names): void
    {
        $names = array_values(array_filter($names, 'is_string'));

        if ($names !== [] && $this->matchingAccounts($owner, $names)->isEmpty()) {
            throw new InvalidArgumentException('None of these accounts was found: '.implode(', ', $names));
        }
    }

    /**
     * The spoken text of an SRT file, as one paragraph (a first draft of the caption).
     */
    public function subtitleText(string $srt): string
    {
        $lines = preg_split('/\R/u', $srt) ?: [];

        $text = collect($lines)
            ->map(fn (string $line) => trim($line))
            ->reject(fn (string $line) => $line === '' || ctype_digit($line) || str_contains($line, '-->'))
            ->implode(' ');

        return Str::limit($text, 2000, '');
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
}
