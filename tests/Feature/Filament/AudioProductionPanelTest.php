<?php

declare(strict_types=1);

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Audio\ScenePlan;
use App\Domain\Costs\CostMath;
use App\Domain\Production\VideoProduction;
use App\Enums\AssetType;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Events\VideoAudioCompleted;
use App\Filament\Resources\Channels\Pages\CreateChannel;
use App\Filament\Resources\Channels\Pages\EditChannel;
use App\Filament\Resources\Scripts\Pages\ViewScript;
use App\Filament\Resources\Videos\Pages\ListVideos;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Filament\Resources\Videos\RelationManagers\StepsRelationManager;
use App\Filament\Resources\Videos\VideoResource;
use App\Filament\Resources\Voices\Pages\CreateVoice;
use App\Filament\Resources\Voices\Pages\EditVoice;
use App\Filament\Widgets\ElevenLabsCreditsWidget;
use App\Models\Asset;
use App\Models\BudgetApproval;
use App\Models\Channel;
use App\Models\CostLedger;
use App\Models\PipelineStep;
use App\Models\ProviderPrice;
use App\Models\ProviderQuotaApproval;
use App\Models\ScriptRevision;
use App\Models\User;
use App\Models\Video;
use App\Models\Voice;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\AudioFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    Event::fake([VideoAudioCompleted::class]);
    config()->set('services.elevenlabs.key', 'sk_test_panel');
    // «Produzir» also needs the Gemini key: the example has an image scene (s005, stock).
    config()->set('services.gemini.key', 'AIza-test-panel');
    AudioFakes::price();
    // A Pro account by default («Produzir» reads the plan); tests call fakeApi() again to change the answers.
    AudioFakes::fakeApi();
    $this->actingAs(User::factory()->create());
});

function scriptPage(ScriptRevision $revision): Testable
{
    return Livewire::test(ViewScript::class, ['record' => $revision->script_id]);
}

function producedVideo(?ScriptRevision $revision = null): Video
{
    AudioFakes::fakeApi();

    return app(AudioProduction::class)->start($revision ?? AudioFakes::revision())->refresh();
}

