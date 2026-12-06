<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use App\Domain\Visuals\ImagePrompt;
use App\Domain\Visuals\ScenePromptBuilder;
use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;

/**
 * What a video's thumbnail is made of (decisions 73, 99), from its revision: the channel (soft-deleted included, for
 * history), the video title (payload `title`, else the script title), `topic.theme`, `seo.thumbnail.concept` and
 * `seo.thumbnail.text`.
 *
 * The art prompt ({@see prompt()}): `"{concept}. Background art for a YouTube thumbnail about \"{title}\": one clear
 * focal subject, bold composition, strong contrast, empty area for a headline, no text, no letters, no labels, no
 * logos, no watermark. Style: {style.visual.image_style}"`; without a concept, `"{title} — {topic}"` (or the title
 * alone without a topic) takes its place. Always 16:9, 1K, the model of `pipeline.visuals` (the thinking level of
 * `pipeline.visuals.thinking_level` is sent by the client and is part of the input hash). The prompt's scene id is
 * {@see SCENE_ID}, so its input hash never meets a scene image's.
 *
 * The text on the thumbnail ({@see defaultText()}): `seo.thumbnail.text`, else the title. Only an edited text is
 * limited to {@see MAX_EDITED_TEXT} characters; the title may be longer (the template shrinks it).
 */
final readonly class ThumbnailScript
{
    public const string SCENE_ID = 'thumbnail';

    public const string SOURCE_TYPE = 'thumbnail';

    public const string ASPECT_RATIO = '16:9';

    public const string SIZE = '1K';

    public const int MAX_EDITED_TEXT = 40;

    public const string SUFFIX = 'one clear focal subject, bold composition, strong contrast, empty area for a headline, '
        .'no text, no letters, no labels, no logos, no watermark';

    public function __construct(
        public Channel $channel,
        public string $title,
        public string $topic,
        public string $concept,
        public string $seoText,
    ) {}

    public static function for(Video $video): self
    {
        $revision = ScriptRevision::query()->findOrFail($video->script_revision_id);
        $script = Script::query()->findOrFail($revision->script_id);
        $channel = Channel::withTrashed()->findOrFail($script->channel_id);

        $payload = $revision->getAttribute('payload');
        $payload = is_array($payload) ? $payload : [];
        $seo = is_array($payload['seo'] ?? null) ? $payload['seo'] : [];
        $thumbnail = is_array($seo['thumbnail'] ?? null) ? $seo['thumbnail'] : [];
        $topic = is_array($payload['topic'] ?? null) ? ($payload['topic']['theme'] ?? null) : null;

        $title = ScenePromptBuilder::clean($payload['title'] ?? null);

        return new self(
            channel: $channel,
            title: $title !== '' ? $title : ScenePromptBuilder::clean($script->title),
            topic: ScenePromptBuilder::clean($topic),
            concept: ScenePromptBuilder::clean($thumbnail['concept'] ?? null),
            seoText: trim(is_string($thumbnail['text'] ?? null) ? $thumbnail['text'] : ''),
        );
    }

    public function prompt(): ImagePrompt
    {
        $subject = $this->concept !== ''
            ? $this->concept
            : ($this->topic !== '' ? $this->title.' — '.$this->topic : $this->title);

        $text = rtrim($subject, ' .').'. Background art for a YouTube thumbnail about "'.$this->title.'": '.self::SUFFIX
            .'. Style: '.rtrim(ScenePromptBuilder::imageStyle($this->channel), ' .');

        return new ImagePrompt(
            sceneId: self::SCENE_ID,
            sourceType: self::SOURCE_TYPE,
            basePrompt: $subject,
            text: $text,
            aspectRatio: self::ASPECT_RATIO,
            size: self::SIZE,
            model: ScenePromptBuilder::model(),
            channelId: (string) $this->channel->getKey(),
        );
    }

    /**
     * The thumbnail text before any edit: `seo.thumbnail.text`, else the title.
     */
    public function defaultText(): string
    {
        return $this->seoText !== '' ? $this->seoText : $this->title;
    }

    /**
     * Where {@see defaultText()} comes from: `seo` or `title`.
     */
    public function defaultTextSource(): string
    {
        return $this->seoText !== '' ? ThumbnailAssets::TEXT_FROM_SEO : ThumbnailAssets::TEXT_FROM_TITLE;
    }
}
