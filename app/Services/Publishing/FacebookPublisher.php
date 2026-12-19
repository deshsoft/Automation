<?php

namespace App\Services\Publishing;

use App\Enums\Platform;
use App\Enums\TargetStatus;
use App\Exceptions\PublishingException;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Services\LinkPreviewer;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Photos and videos are uploaded as files (not as links), so publishing works
 * even when the server is not reachable from the internet (e.g. localhost).
 *
 * In share mode, the main Page posts first and every other Page then shares
 * the main Page's post.
 */
class FacebookPublisher implements Publisher
{
    public function __construct(private LinkPreviewer $linkPreviewer) {}

    public function publish(PostTarget $target): PublishResult
    {
        if ($target->isShare()) {
            return $this->shareMainPost($target);
        }

        $post = $target->post;
        $account = $target->socialAccount;
        $caption = $target->caption(Platform::Facebook);
        $place = (string) $post->option('location_id');

        if (filled($post->option('link'))) {
            // "From a link" with Facebook set to share: share the link even when
            // a video was downloaded for the other platforms.
            $response = Http::asForm()->connectTimeout(10)->timeout(60)->post($this->url($account->platform_account_id.'/feed'), array_filter([
                'message' => $caption,
                'link' => $this->linkPreviewer->canonicalFacebookUrl((string) $post->option('link')),
                'place' => $place,
                'access_token' => $account->access_token,
            ], fn (string $value) => $value !== ''));
        } elseif ($post->isVideo()) {
            $response = $this->upload($post, $this->url($account->platform_account_id.'/videos', video: true), [
                'description' => $caption,
                'title' => (string) $post->title,
                'access_token' => $account->access_token,
            ]);
        } elseif (count($post->photoPaths()) > 1) {
            $response = $this->publishAlbum($post, $account, $caption, $place);
        } elseif ($post->isPhoto()) {
            $response = $this->upload($post, $this->url($account->platform_account_id.'/photos'), [
                'caption' => $caption,
                'place' => $place,
                'access_token' => $account->access_token,
            ]);
        } else {
            $response = Http::asForm()->connectTimeout(10)->timeout(60)->post($this->url($account->platform_account_id.'/feed'), array_filter([
                'message' => $caption,
                'place' => $place,
                'access_token' => $account->access_token,
            ], fn (string $value) => $value !== ''));
        }

        if (filled($post->option('link'))) {
            $this->explainRejectedLink($response);
        }

        PublishingException::throwUnlessSuccessful($response, 'Facebook');

        $postId = (string) ($response->json('post_id') ?? $response->json('id'));

        return PublishResult::published($postId, $this->permalink($postId, $account));
    }

    /**
     * Several photos in one post: upload each photo unpublished, then create
     * one feed post that attaches all of them.
     */
    private function publishAlbum(Post $post, SocialAccount $account, string $caption, string $place): Response
    {
        $attached = [];

        foreach ($post->photoPaths() as $index => $path) {
            $absolutePath = Storage::disk('public')->path($path);

            if (! is_file($absolutePath)) {
                throw new PublishingException('Photo '.($index + 1).' is missing on the server.');
            }

            $photo = Http::connectTimeout(10)->timeout(120)
                ->attach('source', fopen($absolutePath, 'rb'), basename($absolutePath))
                ->post($this->url($account->platform_account_id.'/photos'), [
                    'published' => 'false',
                    'access_token' => $account->access_token,
                ]);

            PublishingException::throwUnlessSuccessful($photo, 'Facebook photo '.($index + 1));
            $attached['attached_media['.$index.']'] = (string) json_encode(['media_fbid' => (string) $photo->json('id')]);
        }

        return Http::asForm()->connectTimeout(10)->timeout(60)->post($this->url($account->platform_account_id.'/feed'), array_filter([
            'message' => $caption,
            'place' => $place,
            ...$attached,
            'access_token' => $account->access_token,
        ], fn (string $value) => $value !== ''));
    }