describe('«Produzir» on the script page', function (): void {
    it('is enabled for a real voice with the key set', function (): void {
        scriptPage(AudioFakes::revision())->assertActionVisible('produce')->assertActionEnabled('produce');
    });

    it('is disabled, with the reason, in each blocking case', function (Closure $break, string $reason): void {
        $revision = AudioFakes::revision();
        $break($revision);

        scriptPage($revision)->assertActionDisabled('produce');
        expect(app(AudioProduction::class)->blockers($revision))->toContain($reason);
    })->with([
        'channel deleted' => [
            fn (ScriptRevision $revision) => Channel::query()->findOrFail($revision->script->channel_id)->delete(),
            'O canal deste roteiro foi excluído: restaure-o em Canais.',
        ],
        'voice deleted' => [
            fn (ScriptRevision $revision) => Channel::query()->findOrFail($revision->script->channel_id)->voice?->delete(),
            'A voz do canal foi excluída: restaure-a em Vozes ou escolha outra voz no canal.',
        ],
        'no API key' => [
            fn () => config()->set('services.elevenlabs.key', null),
            'ELEVENLABS_API_KEY não está configurada no .env.',
        ],
        'demo voice' => [
            fn (ScriptRevision $revision) => Channel::query()->findOrFail($revision->script->channel_id)->voice?->update(['provider_voice_id' => 'demo-voice-id']),
            'A voz do canal é a de demonstração («demo-voice-id»): cadastre o voice_id real da ElevenLabs em Vozes.',
        ],
    ]);

    it('shows what will be sent and spent in the confirmation', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 1_234)));
        $revision = AudioFakes::revision('eleven_v3');
        $plan = app(AudioProduction::class)->plan($revision);
        $characters = $plan->characters;

        // eleven_v3 sends the delivery tag of s001, billed like the narration.
        $narrations = array_column($revision->payload['scenes'], 'narration');
        $perScene = array_map(fn (ScenePlan $scene): string => CostMath::cost((string) $scene->credits, '0.165', 1000), $plan->scenes);
        expect($characters)->toBe(array_sum(array_map('mb_strlen', $narrations)) + mb_strlen('[curious, slightly playful] '))
            ->and($plan->credits)->toBe($characters)
            // The total is the sum of the step estimates (each rounded to 4 decimals).
            ->and($plan->estimatedCostUsd)->toBe(CostMath::add(...$perScene));

        scriptPage($revision)
            ->mountAction('produce')
            ->assertMountedActionModalSee('6 (0 com áudio reaproveitado, sem custo)')
            ->assertMountedActionModalSee(number_format($characters, 0, ',', '.'))
            ->assertMountedActionModalSee('US$ '.str_replace('.', ',', (string) $plan->estimatedCostUsd))
            ->assertMountedActionModalSee('Orçamento do canal (Longo)')
            ->assertMountedActionModalSee('US$ 20,00')
            ->assertMountedActionModalSee('1.234 usados de 600.000 · renova em 31/12/2026 21:00 (horário de São Paulo)')
            ->assertMountedActionModalDontSee('Atenção:');
    });

    it('says "indisponível" when the account cannot be read and warns about a video in production', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(['detail' => 'down'], 503));
        $revision = AudioFakes::revision();
        Bus::fake();
        app(AudioProduction::class)->start($revision);

        scriptPage($revision)
            ->mountAction('produce')
            ->assertMountedActionModalSee('indisponível')
            ->assertMountedActionModalSee('Atenção: 1 vídeo(s) desta revisão ainda está(ão) em produção ou pausado(s).');
    });

    it('shows the reused scenes at no cost', function (): void {
        $revision = AudioFakes::revision();
        producedVideo($revision);

        scriptPage($revision)
            ->mountAction('produce')
            ->assertMountedActionModalSee('6 (6 com áudio reaproveitado, sem custo)')
            ->assertMountedActionModalSee('US$ 0,0000');
    });

    it('warns when there is no price to estimate with', function (): void {
        AudioFakes::fakeApi();
        ProviderPrice::query()->each(fn (ProviderPrice $price): ?bool => $price->delete());

        scriptPage(AudioFakes::revision())
            ->mountAction('produce')
            ->assertMountedActionModalSee('Sem preço vigente elevenlabs/tts-credit: cadastre-o em Preços');
    });

    it('creates the video and goes to its page', function (): void {
        Bus::fake();
        AudioFakes::fakeApi();
        $revision = AudioFakes::revision();

        scriptPage($revision)->callAction('produce');

        $video = Video::query()->sole();
        expect($video->script_revision_id)->toBe($revision->getKey())
            ->and($video->status)->toBe(VideoStatus::Producing);

        scriptPage($revision)->callAction('produce')->assertRedirect(VideoResource::getUrl('view', ['record' => Video::query()->latest('id')->first()]));
    });
});

