<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Publishing\StyledVideoPoster;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * The video styler uploads each finished video over FTP into storage/app/incoming:
 * first NAME.mp4 (and NAME.srt), last NAME.post.json with caption, accounts and
 * scheduled_at. A post.json means the upload is complete; this turns the pair into a
 * post and moves the files to incoming/imported (or incoming/failed with a .error note).
 */
#[Signature('styled:import')]
#[Description('Turn videos the video styler uploaded over FTP into posts')]
class ImportStyledVideos extends Command
{
    private const VIDEO_EXTENSIONS = ['mp4', 'mov'];

    public function handle(StyledVideoPoster $poster): int
    {
        $incoming = storage_path('app/incoming');

        if (! is_dir($incoming)) {
            return self::SUCCESS;
        }

        $owner = User::query()->oldest('id')->first();

        if ($owner === null) {
            return self::SUCCESS;
        }

        foreach (File::glob($incoming.'/*.post.json') as $settingsFile) {
            $name = Str::beforeLast(basename($settingsFile), '.post.json');
            $video = collect(self::VIDEO_EXTENSIONS)
                ->map(fn (string $extension) => "{$incoming}/{$name}.{$extension}")
                ->first(fn (string $path) => is_file($path));

            if ($video === null) {
                continue;
            }

            try {
                $srt = "{$incoming}/{$name}.srt";
                $settings = json_decode((string) file_get_contents($settingsFile), true, flags: JSON_THROW_ON_ERROR);
                $subtitles = is_file($srt) ? $poster->subtitleText((string) file_get_contents($srt)) : '';
                $poster->validateAccounts($owner, (array) ($settings['accounts'] ?? []));

                $mediaPath = Storage::disk('public')->putFile('media', $video);
                $post = $poster->create($owner, $mediaPath, File::mimeType($video) ?: 'video/mp4', (array) $settings, $subtitles);

                File::delete($video); // the post keeps its own copy in media/
                $this->moveFiles($incoming, [$settingsFile, $srt], 'imported');
                $this->info("{$name}: post #{$post->id} ({$post->status->value})");
            } catch (Throwable $error) {
                Log::warning("styled:import {$name}: {$error->getMessage()}");
                $this->moveFiles($incoming, [$settingsFile, $video, "{$incoming}/{$name}.srt"], 'failed');
                File::put("{$incoming}/failed/{$name}.error", $error->getMessage());
                $this->error("{$name}: {$error->getMessage()}");
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $paths
     */
    private function moveFiles(string $incoming, array $paths, string $folder): void
    {
        File::ensureDirectoryExists("{$incoming}/{$folder}");

        foreach ($paths as $path) {
            if (is_file($path)) {
                File::move($path, "{$incoming}/{$folder}/".basename($path));
            }
        }
    }
}
