<?php

declare(strict_types=1);

use App\Domain\Characters\CharacterImages;
use App\Domain\Production\VideoProduction;
use App\Domain\Scripts\ScriptChecksum;
use App\Domain\Thumbnails\ThumbnailArtGenerator;
use App\Domain\Thumbnails\ThumbnailProduction;
use App\Domain\Thumbnails\ThumbnailScript;
use App\Domain\Visuals\ImagePrompt;
use App\Domain\Visuals\ReferenceImageFitter;
use App\Enums\CharacterImageRole;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Filament\Resources\Scripts\Actions\ProduceAction;
use App\Jobs\Visuals\GenerateThumbnailArt;
use App\Models\Channel;
use App\Models\Character;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;
use Database\Factories\ScriptRevisionFactory;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AudioFakes;
use Tests\Support\CharacterFixtures;
use Tests\Support\ClipFakes;
use Tests\Support\MusicFakes;
use Tests\Support\RenderFakes;
use Tests\Support\VisualFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    config()->set('services.gemini.key', 'AIza-test-t15c');
    VisualFakes::prices();
    RenderFakes::configure();
});

/** Estimate of the art with 2 reference images: 1120 image + 900 thinking + (100 + 2 × 1120) input tokens. */
const T15C_ESTIMATE_2_REFERENCES = '0.0439';

/** Estimate of the art with 3 reference images: 1120 image + 900 thinking + (100 + 3 × 1120) input tokens (each part rounded to 4 decimals, as the estimator does). */
const T15C_ESTIMATE_3_REFERENCES = '0.0456';

const T15C_PLAIN_PROMPT = 'Snapped cable over an elevator car. Background art for a YouTube thumbnail about "Why elevators almost never fall": '
    .'one clear focal subject, bold composition, strong contrast, empty area for a headline, no text, no letters, no labels, no logos, '
    .'no watermark. Style: clean editorial illustration, soft light';

function t15cReady(string $name = 'Professor Cogwick'): Character
{
    return CharacterFixtures::readyReferenceCharacter(['name' => $name]);
}

function t15cAddPortrait(Character $character, int $seed = 3): void
{
    $images = app(CharacterImages::class);
    $images->approve($images->add($character, CharacterImageRole::PortraitWide, CharacterFixtures::png(seed: $seed), 'retrato 16:9'));
}

/**
 * A producing long video of the contract example on a channel of `$character` (or `$on`), with a thumbnail concept.
 *
 * @param  array<string, mixed>  $channel
 */
function t15cVideo(?Character $character, array $channel = [], ?Channel $on = null): Video
{
    $channel = $on ?? Channel::factory()->create(['character_id' => $character?->getKey(), ...$channel]);
    $script = Script::factory()->create(['channel_id' => $channel->getKey(), 'title' => 'Why elevators almost never fall']);
    $payload = ScriptRevisionFactory::payloadFor($script);
    $payload['title'] = 'Why elevators almost never fall';
    $payload['topic']['theme'] = 'How elevators work';
    // Checksums are unique across revisions: several videos of one channel need distinct payloads.
    $payload['notes'] = 'T15c '.$script->getKey();
    $payload['seo']['thumbnail'] = ['text' => 'CABLE SNAPS?', 'concept' => 'Snapped cable over an elevator car'];

    $revision = ScriptRevision::factory()->create(['script_id' => $script->getKey(), 'payload' => $payload, 'checksum' => ScriptChecksum::forPayload($payload)]);

    return VisualFakes::video($revision);
}

function t15cPrompt(Video $video): ImagePrompt
{
    return ThumbnailScript::for($video)->prompt();
}

function t15cRunArt(PipelineStep $step): void
{
    $job = (new GenerateThumbnailArt((string) $step->getKey(), false))->withFakeQueueInteractions();
    $job->job->attempts = 1;
    $job->handle(app(ThumbnailArtGenerator::class));
}

/**
 * @return list<string>
 */
function t15cReferenceHashes(ImagePrompt $prompt): array
{
    return array_map(static fn ($reference): string => $reference->sha256, $prompt->references);
}

