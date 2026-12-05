<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\Alignment;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Audio\ElevenLabs\TtsResult;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Files of the audio step on disk `local` (shared contract with the captions, T09 §1):
 * - scene audio, content-addressed: `audio/<input_hash>/<ulid>.wav` (WAV PCM 16-bit mono 44.1 kHz) and
 *   `audio/<input_hash>/<ulid>.alignment.json` next to it;
 * - a video's full narration: `videos/<video_id>/narration.wav`.
 *
 * Alignment file (version 1): `scene_id`, `section` (`''` when the scene has none), `narration` (plain), `text_sent`
 * (tag prefix + narration),
 * `tag_prefix_length`, `duration_ms`, `request_id`, and `alignment` / `normalized_alignment` as
 * `{characters, character_start_times_seconds, character_end_times_seconds}` or null.
 */
final class SceneAudioFiles
{
    public const string DISK = 'local';

    public const int ALIGNMENT_VERSION = 1;

    private const int JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    public static function narrationPath(string $videoId): string
    {
        return "videos/{$videoId}/narration.wav";
    }

    /**
     * Writes the scene's WAV and alignment files under a new ULID.
     *
     * @throws RuntimeException when a file cannot be written
     */
    public static function write(ScriptScene $scene, TtsRequest $request, TtsResult $result): WrittenSceneAudio
    {
        $base = 'audio/'.$request->inputHash().'/'.Str::lower((string) Str::ulid());
        $wav = Wav::fromPcm16Mono($result->pcm, $result->sampleRate);
        $alignment = self::alignmentJson($scene, $request, $result);

        $disk = self::disk();
        if (! $disk->put("{$base}.wav", $wav) || ! $disk->put("{$base}.alignment.json", $alignment)) {
            throw new RuntimeException("Cannot write the audio files of scene {$scene->sceneId}.");
        }

        return new WrittenSceneAudio(
            audioPath: "{$base}.wav",
            alignmentPath: "{$base}.alignment.json",
            audioChecksum: hash('sha256', $wav),
            alignmentChecksum: hash('sha256', $alignment),
            durationMs: $result->durationMs,
            hasAlignment: $result->alignment !== null || $result->normalizedAlignment !== null,
        );
    }

    public static function alignmentJson(ScriptScene $scene, TtsRequest $request, TtsResult $result): string
    {
        return json_encode([
            'version' => self::ALIGNMENT_VERSION,
            'scene_id' => $scene->sceneId,
            'section' => $scene->section,
            'narration' => $request->narration,
            'text_sent' => $request->text,
            'tag_prefix_length' => $request->tagPrefixLength,
            'duration_ms' => $result->durationMs,
            'request_id' => $result->requestId,
            'alignment' => self::alignment($result->alignment),
            'normalized_alignment' => self::alignment($result->normalizedAlignment),
        ], self::JSON_FLAGS);
    }

    /**
     * @return array{characters: list<string>, character_start_times_seconds: list<float>, character_end_times_seconds: list<float>}|null
     */
    private static function alignment(?Alignment $alignment): ?array
    {
        return $alignment === null ? null : [
            'characters' => $alignment->characters,
            'character_start_times_seconds' => $alignment->startTimesSeconds,
            'character_end_times_seconds' => $alignment->endTimesSeconds,
        ];
    }
}
