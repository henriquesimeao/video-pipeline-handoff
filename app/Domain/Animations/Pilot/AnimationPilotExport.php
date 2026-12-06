<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

use App\Domain\Animations\Claude\AnthropicUsage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Copies the outcome of a pilot run out of the media volume to `pipeline.animation.output_path` (default
 * `spikes/generated/`, gitignored) as `<video>-<scene>-<Ymd-His>/`: `index.html` of the kept attempt (the successful
 * one, else the last page Claude wrote), its three stills, the MP4 when it rendered, and `report.json`.
 *
 * `report.json`: prompt version, model, effort, the scene (brief, layout, length, words count), every attempt (kind,
 * estimate, usage, cost, ledger ids, checks, stills, render, errors), the totals and the copied files. It never holds
 * the API key, nor the prompts (they are rebuilt from the prompt version and the scene).
 */
final class AnimationPilotExport
{
    /**
     * @param  array{first: AnthropicUsage, first_usd: string, worst_usd: string, ceiling_usd?: string}|null  $estimate
     * @return array{directory: string, files: list<string>, report: array<string, mixed>}
     *
     * @throws RuntimeException when the folder cannot be written
     */
    public function export(AnimationScene $scene, PilotRun $run, ?array $estimate = null): array
    {
        $directory = rtrim(self::outputPath(), '/').'/'.sprintf('%s-%s-%s', $scene->video->getKey(), $scene->sceneId, substr($run->runId, 0, 15));

        if (! File::isDirectory($directory) && ! File::makeDirectory($directory, 0775, true)) {
            throw new RuntimeException("Não foi possível criar {$directory}.");
        }

        $disk = Storage::disk(AnimationPilotFolder::DISK);
        $kept = $run->keptAttempt();
        $files = [];

        if ($kept?->html !== null) {
            $html = $kept->compositionDir !== null && $disk->exists($kept->compositionDir.'/index.html')
                ? (string) $disk->get($kept->compositionDir.'/index.html')
                : $kept->html;
            self::put($directory.'/index.html', $html);
            $files[] = 'index.html';
        }

        foreach ($kept === null ? [] : ($kept->snapshots ?? []) as $snapshot) {
            if ($disk->exists($snapshot)) {
                self::put($directory.'/'.basename($snapshot), (string) $disk->get($snapshot));
                $files[] = basename($snapshot);
            }
        }

        $video = $kept?->render['output'] ?? null;
        if (($kept?->render['ok'] ?? false) === true && is_string($video) && $disk->exists($video)) {
            File::copy($disk->path($video), $directory.'/scene.mp4');
            $files[] = 'scene.mp4';
        }

        $files[] = 'report.json';
        $report = self::report($scene, $run, $files, $estimate);
        self::put($directory.'/report.json', (string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));

        return ['directory' => $directory, 'files' => $files, 'report' => $report];
    }

    public static function outputPath(): string
    {
        $path = config('pipeline.animation.output_path');

        return is_string($path) && $path !== '' ? $path : base_path('spikes/generated');
    }

    /**
     * @param  list<string>  $files
     * @param  array{first: AnthropicUsage, first_usd: string, worst_usd: string, ceiling_usd?: string}|null  $estimate
     * @return array<string, mixed>
     */
    private static function report(AnimationScene $scene, PilotRun $run, array $files, ?array $estimate): array
    {
        return [
            'prompt_version' => AnimationPromptBuilder::PROMPT_VERSION,
            'model' => $run->model,
            'effort' => $run->effort,
            'max_tokens' => AnimationPilot::maxTokens(),
            'max_attempts' => AnimationPilot::maxAttempts(),
            'run_id' => $run->runId,
            'run_dir' => $run->runDir,
            'video_id' => (string) $scene->video->getKey(),
            'channel_id' => (string) $scene->channel->getKey(),
            'scene' => [
                'scene_id' => $scene->sceneId,
                'brief' => $scene->brief,
                'layout' => $scene->layout,
                'duration_s' => $scene->durationSeconds,
                'frames' => $scene->frames,
                'fps' => $scene->fps,
                'words' => count($scene->words),
                'section' => $scene->section,
                'on_screen_text' => $scene->onScreenText,
                'standalone_timing' => $scene->standaloneTiming,
            ],
            'estimate' => $estimate === null ? null : [
                'first_call' => $estimate['first']->toArray(),
                'first_call_usd' => $estimate['first_usd'],
                'all_attempts_usd' => $estimate['worst_usd'],
                'call_ceiling_usd' => $estimate['ceiling_usd'] ?? null,
            ],
            'attempts' => array_map(static fn (PilotAttempt $attempt): array => $attempt->toArray(), $run->attempts),
            'usage' => $run->usage()->toArray(),
            'cost_usd' => $run->costUsd(),
            'success' => $run->succeeded(),
            'successful_attempt' => $run->successful()?->number,
            'stopped' => $run->stopped,
            'files' => $files,
        ];
    }

    private static function put(string $path, string $contents): void
    {
        if (File::put($path, $contents) === false) {
            throw new RuntimeException("Não foi possível gravar {$path}.");
        }
    }
}