describe('prompt with the character (decision 105)', function (): void {
    it('sends the approved sheet, the 16:9 portrait and the set as references, in that order', function (): void {
        $character = t15cReady();
        t15cAddPortrait($character);
        $prompt = t15cPrompt(t15cVideo($character->refresh()));

        $sheet = $character->approvedImage(CharacterImageRole::Sheet);
        $portrait = $character->approvedImage(CharacterImageRole::PortraitWide);
        $set = $character->approvedImage(CharacterImageRole::Set);

        expect(t15cReferenceHashes($prompt))->toBe([$sheet?->sha256, $portrait?->sha256, $set?->sha256])
            ->and(array_map(static fn ($reference): string => $reference->role, $prompt->references))
            ->toBe([CharacterImageRole::Sheet->label(), CharacterImageRole::PortraitWide->label(), CharacterImageRole::Set->label()])
            ->and($prompt->references[1]->path)->toBe($portrait?->path)
            ->and($prompt->sceneId)->toBe('thumbnail')
            ->and($prompt->aspectRatio)->toBe('16:9');
    });

    it('sends only the sheet and the set when the character has no 16:9 portrait', function (): void {
        $character = t15cReady();
        $images = app(CharacterImages::class);
        // A square portrait (even approved) is not used.
        $images->approve($images->add($character, CharacterImageRole::PortraitSquare, CharacterFixtures::png(24, 24, 5), 'retrato 1:1'));
        $prompt = t15cPrompt(t15cVideo($character->refresh()));

        expect(t15cReferenceHashes($prompt))->toBe([
            $character->approvedImage(CharacterImageRole::Sheet)?->sha256,
            $character->approvedImage(CharacterImageRole::Set)?->sha256,
        ]);
    });

    it('ignores a portrait that is not approved', function (): void {
        $character = t15cReady();
        app(CharacterImages::class)->add($character, CharacterImageRole::PortraitWide, CharacterFixtures::png(seed: 7), 'retrato 16:9');

        expect(t15cPrompt(t15cVideo($character->refresh()))->references)->toHaveCount(2);
    });

    it('asks for the character large in the right third, in its setting, with the left half free', function (): void {
        $prompt = t15cPrompt(t15cVideo(t15cReady()));

        expect($prompt->text)->toBe('Snapped cable over an elevator car. YouTube thumbnail background art about "Why elevators almost never fall" '
            .'featuring Professor Cogwick, exactly the same character as the reference images '
            .'(face, hair, clothes, colours, proportions), large in the right third of the frame, '
            .'expressive face readable at small size, inside the setting of the last reference image. '
            .'Keep the left half calm and uncluttered for a headline. Bold composition, strong contrast. '
            .'No text, no letters, no labels, no logos, no watermark. Style: clean editorial illustration, soft light')
            ->and($prompt->basePrompt)->toBe('Snapped cable over an elevator car');
    });

    it('appends the channel image style and never the character prompt suffix', function (): void {
        $character = CharacterFixtures::readyReferenceCharacter(['name' => 'Professor Cogwick', 'prompt_suffix' => 'Same workshop. Camera slowly pushes in.']);
        $prompt = t15cPrompt(t15cVideo($character, ['style' => ['visual' => ['image_style' => 'bold flat vector art']]]));

        expect($prompt->text)->toEndWith('No text, no letters, no labels, no logos, no watermark. Style: bold flat vector art')
            ->and($prompt->text)->not->toContain('Camera slowly pushes in');
    });
});

