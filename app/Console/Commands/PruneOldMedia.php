<?php

namespace App\Console\Commands;

use App\Enums\PostStatus;
use App\Models\Post;
use App\Models\Setting;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('posts:prune-media {--days= : Keep media for this many days after publishing (default: the Settings page)}')]
#[Description('Delete uploaded photos and videos of published or cancelled posts to free disk space')]
class PruneOldMedia extends Command
{
    /**
     * Posts that failed anywhere keep their media, so they can be published again.
     */
    public function handle(): int
    {
        $deleted = 0;
        $days = (int) ($this->option('days') ?? Setting::integer('media_keep_days'));

        Post::query()
            ->whereIn('status', [PostStatus::Published, PostStatus::Cancelled])
            ->where(fn ($query) => $query->whereNotNull('media_path')->orWhereNotNull('thumbnail_path'))
            ->where('updated_at', '<', now()->subDays($days))
            ->each(function (Post $post) use (&$deleted) {
                $post->deleteMediaFiles();
                $post->update(['media_path' => null, 'thumbnail_path' => null]);
                $deleted++;
            });

        $this->pruneImportedStyledFiles($days);

        $this->info("Deleted media of {$deleted} post(s).");

        return self::SUCCESS;
    }

    /**
     * Settings and subtitle files the video styler left in incoming/imported; failed uploads stay.
     */
    private function pruneImportedStyledFiles(int $days): void
    {
        $imported = storage_path('app/incoming/imported');

        if (! is_dir($imported)) {
            return;
        }

        $cutoff = now()->subDays($days)->getTimestamp();

        foreach (File::files($imported) as $file) {
            if ($file->getMTime() < $cutoff) {
                File::delete($file->getPathname());
            }
        }
    }
}