describe('videos resource', function (): void {
    it('lists videos with title, status, duration and costs, filtered by status and channel', function (): void {
        $done = producedVideo();
        Bus::fake();
        $other = app(AudioProduction::class)->start(AudioFakes::revision());
        $real = CostLedger::query()->where('video_id', $done->getKey())->sum('cost_usd');

        Livewire::test(ListVideos::class)
            ->assertCanSeeTableRecords([$done, $other])
            ->assertSee('Why elevators almost never fall')
            ->assertSee('Em produção')
            ->assertSee('0:06')
            ->assertSee('US$ '.str_replace('.', ',', (string) $real))
            ->filterTable('status', VideoStatus::Producing->value)
            ->assertCanSeeTableRecords([$done, $other])
            ->filterTable('status', VideoStatus::PausedBudget->value)
            ->assertCanNotSeeTableRecords([$done, $other])
            ->resetTableFilters()
            ->filterTable('channel', $other->resolveChannel()->getKey())
            ->assertCanSeeTableRecords([$other])
            ->assertCanNotSeeTableRecords([$done]);

        expect(VideoResource::getNavigationGroup())->toBe('Produção')
            ->and(VideoResource::canCreate())->toBeFalse()
            ->and(VideoResource::canEdit($done))->toBeFalse()
            ->and(VideoResource::canDelete($done))->toBeFalse();
    });

    it('shows budget, credits, steps with players and the full narration', function (): void {
        $video = producedVideo();
        $narration = app(NarrationAssembler::class)->narration($video);
        $s001 = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's001')->sole();

        $this->get(VideoResource::getUrl('view', ['record' => $video]))
            ->assertOk()
            ->assertSee('Orçamento')
            ->assertSee('(orçamento do canal)')
            ->assertSee('1.000 de 600.000')
            ->assertSee(route('filament.admin.media.asset', ['asset' => $narration?->getKey()]), escape: false)
            ->assertDontSee('audio/'.$s001->input_hash);

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->assertCanSeeTableRecords(PipelineStep::query()->where('video_id', $video->getKey())->get())
            ->assertSeeHtml('<audio controls preload="none"')
            ->assertSee(route('filament.admin.media.asset', ['asset' => $s001->getKey()]), escape: false)
            ->assertSee('0,5 s')
            ->assertSee('Concluída')
            ->assertActionVisible(TestAction::make('redoAudio')->table(PipelineStep::query()->where('scene_key', 's001')->sole()))
            ->assertActionHidden(TestAction::make('retryStep')->table(PipelineStep::query()->where('scene_key', 's001')->sole()));
    });

    it('approves a new limit from the page and resumes the scenes', function (): void {
        $video = producedVideo(AudioFakes::revision(channel: ['budget_long_usd' => '0.05']));
        expect($video->status)->toBe(VideoStatus::PausedBudget);
        $suggested = app(VideoProduction::class)->suggestedLimit($video);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionVisible('approveBudget')
            ->assertActionHidden('approveCredits')
            ->mountAction('approveBudget')
            ->assertSchemaStateSet(['limit_usd' => $suggested])
            ->setActionData(['limit_usd' => '0.01'])
            ->callMountedAction()
            ->assertHasActionErrors(['limit_usd'])
            ->setActionData(['limit_usd' => $suggested, 'note' => 'vale a pena'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Novo teto aprovado: US$ '.str_replace('.', ',', $suggested));

        expect($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(PipelineStep::query()->where('video_id', $video->getKey())->where('step', 'audio')->pluck('status')->unique()->all())
            ->toBe([PipelineStepStatus::Done])
            ->and(BudgetApproval::query()->sole()->note)->toBe('vale a pena');
    });

    it('releases extra credits from the page and resumes the scenes', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950)));
        $video = app(AudioProduction::class)->start(AudioFakes::revision())->refresh();
        $shortfall = app(VideoProduction::class)->quotaNeed($video)->shortfall();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionHidden('approveBudget')
            ->assertActionVisible('approveCredits')
            ->assertActionEnabled('approveCredits')
            ->mountAction('approveCredits')
            ->assertSchemaStateSet(['extra_credits' => $shortfall])
            ->setActionData(['extra_credits' => $shortfall - 1])
            ->callMountedAction()
            ->assertHasActionErrors(['extra_credits'])
            ->setActionData(['extra_credits' => $shortfall])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        expect(ProviderQuotaApproval::query()->sole()->extra_units)->toBe($shortfall)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);
    });

    it('disables «Liberar créditos extras» when the cycle is unknown', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950, resetUnix: null)));
        $video = app(AudioProduction::class)->start(AudioFakes::revision());

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionVisible('approveCredits')
            ->assertActionDisabled('approveCredits');
    });

    it('redoes a scene and retries a failed one from the steps table', function (): void {
        $video = producedVideo();
        $s002 = PipelineStep::query()->where('video_id', $video->getKey())->where('scene_key', 's002')->sole();
        $s003 = PipelineStep::query()->where('video_id', $video->getKey())->where('scene_key', 's003')->sole();
        $s003->forceFill(['status' => PipelineStepStatus::Failed, 'error' => 'Falhou.'])->save();

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->assertActionVisible(TestAction::make('retryStep')->table($s003))
            ->assertActionHidden(TestAction::make('redoAudio')->table($s003))
            ->mountAction(TestAction::make('redoAudio')->table($s002))
            ->assertMountedActionModalSee('Custo estimado: US$')
            ->callMountedAction()
            ->callAction(TestAction::make('retryStep')->table($s003));

        expect(AudioFakes::ttsRequests())->toHaveCount(7)
            ->and($s002->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($s003->refresh()->status)->toBe(PipelineStepStatus::Done)
            ->and($s003->error)->toBeNull();
    });
});