describe('no ready reference character: the art is made as before', function (): void {
    it('keeps the prompt without references for a channel without character', function (): void {
        $prompt = t15cPrompt(t15cVideo(null));

        expect($prompt->text)->toBe(T15C_PLAIN_PROMPT)
            ->and($prompt->references)->toBe([]);
    });

    it('keeps it for a sprites character', function (): void {
        $prompt = t15cPrompt(t15cVideo(Character::factory()->create()));

        expect($prompt->text)->toBe(T15C_PLAIN_PROMPT)
            ->and($prompt->references)->toBe([]);
    });

    it('keeps it for a reference character that is not ready', function (): void {
        $character = Character::factory()->reference()->create();
        $images = app(CharacterImages::class);
        // Only the sheet is approved: the set is missing.
        $images->approve($images->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 1), 'folha'));

        $prompt = t15cPrompt(t15cVideo($character->refresh()));

        expect($prompt->text)->toBe(T15C_PLAIN_PROMPT)
            ->and($prompt->references)->toBe([]);
    });

    it('keeps it when the character was soft-deleted', function (): void {
        $character = t15cReady();
        $video = t15cVideo($character);
        $character->delete();

        $prompt = t15cPrompt($video);

        expect($prompt->text)->toBe(T15C_PLAIN_PROMPT)
            ->and($prompt->references)->toBe([]);
    });

    it('keeps the input hash of the art without character byte-identical (golden value)', function (): void {
        config()->set('pipeline.visuals.model', 'gemini-nano-banana-2.1');
        config()->set('pipeline.visuals.image_size', '1K');
        config()->set('pipeline.visuals.thinking_level', 'minimal');
        $notReady = Character::factory()->reference()->create();

        foreach ([null, Character::factory()->create()->getKey(), $notReady->getKey()] as $characterId) {
            $channel = Channel::factory()->make([
                'style' => ['visual' => ['image_style' => 'bold flat vector art']],
                'character_id' => $characterId,
            ]);
            $channel->forceFill(['id' => '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b']);
            $prompt = (new ThumbnailScript($channel, 'Why elevators almost never fall', 'How elevators work', 'Snapped cable over an elevator car', 'CABLE SNAPS?'))->prompt();

            // The same value as the golden test of the thumbnail art in ThumbnailTest (the value on main).
            expect($prompt->inputHash())->toBe('3e6985c953520efab647e9516729cc05905e805bbfef5cea2e138abc01aa3245');
        }
    });
});

describe('input hash', function (): void {
    it('includes the reference sha256s: a new approved sheet, set or portrait changes it', function (): void {
        $character = t15cReady();
        $video = t15cVideo($character);
        $base = t15cPrompt($video)->inputHash();
        $images = app(CharacterImages::class);

        expect(t15cPrompt($video)->inputHash())->toBe($base);

        $images->approve($images->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 41), 'folha 2'));
        $withNewSheet = t15cPrompt($video)->inputHash();

        $images->approve($images->add($character, CharacterImageRole::Set, CharacterFixtures::png(seed: 42), 'oficina 2'));
        $withNewSet = t15cPrompt($video)->inputHash();

        t15cAddPortrait($character);
        $withPortrait = t15cPrompt($video)->inputHash();

        expect(array_unique([$base, $withNewSheet, $withNewSet, $withPortrait]))->toHaveCount(4);
    });

    it('differs from the hash of the art without character on the same video', function (): void {
        $video = t15cVideo(t15cReady());
        $with = t15cPrompt($video)->inputHash();
        $video->resolveChannel()->forceFill(['character_id' => null])->save();

        expect(t15cPrompt($video)->inputHash())->not->toBe($with);
    });

    it('is reused by another video of the channel while nothing changed, and not after a new approved image', function (): void {
        VisualFakes::fakeApi();
        Bus::fake();
        $character = t15cReady();
        $first = t15cVideo($character);
        t15cRunArt(app(ThumbnailProduction::class)->start($first));

        $second = t15cVideo($character, on: $first->resolveChannel());

        expect(app(ThumbnailProduction::class)->plan($second)->reused)->toBeTrue()
            ->and(app(ThumbnailProduction::class)->plan($second)->estimatedCostUsd)->toBe('0.0000');

        $images = app(CharacterImages::class);
        $images->approve($images->add($character, CharacterImageRole::Sheet, CharacterFixtures::png(seed: 51), 'folha 2'));

        expect(app(ThumbnailProduction::class)->plan($second)->reused)->toBeFalse();
    });
});

