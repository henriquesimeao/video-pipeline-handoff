<?php

declare(strict_types=1);

namespace App\Domain\Production;

use App\Domain\Audio\ProductionPlan;
use App\Domain\Costs\CostMath;
use App\Domain\Music\MusicPlan;
use App\Domain\Visuals\ScenePlan as ImagePlan;

/**
 * What «Produzir» will do for a revision (decision 49, extended in T14b), shown in the confirmation modal: the audio
 * ({@see ProductionPlan}), the scene images and the background track, with their estimates, the total against the
 * channel budget and the ElevenLabs credits (speech + music, decision 80).
 *
 * `images` is null when the images cannot be planned (`imagesProblem` says why; «Produzir» is blocked then).
 * `thumbnail` is the art of the thumbnail (decision 99): counted with the images (one image, reuse shown).
 * `music` is null when the script has no `music` («sem trilha», decision 83), or when a test video skips it because
 * the plan does not allow music (`musicSkipped` says why, e.g. «sem trilha (plano free)», decision 93). An estimate
 * is null when a part with something to pay has no usable price; the total is null then too.
 */
final readonly class ProductionSummary
{
    /**
     * @param  list<ImagePlan>|null  $images
     */
    public function __construct(
        public ProductionPlan $audio,
        public ?array $images,
        public ?string $imagesProblem,
        public ?MusicPlan $music,
        public ?string $musicSkipped = null,
        public ?ImagePlan $thumbnail = null,
    ) {}

    /**
     * Images of the video: the scene images plus the thumbnail art.
     */
    public function imageCount(): int
    {
        return count($this->images ?? []) + ($this->thumbnail === null ? 0 : 1);
    }

    public function sceneImageCount(): int
    {
        return count(array_filter($this->images ?? [], static fn (ImagePlan $plan): bool => ! $plan->character));
    }

    /**
     * Character scenes of the video (decision 104), counted with the images: a bank clip counts as reused (no cost).
     */
    public function characterSceneCount(): int
    {
        return count(array_filter($this->images ?? [], static fn (ImagePlan $plan): bool => $plan->character));
    }

    /**
     * Character scenes expected to use a bank clip (with the slot estimated from the narration before the audio).
     */
    public function characterClipCount(): int
    {
        return count(array_filter($this->images ?? [], static fn (ImagePlan $plan): bool => $plan->character && $plan->usesClip()));
    }

    /**
     * Most the predicted bank clips could cost if the real audio makes them images (T18f L5): the sum of their image
     * estimates; null when one has no usable price, `0.0000` without predicted clips.
     */
    public function characterClipFallbackUsd(): ?string
    {
        $amounts = [];

        foreach ($this->images ?? [] as $plan) {
            if (! $plan->character || ! $plan->usesClip()) {
                continue;
            }

            if ($plan->imageFallbackUsd === null) {
                return null;
            }

            $amounts[] = $plan->imageFallbackUsd;
        }

        return CostMath::add('0', ...$amounts);
    }

    public function reusedImages(): int
    {
        return count(array_filter($this->allImages(), static fn (ImagePlan $plan): bool => $plan->reused));
    }

    /**
     * Images that will be generated (and paid).
     */
    public function imagesToGenerate(): int
    {
        return $this->imageCount() - $this->reusedImages();
    }

    /**
     * Sum of the image estimates (scene images and the thumbnail art); null when an image to generate has no
     * estimate (no usable price).
     */
    public function imagesEstimateUsd(): ?string
    {
        $amounts = [];

        foreach ($this->allImages() as $plan) {
            if ($plan->estimatedCostUsd === null) {
                return null;
            }

            $amounts[] = $plan->estimatedCostUsd;
        }

        return CostMath::add('0', ...$amounts);
    }

    /**
     * @return list<ImagePlan>
     */
    private function allImages(): array
    {
        return [...($this->images ?? []), ...($this->thumbnail === null ? [] : [$this->thumbnail])];
    }

    /**
     * Estimate of the track: 0 without `music`; null when it has to be generated and has no usable price.
     */
    public function musicEstimateUsd(): ?string
    {
        return $this->music === null ? CostMath::amount('0') : $this->music->estimatedCostUsd;
    }

    /**
     * Audio + images + music; null when any of them is unknown.
     */
    public function totalEstimateUsd(): ?string
    {
        $parts = [$this->audio->estimatedCostUsd, $this->imagesEstimateUsd(), $this->musicEstimateUsd()];

        if (in_array(null, $parts, true)) {
            return null;
        }

        /** @var list<string> $parts */
        return CostMath::add(...$parts);
    }

    /**
     * ElevenLabs credits to spend: the scenes to synthesise plus the track (0 when reused or without `music`).
     */
    public function credits(): int
    {
        return $this->audio->credits + ($this->music->credits ?? 0);
    }

    public function musicCredits(): int
    {
        return $this->music->credits ?? 0;
    }

    /**
     * Whether the known total passes the channel budget (the first step over it will pause and ask for approval).
     */
    public function overBudget(): bool
    {
        $total = $this->totalEstimateUsd();

        return $total !== null && CostMath::compare($total, $this->audio->channelBudgetUsd) > 0;
    }
}