describe('audio streaming route', function (): void {
    it('requires the panel login', function (): void {
        $video = producedVideo();
        $asset = app(NarrationAssembler::class)->narration($video);
        auth()->logout();

        $this->get(route('filament.admin.media.asset', ['asset' => $asset?->getKey()]))->assertRedirect();
    });

    it('streams the WAV, with Range support', function (): void {
        $video = producedVideo();
        $asset = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's001')->sole();
        $url = route('filament.admin.media.asset', ['asset' => $asset->getKey()]);
        $size = Storage::disk('local')->size($asset->path);

        expect($url)->toEndWith('/admin/media/assets/'.$asset->getKey());

        $this->get($url)->assertOk()->assertHeader('Content-Type', 'audio/wav')->assertHeader('Accept-Ranges', 'bytes');

        $this->get($url, ['Range' => 'bytes=0-99'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', "bytes 0-99/{$size}")
            ->assertHeader('Content-Length', '100');
    });

    it('answers 404 for a non-audio asset, a missing file or an unknown id', function (): void {
        $video = producedVideo();
        $alignment = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Alignment)->firstOrFail();
        $audio = Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's002')->sole();
        Storage::disk('local')->delete($audio->path);

        $this->get(route('filament.admin.media.asset', ['asset' => $alignment->getKey()]))->assertNotFound();
        $this->get(route('filament.admin.media.asset', ['asset' => $audio->getKey()]))->assertNotFound();
        $this->get(route('filament.admin.media.asset', ['asset' => '019af3c2-7b1c-7d2e-8f3a-000000000000']))->assertNotFound();
    });
});

describe('«Créditos ElevenLabs» widget', function (): void {
    it('is on the dashboard', function (): void {
        expect(Filament\Facades\Filament::getPanel('admin')->getWidgets())->toContain(ElevenLabsCreditsWidget::class);
    });

    it('shows the account credits, the extras of the cycle and the cost of the month', function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-12-20 12:00:00', 'UTC'));
        $video = producedVideo();
        $month = CostLedger::query()->sum('cost_usd');
        // Last month in São Paulo (30/11 22:00 there): not counted.
        CostLedger::factory()->create(['provider' => 'elevenlabs', 'cost_usd' => '5.0000', 'created_at' => '2026-12-01 01:00:00']);
        ProviderQuotaApproval::factory()->create(['provider' => 'elevenlabs', 'cycle_resets_at' => CarbonImmutable::createFromTimestampUTC(AudioFakes::RESET_UNIX), 'extra_units' => 2_500]);

        Livewire::test(ElevenLabsCreditsWidget::class)
            ->assertSee('Créditos ElevenLabs')
            ->assertSee('1.000 de 600.000')
            ->assertSee('31/12/2026 21:00')
            ->assertSee('2.500')
            ->assertSee('US$ '.str_replace('.', ',', (string) $month));

        expect($video)->not->toBeNull();
    });

    it('says "indisponível" when the account cannot be read', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(['detail' => 'down'], 500));

        Livewire::test(ElevenLabsCreditsWidget::class)->assertSee('indisponível');
    });

    it('caches the reading for 5 minutes', function (): void {
        AudioFakes::fakeApi();

        Livewire::test(ElevenLabsCreditsWidget::class);
        Livewire::test(ElevenLabsCreditsWidget::class);
        $this->travel(301)->seconds();
        Livewire::test(ElevenLabsCreditsWidget::class);

        Http::assertSentCount(2);
    });
});