describe('estimate, request and cost', function (): void {
    it('estimates the art with the reference images as input tokens', function (): void {
        $character = t15cReady();
        $withoutCharacter = app(ThumbnailProduction::class)->plan(t15cVideo(null));
        $twoReferences = app(ThumbnailProduction::class)->plan(t15cVideo($character));
        t15cAddPortrait($character);
        $threeReferences = app(ThumbnailProduction::class)->plan(t15cVideo($character->refresh()));

        expect($withoutCharacter->estimatedCostUsd)->toBe(VisualFakes::ESTIMATE_1K)
            ->and($twoReferences->estimatedCostUsd)->toBe(T15C_ESTIMATE_2_REFERENCES)
            ->and($threeReferences->estimatedCostUsd)->toBe(T15C_ESTIMATE_3_REFERENCES);
    });

    it('stores the estimate and sends the images and the prompt to Gemini, recording the real usage', function (): void {
        Bus::fake();
        VisualFakes::fakeApi(fn (): mixed => VisualFakes::outputImage(VisualFakes::png(), VisualFakes::usage(input: 3_700)));
        $character = t15cReady();
        t15cAddPortrait($character);
        $video = t15cVideo($character->refresh());

        $step = app(ThumbnailProduction::class)->start($video);
        t15cRunArt($step);

        $requests = VisualFakes::requests();
        $input = $requests[0]->data()['input'];
        $disk = Storage::disk('local');

        expect($step->estimated_cost_usd)->toBe(T15C_ESTIMATE_3_REFERENCES)
            ->and($requests)->toHaveCount(1)
            ->and($input)->toHaveCount(4)
            ->and(array_column(array_slice($input, 0, 3), 'type'))->toBe(['image', 'image', 'image'])
            ->and(base64_decode($input[0]['data']))->toBe($disk->get((string) $character->approvedImage(CharacterImageRole::Sheet)?->path))
            ->and(base64_decode($input[1]['data']))->toBe($disk->get((string) $character->approvedImage(CharacterImageRole::PortraitWide)?->path))
            ->and(base64_decode($input[2]['data']))->toBe($disk->get((string) $character->approvedImage(CharacterImageRole::Set)?->path))
            ->and($input[3])->toBe(['type' => 'text', 'text' => t15cPrompt($video)->text])
            ->and($requests[0]->data()['response_format'])->toMatchArray(['aspect_ratio' => '16:9', 'image_size' => '1K'])
            // The ledger holds the tokens of the answer, not the estimate.
            ->and(CostLedger::query()->where('pipeline_step_id', $step->getKey())->where('units', 3_700)->exists())->toBeTrue();
    });

    it('keeps the text-only request for the art without character', function (): void {
        Bus::fake();
        VisualFakes::fakeApi();

        t15cRunArt(app(ThumbnailProduction::class)->start(t15cVideo(null)));

        expect(VisualFakes::requests()[0]->data()['input'])->toBe(T15C_PLAIN_PROMPT);
    });

    it('creates the thumbnail step as before', function (): void {
        Bus::fake();
        $video = t15cVideo(t15cReady());

        app(ThumbnailProduction::class)->start($video);

        expect(PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Thumbnail)->count())->toBe(1);
    });
});

describe('«Produzir» modal', function (): void {
    function t15cModal(?Character $character): string
    {
        config()->set('services.elevenlabs.key', 'sk_test_t15c');
        AudioFakes::price();
        MusicFakes::price();
        AudioFakes::fakeApi();

        return (string) ProduceAction::summary(app(VideoProduction::class)->plan(ClipFakes::revision($character)));
    }

    it('says the thumbnail art is made with the character', function (): void {
        $html = t15cModal(t15cReady());

        expect($html)->toContain('Arte da thumbnail (3 layouts, decisão 99)')
            ->and($html)->toContain('1 (com o personagem Professor Cogwick), US$ 0,0439');
    });

    it('says it too when the art is reused from another video of the channel', function (): void {
        Bus::fake();
        VisualFakes::fakeApi();
        $character = t15cReady();
        $revision = ClipFakes::revision($character);
        config()->set('services.elevenlabs.key', 'sk_test_t15c');
        AudioFakes::price();
        MusicFakes::price();
        AudioFakes::fakeApi();
        VisualFakes::fakeApi();
        t15cRunArt(app(ThumbnailProduction::class)->start(VisualFakes::video($revision)));

        $html = (string) ProduceAction::summary(app(VideoProduction::class)->plan($revision));

        expect($html)->toContain('1 (com o personagem Professor Cogwick), reaproveitada de outro vídeo do canal (sem custo)');
    });

    it('keeps the old wording without a ready reference character', function (): void {
        $html = t15cModal(null);

        expect($html)->toContain('Arte da thumbnail (3 layouts, decisão 99)')
            ->and($html)->not->toContain('com o personagem')
            ->and($html)->toContain('1, US$ 0,0406');
    });

    it('escapes the character name in the modal', function (): void {
        $html = t15cModal(CharacterFixtures::readyReferenceCharacter(['name' => 'Dr. <b>X</b>']));

        expect($html)->toContain('com o personagem Dr. &lt;b&gt;X&lt;/b&gt;')
            ->and($html)->not->toContain('<b>X</b>');
    });
});

