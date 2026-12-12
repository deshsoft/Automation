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
    private const GAP_BETWEEN_ACCOUNTS_SECONDS = 30 * 60;

    public function __construct(private PostDispatcher $dispatcher) {}

    /**
     * Several accounts are posted 30 minutes apart, each with its own caption when
     * "captions" names one for it (account name => caption), so the same video on
     * several pages does not look like copied content.
     *
     * @param  array{title?: ?string, caption?: ?string, accounts?: ?array<int, string>, captions?: ?array<string, string>, scheduled_at?: ?string}  $settings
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
            'options' => array_filter(['account_captions' => $this->accountCaptions($owner, (array) ($settings['captions'] ?? []))]),
            'stagger_seconds' => self::GAP_BETWEEN_ACCOUNTS_SECONDS,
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
     * Account id => caption, for the accounts the "captions" setting names.
     *
     * @param  array<string, mixed>  $captions
     * @return array<int, string>
     */
    private function accountCaptions(User $owner, array $captions): array
    {
        $byAccount = [];

        foreach ($captions as $name => $caption) {
            if (! is_string($name) || ! is_string($caption) || blank($caption)) {
                continue;
            }

            foreach ($this->matchingAccounts($owner, [$name]) as $account) {
                $byAccount[$account->id] = $caption;
            }
        }

        return $byAccount;
    }

    /**
     * The owner's active accounts whose name matches one of the given names. Names are
     * compared without case, spaces or punctuation, and a near spelling is accepted
     * ("Jamaat-e-Islami Mirpur West" finds "Jamat-E Islami Mirpur West"): for each
     * wanted name the closest accounts win when they are within a few letters of it.
     *
     * @param  array<int, string>  $names
     * @return Collection<int, SocialAccount>
     */
    private function matchingAccounts(User $owner, array $names): Collection
    {
        $wanted = collect($names)->map(fn (string $name) => $this->comparableName($name))->filter()->unique();

        if ($wanted->isEmpty()) {
            return new Collection;
        }

        $accounts = $owner->socialAccounts()->active()->get();
        $matched = new Collection;

        foreach ($wanted as $name) {
            $distances = $accounts->mapWithKeys(fn (SocialAccount $account) => [
                $account->id => levenshtein($name, $this->comparableName((string) $account->name)),
            ]);
            $closest = $distances->min();

            if ($closest === null || $closest > $this->allowedTypos($name)) {
                continue;
            }

            $matched = $matched->merge($accounts->filter(fn (SocialAccount $account) => $distances[$account->id] === $closest));
        }

        return $matched->unique('id')->values();
    }

    /**
     * Lower case letters and digits only, so spacing and punctuation never decide a match.
     */
    private function comparableName(string $name): string
    {
        return (string) preg_replace('/[^\\p{L}\\p{N}]+/u', '', mb_strtolower(trim($name)));
    }

    /**
     * About one wrong letter in five, at most three, and none for very short names.
     */
    private function allowedTypos(string $name): int
    {
        $length = mb_strlen($name);

        return $length < 5 ? 0 : min(3, intdiv($length, 5));
    }
}