    /**
     * Wait for the main Page's post, then share its link on this Page.
     */
    private function shareMainPost(PostTarget $target): PublishResult
    {
        $mainTarget = $target->post->targets()
            ->with('socialAccount')
            ->where('social_account_id', $target->post->share_from_account_id)
            ->first();

        if ($mainTarget === null) {
            throw new PublishingException('The main Page for sharing is not part of this post.');
        }

        if ($mainTarget->status === TargetStatus::Failed) {
            throw new PublishingException('Nothing to share: posting on the main Page ('.$mainTarget->socialAccount->name.') failed.');
        }

        if ($mainTarget->status !== TargetStatus::Published) {
            return PublishResult::pending(30);
        }

        $link = $mainTarget->permalink ?: 'https://www.facebook.com/'.$mainTarget->platform_post_id;
        $account = $target->socialAccount;

        $response = Http::asForm()->connectTimeout(10)->timeout(60)->post($this->url($account->platform_account_id.'/feed'), array_filter([
            'link' => $link,
            'message' => (string) $target->post->option('share_message'),
            'access_token' => $account->access_token,
        ], fn (string $value) => $value !== ''));

        PublishingException::throwUnlessSuccessful($response, 'Facebook share');

        $postId = (string) $response->json('id');

        return PublishResult::published($postId, $this->permalink($postId, $account));
    }

    /**
     * Facebook answers "The url you supplied is invalid" when it cannot read the
     * shared link, most often a post from a personal profile (also one with
     * professional mode) or a post that is not public. Say what to do instead.
     *
     * @throws PublishingException
     */
    private function explainRejectedLink(Response $response): void
    {
        if ($response->successful() || ! str_contains(strtolower(PublishingException::extractMessage($response)), 'url you supplied is invalid')) {
            return;
        }

        throw new PublishingException('Facebook: The url you supplied is invalid. Facebook can only share public posts from Pages; '
            .'posts from personal profiles (even with professional mode) or non-public posts cannot be shared by the app. '
            .'Share it by hand on Facebook, or, for a video, create the post again with "Download the video and upload it".');
    }

    /**
     * Change the text of a post that is already on the Page.
     *
     * @throws PublishingException
     */
    public function updateLive(PostTarget $target): void
    {
        $post = $target->post;
        $account = $target->socialAccount;

        // Videos keep their text in "description"; other posts in "message".
        $field = $post->isVideo() && blank($post->option('link')) ? 'description' : 'message';

        $response = Http::asForm()->connectTimeout(10)->timeout(60)->post($this->url((string) $target->platform_post_id), [
            $field => $target->caption(Platform::Facebook),
            'access_token' => $account->access_token,
        ]);

        PublishingException::throwUnlessSuccessful($response, 'Facebook edit');
    }

    /**
     * Ask Facebook for the public link of a post. Falls back to a constructed link.
     */
    private function permalink(string $postId, SocialAccount $account): string
    {
        $fallback = 'https://www.facebook.com/'.$postId;

        try {
            $permalink = Http::connectTimeout(5)->timeout(15)
                ->get($this->url($postId), ['fields' => 'permalink_url', 'access_token' => $account->access_token])
                ->json('permalink_url');
        } catch (\Throwable) {
            return $fallback;
        }

        if (! is_string($permalink) || $permalink === '') {
            return $fallback;
        }

        return str_starts_with($permalink, '/') ? 'https://www.facebook.com'.$permalink : $permalink;
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function upload(Post $post, string $url, array $fields): Response
    {
        $path = $post->mediaLocalPath();

        if ($path === null || ! is_file($path)) {
            throw new PublishingException('The photo/video file is missing on the server.');
        }

        // Guzzle wraps the handle in a stream and closes it once the upload is done.
        $request = Http::connectTimeout(10)
            ->timeout($post->isVideo() ? 900 : 120)
            ->attach('source', fopen($path, 'rb'), basename($path));

        $thumbnail = $post->thumbnailLocalPath();

        if ($thumbnail !== null && is_file($thumbnail)) {
            $request->attach('thumb', fopen($thumbnail, 'rb'), basename($thumbnail));
        }

        return $request->post($url, array_filter($fields, fn (string $value) => $value !== ''));
    }

    private function url(string $path, bool $video = false): string
    {
        $host = $video ? 'https://graph-video.facebook.com/' : 'https://graph.facebook.com/';

        return $host.config('services.facebook.graph_version').'/'.$path;
    }
}