/**
 * A noisy PNG (1700×960): big as a PNG and clearly smaller as a downscaled JPEG, unlike the flat fixtures.
 */
function t15dNoisePng(int $seed): string
{
    mt_srand($seed);
    $image = imagecreatetruecolor(1_700, 960);

    for ($y = 0; $y < 960; $y++) {
        for ($x = 0; $x < 1_700; $x++) {
            imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
        }
    }

    ob_start();
    imagepng($image, null, 1);

    return (string) ob_get_clean();
}

/**
 * A ready character whose sheet, 16:9 portrait and set are large noisy PNGs, each with its own bytes.
 *
 * @return array{0: Character, 1: list<int>} the character and the byte size of its three approved images
 */
function t15dBigCharacter(): array
{
    $character = CharacterFixtures::readyReferenceCharacter(['name' => 'Professor Cogwick']);
    $images = app(CharacterImages::class);

    foreach ([[CharacterImageRole::Sheet, 61], [CharacterImageRole::PortraitWide, 62], [CharacterImageRole::Set, 63]] as [$role, $seed]) {
        $images->approve($images->add($character, $role, t15dNoisePng($seed), 'grande '.$seed));
    }

    $character->refresh();
    $disk = Storage::disk('local');

    return [$character, array_map(
        static fn (CharacterImageRole $role): int => strlen((string) $disk->get((string) $character->approvedImage($role)?->path)),
        [CharacterImageRole::Sheet, CharacterImageRole::PortraitWide, CharacterImageRole::Set],
    )];
}

/**
 * @return list<array{mime_type: string, data: string}>
 */
function t15dSentImages(): array
{
    return array_slice(VisualFakes::requests()[0]->data()['input'], 0, 3);
}

