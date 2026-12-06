<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use App\Domain\Visuals\CharacterPromptBuilder;
use App\Domain\Visuals\ImagePrompt;
use App\Domain\Visuals\ScenePromptBuilder;
use App\Enums\CharacterImageRole;
use App\Models\Channel;
use App\Models\Character;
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
 * With the character (decision 105, `character()` method): when the channel's character is a ready `reference`
 * character, the prompt asks for it large in the right third, in its setting, with the left half free for the
 * headline, and carries the approved sheet, 16:9 portrait (if any) and set as reference images, whose sha256s (and
 * the downscale settings) are part of the input hash. Without one the prompt and hash are the ones above, unchanged.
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

    /**
     * The channel's character when the art shows it (decision 105): a `reference` character that is ready (approved
     * sheet and set), not soft-deleted. Null for a channel without a character, with a `sprites` one or one that is
     * not ready: the art is then made as before.
     */
    public function character(): ?Character
    {
        return CharacterPromptBuilder::readyCharacter($this->channel);
    }

    public function prompt(): ImagePrompt
    {
        $subject = $this->concept !== ''
            ? $this->concept
            : ($this->topic !== '' ? $this->title.' — '.$this->topic : $this->title);

        $character = $this->character();

        if ($character !== null) {
            return $this->characterPrompt($character, $subject);
        }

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
     * The art prompt with the character (decision 105): the approved sheet, the 16:9 portrait (when there is one) and
     * the set go as reference images, in that order, and the text asks for the character large in the right third,
     * in the setting of the last reference, with the left half free for the headline. The character's `prompt_suffix`
     * is not used (it is written for video clips, decision 104).
     */
    private function characterPrompt(Character $character, string $subject): ImagePrompt
    {
        $text = rtrim($subject, ' .').'. YouTube thumbnail background art about "'.$this->title.'" featuring '
            .ScenePromptBuilder::clean($character->name)
            .', exactly the same character as the reference images (face, hair, clothes, colours, proportions), '
            .'large in the right third of the frame, expressive face readable at small size, '
            .'inside the setting of the last reference image. '
            .'Keep the left half calm and uncluttered for a headline. '
            .'Bold composition, strong contrast. '
            .'No text, no letters, no labels, no logos, no watermark'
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
            references: CharacterPromptBuilder::references($character, [
                CharacterImageRole::Sheet,
                CharacterImageRole::PortraitWide,
                CharacterImageRole::Set,
            ]),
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
