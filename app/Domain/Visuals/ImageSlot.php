<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeneratedImage;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;

/**
 * Where the Gemini image of a step goes ({@see ImageGeneration}): the asset rows and files of one image of a video —
 * a scene image ({@see SceneImageSlot}) or the thumbnail art (T15). Reuse by input hash, writing the file, attaching
 * the new asset (replacing the video's previous one of that slot) and attaching a reused asset.
 */
interface ImageSlot
{
    /**
     * Extra `meta` of every asset of the slot (e.g. `['kind' => 'art']`), added after the common image meta.
     *
     * @return array<string, mixed>
     */
    public function meta(): array;

    /**
     * An asset with that input hash whose file is on disk: the video's own asset of the slot first, then the newest of
     * any video (the hash scopes reuse to the channel, decision 84).
     */
    public function findReusable(string $inputHash, Video $video): ?Asset;

    /**
     * Writes the image file and returns its path on disk `local`.
     */
    public function write(Video $video, ImagePrompt $prompt, GeneratedImage $image): string;

    /**
     * Creates the video's asset of the slot and deletes the video's previous rows of it. Call inside a transaction;
     * pass the result to {@see SceneImageAssets::deleteUnreferencedFiles()} after it commits.
     *
     * @param  array<string, mixed>  $meta
     * @return list<array{disk: string, path: string}> files of the removed rows
     */
    public function attach(Video $video, PipelineStep $step, string $inputHash, string $path, string $checksum, array $meta): array;

    /**
     * A reused asset for `$video` pointing to `$source`'s file, with `reused_from_asset_id` set.
     *
     * @return list<array{disk: string, path: string}> files of the video's removed rows
     */
    public function attachReused(Video $video, PipelineStep $step, Asset $source): array;
}
