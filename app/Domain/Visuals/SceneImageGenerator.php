<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Domain\Visuals\Gemini\GeminiException;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Exceptions\MissingPriceException;
use App\Jobs\Visuals\GenerateSceneImage;
use App\Models\PipelineStep;
use App\Models\Video;
use InvalidArgumentException;
use Throwable;

/**
 * Produces the image of one scene step (`visual` step with a `scene_key`), as run by {@see GenerateSceneImage}. The
 * work (claim, reuse, budget gate, Gemini call, files, ledger, pauses and failures) is {@see ImageGeneration}'s; this
 * class gives it the scene's prompt and slot:
 *
 * - a `done` step, or one that is not a scene visual step, is left alone;
 * - the scene's prompt: a video whose Short is not in the revision, or a scene with an empty `prompt`/`query`,
 *   fails the step with a pt_BR reason;
 * - the asset is the scene's `visual` asset ({@see SceneImageSlot}); reuse follows decisions 56 and 84;
 * - a character scene of a channel with a ready `reference` character (decision 104) goes to
 *   {@see CharacterVisuals} (a bank clip, or an image drawn from the character's references).
 */
final readonly class SceneImageGenerator implements ImageStepGenerator
{
    public const string PROVIDER = ImageCost::PROVIDER;

    public const string OPERATION = ImageCost::OPERATION;

    public const int STALE_MARGIN_SECONDS = ImageGeneration::STALE_MARGIN_SECONDS;

    public const int DEFAULT_RETRY_AFTER_SECONDS = ImageGeneration::DEFAULT_RETRY_AFTER_SECONDS;

    public const int MAX_UNREADABLE_ANSWERS = ImageGeneration::MAX_UNREADABLE_ANSWERS;

    public function __construct(
        private ImageGeneration $images,
        private SceneImageAssets $assets,
        private CharacterVisuals $characters,
    ) {}

    /**
     * See {@see ImageGeneration::staleRunningSeconds()}.
     */
    public static function staleRunningSeconds(): int
    {
        return ImageGeneration::staleRunningSeconds();
    }

    /**
     * @param  bool  $force  «Refazer imagem»: never reuse, always generate a new file (also when the redo marker
     *                       of the step is set)
     * @return int|null seconds to wait when another job holds the step (`running`, not stale yet); null when the
     *                  step was handled or needs nothing
     *
     * @throws GeminiException from the call (the job decides about retries)
     */
    public function generate(PipelineStep $step, bool $force = false): ?int
    {
        $step->refresh();

        if ($step->status === PipelineStepStatus::Done || $step->step !== PipelineStepName::Visual || $step->scene_key === null) {
            return null;
        }

        // A character scene (decision 104) resolves to a bank clip or a reference image.
        $video = Video::query()->find($step->video_id);
        try {
            $script = $video === null ? null : VisualScript::for($video);
        } catch (VisualScriptException) {
            $script = null;
        }

        $characterScene = $script?->characterScene((string) $step->scene_key);
        if ($script !== null && $characterScene !== null) {
            return $this->characters->generate($step, $force, $script, $characterScene);
        }

        // A character scene whose channel character is not ready any more (T18f M1): never the plain image path.
        if ($video !== null && $script !== null && in_array((string) $step->scene_key, $script->payloadCharacterSceneIds(), true)) {
            return $this->characters->unavailable($step, $video);
        }

        return $this->images->generate($step, $force, function (PipelineStep $step, Video $video): ImageTarget|string {
            $sceneKey = (string) $step->scene_key;

            try {
                $script = VisualScript::for($video);
            } catch (VisualScriptException $exception) {
                return $exception->getMessage();
            }

            $prompt = $script->prompt($sceneKey);

            return $prompt === null
                ? $script->missingPromptReason($sceneKey)
                : new ImageTarget($script->channel, $prompt, new SceneImageSlot($this->assets, $sceneKey));
        });
    }

    public function retrying(PipelineStep $step, GeminiException $exception, int $attempt, int $delaySeconds): void
    {
        $this->images->retrying($step, $exception, $attempt, $delaySeconds);
    }

    public function fail(PipelineStep $step, string $message): void
    {
        $this->images->fail($step, $message);
    }

    public function failureMessage(GeminiException $exception, int $attempts): string
    {
        return VisualErrorMessage::forGemini($exception, $attempts);
    }

    public function unexpectedMessage(?Throwable $exception): string
    {
        return $exception === null ? 'Erro inesperado ao gerar a imagem desta cena.' : VisualErrorMessage::unexpected($exception);
    }

    /**
     * Estimate in USD of one image of the prompt, by tokens (decision 88; see {@see ImageCost::estimate()}).
     *
     * @throws MissingPriceException
     * @throws InvalidArgumentException when a price is not per tokens
     */
    public function estimateFor(ImagePrompt $prompt): string
    {
        return $this->images->estimateFor($prompt);
    }

    public static function missingPrice(string $sku): string
    {
        return ImageGeneration::missingPrice($sku);
    }

    public static function priceNotPerToken(string $model): string
    {
        return ImageGeneration::priceNotPerToken($model);
    }

    public static function priceProblem(ImagePrompt $prompt, MissingPriceException|InvalidArgumentException $exception): string
    {
        return ImageGeneration::priceProblem($prompt, $exception);
    }
}