describe('channel form «Áudio»', function (): void {
    it('saves the audio fields inside style, keeping the other keys', function (): void {
        $channel = Channel::factory()->create(['style' => ['colors' => ['primary' => '#000000'], 'audio' => ['custom' => 'kept']]]);

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->assertSchemaStateSet([
                'audio_style.pause_between_scenes_ms' => 300,
                'audio_style.pause_section_change_ms' => 700,
            ])
            ->assertFormFieldDoesNotExist('audio_style.burn_captions_long')
            ->assertDontSee('Queimar legendas')
            ->fillForm([
                'audio_style.pause_between_scenes_ms' => 250,
                'audio_style.pause_section_change_ms' => 1200,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $channel->refresh();
        expect($channel->style)->toBeJsonEquivalentTo([
            'colors' => ['primary' => '#000000'],
            'audio' => ['custom' => 'kept', 'pause_between_scenes_ms' => 250, 'pause_section_change_ms' => 1200],
        ])
            ->and($channel->audioStyle()->pauseSectionChangeMs)->toBe(1200);

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->assertSchemaStateSet(['audio_style.pause_between_scenes_ms' => 250]);
    });

    it('keeps an old burn_captions_long key in style without using it (decision 82)', function (): void {
        $channel = Channel::factory()->create(['style' => ['audio' => ['burn_captions_long' => true]]]);

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($channel->refresh()->style['audio'] ?? null)->toBeJsonEquivalentTo([
            'burn_captions_long' => true, 'pause_between_scenes_ms' => 300, 'pause_section_change_ms' => 700,
        ]);
    });

    it('validates the pauses from 0 to 5000 ms', function (mixed $value): void {
        $channel = Channel::factory()->create();

        Livewire::test(EditChannel::class, ['record' => $channel->getRouteKey()])
            ->fillForm(['audio_style.pause_between_scenes_ms' => $value])
            ->call('save')
            ->assertHasFormErrors(['audio_style.pause_between_scenes_ms']);
    })->with([-1, 5001, 'abc', 1.5]);

    it('creates a channel with the default audio settings', function (): void {
        $voice = Voice::factory()->create();

        Livewire::test(CreateChannel::class)
            ->assertSchemaStateSet(['audio_style.pause_between_scenes_ms' => 300, 'audio_style.pause_section_change_ms' => 700])
            ->fillForm([
                'name' => 'Canal Novo', 'slug' => 'canal-novo', 'language' => 'en-US', 'voice_id' => $voice->getKey(),
                'default_renderer' => 'hyperframes', 'budget_long_usd' => '20', 'budget_short_usd' => '1',
                'bible' => 'Bíblia.', 'style' => '{"logo": null}', 'audio_style.pause_section_change_ms' => 900,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        expect(Channel::query()->where('slug', 'canal-novo')->sole()->style)->toBeJsonEquivalentTo([
            'logo' => null,
            'audio' => ['pause_between_scenes_ms' => 300, 'pause_section_change_ms' => 900],
        ]);
    });
});

describe('voice form model', function (): void {
    it('offers the configured models plus the current value', function (): void {
        $voice = Voice::factory()->create(['model_id' => 'eleven_legacy_v1']);

        Livewire::test(EditVoice::class, ['record' => $voice->getRouteKey()])
            ->assertFormFieldExists('model_id', fn ($field): bool => array_keys($field->getOptions()) === [
                'eleven_v3', 'eleven_v4', 'eleven_multilingual_v2', 'eleven_flash_v2_5', 'eleven_legacy_v1',
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->fillForm(['model_id' => 'eleven_v4'])
            ->call('save')
            ->assertHasNoFormErrors();

        expect($voice->refresh()->model_id)->toBe('eleven_v4');
    });

    it('refuses a model that is not offered', function (): void {
        Livewire::test(CreateVoice::class)
            ->fillForm(['name' => 'Nova', 'provider' => 'elevenlabs', 'provider_voice_id' => 'abc', 'model_id' => 'made_up', 'language' => 'en-US'])
            ->call('create')
            ->assertHasFormErrors(['model_id']);
    });
});
