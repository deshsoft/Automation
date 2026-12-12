<?php

namespace Tests\Feature;

use App\Enums\Platform;
use App\Enums\PostStatus;
use App\Models\Post;
use App\Models\SocialAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportStyledVideosTest extends TestCase
{
    use RefreshDatabase;

    private string $incoming;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Queue::fake();
        $this->incoming = storage_path('app/incoming');
        File::deleteDirectory($this->incoming);
        File::ensureDirectoryExists($this->incoming);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->incoming);

        parent::tearDown();
    }

    public function test_uploaded_video_with_settings_becomes_a_scheduled_post(): void
    {
        $page = SocialAccount::factory()->create(['name' => 'Jamaat-e-Islami Mirpur West']);
        File::put("{$this->incoming}/clip_styled.mp4", 'video');
        File::put("{$this->incoming}/clip_styled.post.json", json_encode([
            'ready' => true,
            'caption' => 'মূল ক্যাপশন',
            'accounts' => ['Jamaat-e-Islami Mirpur West'],
            'scheduled_at' => now(config('app.display_timezone'))->addHours(2)->format('Y-m-d H:i'),
        ]));

        $this->artisan('styled:import')->assertSuccessful();

        $post = Post::sole();
        $this->assertSame(PostStatus::Scheduled, $post->status);
        $this->assertSame('মূল ক্যাপশন', $post->caption);
        $this->assertSame([$page->id], $post->targets->pluck('social_account_id')->all());
        Storage::disk('public')->assertExists($post->media_path);
        $this->assertFileDoesNotExist("{$this->incoming}/clip_styled.mp4");
        $this->assertFileExists("{$this->incoming}/imported/clip_styled.post.json");
        Queue::assertNothingPushed();
    }

    public function test_video_without_settings_file_waits(): void
    {
        SocialAccount::factory()->create();
        File::put("{$this->incoming}/clip_styled.mp4", 'video');

        $this->artisan('styled:import')->assertSuccessful();

        $this->assertSame(0, Post::count());
        $this->assertFileExists("{$this->incoming}/clip_styled.mp4");
    }

    public function test_unknown_account_moves_the_files_to_failed(): void
    {
        SocialAccount::factory()->create(['name' => 'Some Page']);
        File::put("{$this->incoming}/clip_styled.mp4", 'video');
        File::put("{$this->incoming}/clip_styled.post.json", json_encode(['accounts' => ['No Such Page']]));

        $this->artisan('styled:import')->assertSuccessful();

        $this->assertSame(0, Post::count());
        $this->assertFileExists("{$this->incoming}/failed/clip_styled.mp4");
        $this->assertFileExists("{$this->incoming}/failed/clip_styled.error");
    }

    public function test_near_account_name_finds_the_page_and_its_namesakes(): void
    {
        $facebook = SocialAccount::factory()->create(['name' => 'Jamat-E Islami Mirpur West']);
        $youtube = SocialAccount::factory()->create(['name' => 'Jamat-E Islami Mirpur West', 'user_id' => $facebook->user_id]);
        SocialAccount::factory()->create(['name' => 'Jamat Uttor Tolarbug, Mirpur-1', 'user_id' => $facebook->user_id]);
        File::put("{$this->incoming}/clip_styled.mp4", 'video');
        File::put("{$this->incoming}/clip_styled.post.json", json_encode([
            'accounts' => ['Jamaat-e-Islami Mirpur West'],
            'scheduled_at' => now(config('app.display_timezone'))->addHours(2)->format('Y-m-d H:i'),
        ]));

        $this->artisan('styled:import')->assertSuccessful();

        $targets = Post::sole()->targets->pluck('social_account_id')->sort()->values()->all();
        $this->assertSame([$facebook->id, $youtube->id], $targets);
    }

    public function test_several_pages_are_posted_half_an_hour_apart_with_their_own_captions(): void
    {
        $west = SocialAccount::factory()->create(['name' => 'Jamat-E Islami Mirpur West']);
        $tolarbag = SocialAccount::factory()->create(['name' => 'Jamat Uttor Tolarbug, Mirpur-1', 'user_id' => $west->user_id]);
        File::put("{$this->incoming}/clip_styled.mp4", 'video');
        File::put("{$this->incoming}/clip_styled.post.json", json_encode([
            'caption' => 'মূল ক্যাপশন',
            'accounts' => ['Jamat-E Islami Mirpur West', 'Jamat Uttor Tolarbug, Mirpur-1'],
            'captions' => ['Jamat Uttor Tolarbug, Mirpur-1' => 'টোলারবাগের ক্যাপশন'],
            'scheduled_at' => now(config('app.display_timezone'))->addHours(2)->format('Y-m-d H:i'),
        ]));

        $this->artisan('styled:import')->assertSuccessful();

        $post = Post::sole();
        $this->assertSame(1800, $post->stagger_seconds);
        $targets = $post->targets->keyBy('social_account_id');
        $this->assertSame('মূল ক্যাপশন', $targets[$west->id]->caption(Platform::Facebook));
        $this->assertSame('টোলারবাগের ক্যাপশন', $targets[$tolarbag->id]->caption(Platform::Facebook));
    }
}
