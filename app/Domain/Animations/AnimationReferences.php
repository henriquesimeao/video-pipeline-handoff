<?php

declare(strict_types=1);

namespace App\Domain\Animations;

use App\Enums\VideoStatus;
use App\Models\Animation;
use Illuminate\Support\Facades\DB;

/**
 * Which videos use an animation (decision 107): the script revision of the video has a scene
 * `visual: {type: template, template: lottie, params: {animation: <key>}}` with the animation's key.
 *
 * Every video whose status is not `published` counts (draft, producing, paused, review, approved and failed): the
 * planner reads the animation again whenever such a video is rendered again, so a deleted, replaced or renamed
 * animation would change or break it. Only a published video is done.
 *
 * A channel animation matters to the videos of its channel; a global one to the videos of every channel that does not
 * replace it with an animation of its own (decision 34). The key and the channel are the ones stored in the database
 * (`getOriginal`), so a pending change of either does not hide the videos that use the animation today. The scan reads
 * the payloads of the unpublished videos with a cursor.
 */
final class AnimationReferences
{
    /** Titles named in a refusal; the rest is summarised as «e mais N». */
    public const int MAX_TITLES = 5;

    /**
     * Script titles of the unpublished videos that use the animation (no repeats, oldest first): at most `$limit`
     * of them, and how many more there are.
     *
     * @return array{titles: list<string>, more: int}
     */
    public function blockingVideos(Animation $animation, int $limit = self::MAX_TITLES): array
    {
        $key = (string) $animation->getOriginal('key');
        $channelId = $animation->getOriginal('channel_id');
        $overridden = $channelId === null
            ? Animation::query()->where('key', $key)->whereNotNull('channel_id')->pluck('channel_id')->all()
            : [];

        $rows = DB::table('videos')
            ->join('script_revisions', 'script_revisions.id', '=', 'videos.script_revision_id')
            ->join('scripts', 'scripts.id', '=', 'script_revisions.script_id')
            ->where('videos.status', '!=', VideoStatus::Published->value)
            ->when($channelId !== null, static fn ($query) => $query->where('scripts.channel_id', $channelId))
            ->orderBy('videos.created_at')
            ->orderBy('videos.id')
            ->select(['scripts.title', 'scripts.channel_id', 'script_revisions.payload'])
            ->cursor();

        $titles = [];

        foreach ($rows as $row) {
            if (in_array($row->channel_id, $overridden, true) || ! self::uses((string) $row->payload, $key)) {
                continue;
            }

            $title = (string) $row->title;
            if (! in_array($title, $titles, true)) {
                $titles[] = $title;
            }
        }

        return ['titles' => array_slice($titles, 0, $limit), 'more' => max(0, count($titles) - $limit)];
    }

    /**
     * Whether the payload (JSON text) has a `lottie` scene with the animation key.
     */
    private static function uses(string $json, string $key): bool
    {
        $payload = json_decode($json, true);
        $scenes = is_array($payload) && is_array($payload['scenes'] ?? null) ? $payload['scenes'] : [];

        foreach ($scenes as $scene) {
            $visual = is_array($scene) && is_array($scene['visual'] ?? null) ? $scene['visual'] : [];
            $params = is_array($visual['params'] ?? null) ? $visual['params'] : [];

            if (($visual['type'] ?? null) === 'template' && ($visual['template'] ?? null) === 'lottie' && ($params['animation'] ?? null) === $key) {
                return true;
            }
        }

        return false;
    }
}
