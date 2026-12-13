<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\MusicTrack;
use App\Services\Music\Arrangement;
use App\Services\Music\Score;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

final class ComposeMusic implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 270;

    public bool $failOnTimeout = true;

    public function __construct(public string $id, public array $context) {}

    public function handle(Score $composer, Arrangement $renderer): void
    {
        if (! MusicTrack::whereKey($this->id)->where('status', 'queued')->update(['status' => 'composing'])) {
            return;
        }
        $track = MusicTrack::find($this->id);
        if (! $track) {
            return;
        }
        $disk = Storage::disk('local');
        $score = $composer->compose(['title' => $track->title, 'stage' => $track->stage_title, ...$track->settings, ...$this->context]);
        if (! MusicTrack::whereKey($this->id)->exists()) {
            return;
        }
        $disk->makeDirectory(dirname($track->path()));
        $tmp = $disk->path($track->path()).'.part';
        try {
            $renderer->render($track->settings, $score['notes'], $tmp);
            // Serialize publication with deletion so removing a running job never leaves an orphan MP3.
            DB::transaction(function () use ($disk, $tmp, $score) {
                $current = MusicTrack::whereKey($this->id)->lockForUpdate()->first();
                if (! $current) {
                    return;
                }
                if (! is_file($tmp) || filesize($tmp) < 1024 || ! rename($tmp, $disk->path($current->path()))) {
                    throw new RuntimeException('Не удалось сохранить аудио.');
                }
                $current->forceFill(['status' => 'ready', 'source' => $score['source'], 'score' => $score['notes']])->save();
            });
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }
    }

    public function failed(?Throwable $error): void
    {
        MusicTrack::whereKey($this->id)->where('status', '!=', 'ready')->update(['status' => 'failed']);
    }
}
