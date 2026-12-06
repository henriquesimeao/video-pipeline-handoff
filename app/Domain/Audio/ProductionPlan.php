<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\Subscription;
use App\Enums\Renderer;
use App\Enums\VideoKind;

/**
 * What «Produzir» will do for a revision (decision 49), shown in the confirmation modal.
 *
 * `characters` / `credits` / `estimatedCostUsd` count only the scenes that will be sent (not reused).
 * `estimatedCostUsd` is null and `priceProblem` says why when there is no usable price. `subscription` is null when
 * the ElevenLabs account could not be read ("indisponível"). `testMode`: the plan of a test video (decision 93,
 * narration at 24 kHz: the reuse is computed at that rate).
 */
final readonly class ProductionPlan
{
    /**
     * @param  list<ScenePlan>  $scenes
     */
    public function __construct(
        public array $scenes,
        public int $characters,
        public int $credits,
        public int $reusedScenes,
        public ?string $estimatedCostUsd,
        public ?string $priceProblem,
        public VideoKind $kind,
        public Renderer $renderer,
        public string $channelBudgetUsd,
        public ?Subscription $subscription,
        public int $concurrentVideos,
        public bool $testMode = false,
    ) {}

    /**
     * Scene ids whose text is longer than the model accepts (their step will fail).
     *
     * @return list<string>
     */
    public function tooLongScenes(): array
    {
        return array_values(array_map(
            static fn (ScenePlan $scene): string => $scene->sceneId,
            array_filter($this->scenes, static fn (ScenePlan $scene): bool => $scene->tooLong),
        ));
    }
}
