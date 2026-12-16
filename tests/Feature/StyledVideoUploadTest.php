<?php

namespace Tests\Feature;

use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Enums\TargetStatus;
use App\Jobs\PublishPostTarget;
use App\Models\Post;
use App\Models\PostTarget;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StyledVideoUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config(['services.styler.token' => 'secret-token']);
    }

    public function test_styled_video_becomes_a_post_awaiting_approval(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $srt = "1\n00:00:01,000 --> 00:00:03,000\nআমরা মিরপুরের মানুষ\n\n2\n00:00:03,500 --> 00:00:05,000\nকাজ করছি\n";

        $response = $this->withToken('secret-token')->post(route('api.styled-videos.store'), [
            'video' => UploadedFile::fake()->create('IMG_1_styled.mp4', 2048, 'video/mp4'),
            'srt' => UploadedFile::fake()->createWithContent('IMG_1.srt', $srt),
        ]);

        $response->assertCreated();
        $post = Post::sole();
        $this->assertSame(PostStatus::AwaitingApproval, $post->status);
        $this->assertTrue($post->user->is($user));
        $this->assertSame(Post::MEDIA_VIDEO, $post->media_type);
        $this->assertSame('আমরা মিরপুরের মানুষ কাজ করছি', $post->caption);
        $this->assertCount(0, $post->targets);
        Storage::disk('public')->assertExists($post->media_path);
        $response->assertJson(['review_url' => route('posts.edit', $post)]);
        Queue::assertNothingPushed();
    }

    public function test_styled_video_with_accounts_and_time_is_scheduled(): void
    {
        Queue::fake();
        $page = SocialAccount::factory()->create(['name' => 'Jamaat-e-Islami Mirpur West']);

        $response = $this->withToken('secret-token')->post(route('api.styled-videos.store'), [
            'video' => UploadedFile::fake()->create('a_styled.mp4', 2048, 'video/mp4'),
            'caption' => 'মূল ক্যাপশন',
            'accounts' => ['jamaat-e-islami mirpur west'],
            'scheduled_at' => now(config('app.display_timezone'))->addHours(3)->format('Y-m-d H:i'),
        ]);

        $response->assertCreated()->assertJson(['status' => PostStatus::Scheduled->value]);
        $post = Post::sole();
        $this->assertTrue($post->user->is($page->user));
        $this->assertSame(PostStatus::Scheduled, $post->status);
        $this->assertSame('মূল ক্যাপশন', $post->caption);
        $this->assertNotNull($post->scheduled_at);
        $this->assertSame([$page->id], $post->targets->pluck('social_account_id')->all());
        Queue::assertNothingPushed();
    }

    public function test_unknown_account_name_is_rejected(): void
    {
        SocialAccount::factory()->create(['name' => 'Some Page']);

        $this->withToken('secret-token')->post(route('api.styled-videos.store'), [
            'video' => UploadedFile::fake()->create('a.mp4', 10, 'video/mp4'),
            'accounts' => ['No Such Page'],
        ])->assertStatus(422);

        $this->assertSame(0, Post::count());
    }

    public function test_wrong_or_missing_token_is_rejected(): void
    {
        User::factory()->create();

        $this->withToken('wrong')->post(route('api.styled-videos.store'), [
            'video' => UploadedFile::fake()->create('a.mp4', 10, 'video/mp4'),
        ])->assertUnauthorized();

        config(['services.styler.token' => null]);

        $this->withToken('')->post(route('api.styled-videos.store'), [
            'video' => UploadedFile::fake()->create('a.mp4', 10, 'video/mp4'),
        ])->assertUnauthorized();

        $this->assertSame(0, Post::count());
    }

    public function test_approving_publishes_to_the_chosen_accounts(): void
    {
        Queue::fake();
        $page = SocialAccount::factory()->create();
        $post = Post::factory()->for($page->user)->create([
            'status' => PostStatus::AwaitingApproval,
            'media_type' => Post::MEDIA_VIDEO,
            'media_path' => 'media/video.mp4',
            'stagger_seconds' => 0,
        ]);

        $this->actingAs($page->user)->get(route('posts.edit', $post))->assertOk();

        $this->actingAs($page->user)->put(route('posts.update', $post), [
            'caption' => 'Approved caption',
            'accounts' => [$page->id],
            'when' => 'now',
        ])->assertSessionHasNoErrors();

        $post->refresh();
        $this->assertSame(PostStatus::Publishing, $post->status);
        $this->assertSame([$page->id], $post->targets->pluck('social_account_id')->all());
        Queue::assertPushed(PublishPostTarget::class, 1);
    }

    public function test_links_of_a_published_styled_video_are_returned_by_title(): void
    {
        $user = User::factory()->create();
        $post = Post::factory()->for($user)->create(['title' => 'deshERP overview']);
        $youtube = SocialAccount::factory()->for($user)->create(['platform' => Platform::YouTube, 'name' => 'deshERP']);
        $facebook = SocialAccount::factory()->for($user)->create(['platform' => Platform::Facebook, 'name' => 'desh ERP']);
        PostTarget::factory()->forPostAndAccount($post, $youtube)->create([
            'status' => TargetStatus::Published, 'platform_post_id' => 'abc123XYZ_-', 'permalink' => 'https://www.youtube.com/watch?v=abc123XYZ_-',
        ]);
        PostTarget::factory()->forPostAndAccount($post, $facebook)->create(['status' => TargetStatus::Pending]);

        $this->withToken('secret-token')->getJson(route('api.styled-videos.links', ['title' => 'deshERP overview']))
            ->assertOk()
            ->assertJsonPath('finished', false)
            ->assertJsonFragment(['platform' => 'youtube', 'status' => 'published', 'id' => 'abc123XYZ_-', 'link' => 'https://www.youtube.com/watch?v=abc123XYZ_-'])
            ->assertJsonFragment(['platform' => 'facebook', 'status' => 'pending', 'link' => null]);
    }

    public function test_links_need_the_styler_token(): void
    {
        $this->getJson(route('api.styled-videos.links', ['title' => 'x']))->assertUnauthorized();
        $this->withToken('secret-token')->getJson(route('api.styled-videos.links', ['title' => 'nothing']))->assertNotFound();
    }
}