describe('T15d M1 — request size with several references', function (): void {
    it('downscales every reference when the sum is over the total budget, even those under the per-image limit', function (): void {
        Bus::fake();
        VisualFakes::fakeApi();
        [$character, $sizes] = t15dBigCharacter();
        // Each image is under the per-image limit; together they are over the total budget.
        config()->set('pipeline.visuals.max_reference_image_bytes', max($sizes) + 1);
        config()->set('pipeline.visuals.max_reference_total_bytes', array_sum($sizes) - 1);

        t15cRunArt($step = app(ThumbnailProduction::class)->start(t15cVideo($character)));

        expect($step->refresh()->error)->toBeNull();

        $sent = t15dSentImages();

        expect($sent)->toHaveCount(3);

        foreach ($sent as $image) {
            $size = getimagesizefromstring(base64_decode($image['data']));

            expect($image['mime_type'])->toBe('image/jpeg')
                ->and(max($size[0] ?? 0, $size[1] ?? 0))->toBe(ReferenceImageFitter::LONGEST_SIDE);
        }
    });

    it('sends the bytes unchanged when the total is within the budget', function (): void {
        Bus::fake();
        VisualFakes::fakeApi();
        [$character, $sizes] = t15dBigCharacter();
        config()->set('pipeline.visuals.max_reference_image_bytes', max($sizes) + 1);
        config()->set('pipeline.visuals.max_reference_total_bytes', array_sum($sizes));
        $disk = Storage::disk('local');

        t15cRunArt(app(ThumbnailProduction::class)->start(t15cVideo($character)));

        $sent = t15dSentImages();

        expect(array_column($sent, 'mime_type'))->toBe(['image/png', 'image/png', 'image/png'])
            ->and(base64_decode($sent[0]['data']))->toBe($disk->get((string) $character->approvedImage(CharacterImageRole::Sheet)?->path))
            ->and(base64_decode($sent[1]['data']))->toBe($disk->get((string) $character->approvedImage(CharacterImageRole::PortraitWide)?->path))
            ->and(base64_decode($sent[2]['data']))->toBe($disk->get((string) $character->approvedImage(CharacterImageRole::Set)?->path));
    });

    it('fails with a pt_BR reason, without calling Gemini, when the references are still over the budget after the downscale', function (): void {
        Bus::fake();
        VisualFakes::fakeApi();
        [$character] = t15dBigCharacter();
        config()->set('pipeline.visuals.max_reference_total_bytes', 1);

        $step = app(ThumbnailProduction::class)->start(t15cVideo($character));
        t15cRunArt($step);
        $step->refresh();

        expect($step->status)->toBe(PipelineStepStatus::Failed)
            ->and($step->error)->toContain('As imagens de referência')
            ->and($step->error)->toContain('«'.CharacterImageRole::Sheet->label().'»')
            ->and($step->error)->toContain('«'.CharacterImageRole::PortraitWide->label().'»')
            ->and($step->error)->toContain('«'.CharacterImageRole::Set->label().'»')
            ->and($step->error)->toContain('acima do limite');

        Http::assertNothingSent();
        expect(CostLedger::query()->where('pipeline_step_id', $step->getKey())->count())->toBe(0);
    });

    it('sends a thumbnail sheet above the per-image limit as a downscaled JPEG, and the small ones untouched', function (): void {
        Bus::fake();
        VisualFakes::fakeApi();
        $character = t15cReady();
        t15cAddPortrait($character);
        $images = app(CharacterImages::class);
        $big = CharacterFixtures::png(3_000, 1_688, 71);
        $images->approve($images->add($character, CharacterImageRole::Sheet, $big, 'folha grande'));
        $character->refresh();
        $small = (string) Storage::disk('local')->get((string) $character->approvedImage(CharacterImageRole::Set)?->path);
        config()->set('pipeline.visuals.max_reference_image_bytes', strlen($big) - 1);
        expect(strlen($small))->toBeLessThan(strlen($big) - 1);

        t15cRunArt(app(ThumbnailProduction::class)->start(t15cVideo($character)));

        $sent = t15dSentImages();
        $size = getimagesizefromstring(base64_decode($sent[0]['data']));

        expect($sent[0]['mime_type'])->toBe('image/jpeg')
            ->and($size[0] ?? null)->toBe(ReferenceImageFitter::LONGEST_SIDE)
            ->and($sent[1]['mime_type'])->toBe('image/png')
            ->and($sent[2]['mime_type'])->toBe('image/png')
            ->and(base64_decode($sent[2]['data']))->toBe($small);
    });

    it('puts the total budget in the downscale parameters and so in the hash of prompts with references only', function (): void {
        $withReferences = t15cVideo(t15cReady());
        $plain = t15cVideo(null);
        $hashWith = t15cPrompt($withReferences)->inputHash();
        $hashPlain = t15cPrompt($plain)->inputHash();

        expect(ReferenceImageFitter::parameters())->toBe([
            'max_bytes' => ReferenceImageFitter::DEFAULT_MAX_BYTES,
            'max_total_bytes' => 12_582_912,
            'longest_side' => ReferenceImageFitter::LONGEST_SIDE,
            'quality' => ReferenceImageFitter::QUALITY,
        ]);

        config()->set('pipeline.visuals.max_reference_total_bytes', 8 * 1_048_576);

        expect(t15cPrompt($withReferences)->inputHash())->not->toBe($hashWith)
            // Without references nothing changes: the golden value of the plain art.
            ->and(t15cPrompt($plain)->inputHash())->toBe($hashPlain);
    });

    it('does not use the total budget for a scene or a thumbnail without references (golden hashes)', function (): void {
        config()->set('pipeline.visuals.model', 'gemini-nano-banana-2.1');
        config()->set('pipeline.visuals.image_size', '1K');
        config()->set('pipeline.visuals.thinking_level', 'minimal');
        config()->set('pipeline.visuals.max_reference_total_bytes', 1_000);
        $channel = Channel::factory()->make(['style' => ['visual' => ['image_style' => 'bold flat vector art']], 'character_id' => null]);
        $channel->forceFill(['id' => '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b']);
        $prompt = (new ThumbnailScript($channel, 'Why elevators almost never fall', 'How elevators work', 'Snapped cable over an elevator car', 'CABLE SNAPS?'))->prompt();

        expect($prompt->inputHash())->toBe('3e6985c953520efab647e9516729cc05905e805bbfef5cea2e138abc01aa3245');
    });
});
