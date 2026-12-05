<?php

declare(strict_types=1);

use App\Domain\Audio\AudioProduction;
use App\Domain\Audio\AudioStepMarkers;
use App\Domain\Audio\ElevenLabs\ElevenLabsAccount;
use App\Domain\Audio\NarrationAssembler;
use App\Domain\Production\VideoProduction;
use App\Enums\PipelineStepStatus;
use App\Enums\VideoStatus;
use App\Events\VideoAudioCompleted;
use App\Filament\Resources\Scripts\Pages\ViewScript;
use App\Filament\Resources\Videos\Pages\ViewVideo;
use App\Filament\Resources\Videos\RelationManagers\StepsRelationManager;
use App\Filament\Resources\Videos\VideoResource;
use App\Models\BudgetApproval;
use App\Models\Channel;
use App\Models\PipelineStep;
use App\Models\ProviderQuotaApproval;
use App\Models\User;
use App\Models\Video;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AudioFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    Event::fake([VideoAudioCompleted::class]);
    config()->set('services.elevenlabs.key', 'sk_test_panel_fixes');
    // «Produzir» also needs the Gemini key: the example has an image scene (s005, stock).
    config()->set('services.gemini.key', 'AIza-test-panel-fixes');
    AudioFakes::price();
    AudioFakes::fakeApi();
    $this->actingAs(User::factory()->create());
});

/**
 * A new page request: the panel's subscription memo lives for one request only.
 */
function newRequest(): void
{
    app()->forgetScopedInstances();
}

describe('«Retomar» (M3)', function (): void {
    it('is shown only while a scene is paused, and resumes when the gates pass now', function (): void {
        $video = app(AudioProduction::class)->start(AudioFakes::revision(channel: ['budget_long_usd' => '0.05']))->refresh();

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->assertActionVisible('resume')
            ->callAction('resume')
            ->assertNotified('Ainda não dá para retomar');

        expect($video->refresh()->status)->toBe(VideoStatus::PausedBudget);

        Channel::query()->findOrFail($video->resolveChannel()->getKey())->update(['budget_long_usd' => '20.00']);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->callAction('resume')
            ->assertNotified('Vídeo retomado');

        expect($video->refresh()->status)->toBe(VideoStatus::Producing)
            ->and(BudgetApproval::query()->count())->toBe(0);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])->assertActionHidden('resume');
    });
});

describe('approvals (M4)', function (): void {
    it('writes one approval when the form is submitted from two open pages', function (): void {
        $video = app(AudioProduction::class)->start(AudioFakes::revision(channel: ['budget_long_usd' => '0.05']))->refresh();
        $limit = app(VideoProduction::class)->suggestedLimit($video);

        $second = Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->mountAction('approveBudget')
            ->setActionData(['limit_usd' => $limit]);

        Livewire::test(ViewVideo::class, ['record' => $video->getKey()])
            ->callAction('approveBudget', ['limit_usd' => $limit])
            ->assertHasNoActionErrors();

        // Filament checks the action again on submit (hidden now); two submits that both pass that check are
        // serialised by the approval lock and re-checked inside it (domain tests).
        $second->callMountedAction();

        expect(BudgetApproval::query()->count())->toBe(1)
            ->and($video->refresh()->status)->toBe(VideoStatus::Producing);
    });

    it('says «Já aprovado» and resumes when the extras approved for another video already cover this one', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(AudioFakes::subscription(used: 599_950)));
        $first = app(AudioProduction::class)->start(AudioFakes::revision())->refresh();
        $second = app(AudioProduction::class)->start(AudioFakes::revision())->refresh();
        expect($second->status)->toBe(VideoStatus::PausedBudget);

        app(VideoProduction::class)->approveQuota($first, 1_000_000, User::factory()->create());
        newRequest();

        Livewire::test(ViewVideo::class, ['record' => $second->getKey()])
            ->callAction('approveCredits', ['extra_credits' => 1])
            ->assertNotified('Já aprovado');

        expect(ProviderQuotaApproval::query()->count())->toBe(1)
            ->and($second->refresh()->status)->toBe(VideoStatus::Producing);
    });
});

describe('ElevenLabs reads never block the panel (M6)', function (): void {
    it('makes one subscription call per page, with a 5 s timeout', function (): void {
        Bus::fake();
        $video = app(AudioProduction::class)->start(AudioFakes::revision());
        $timeouts = [];
        AudioFakes::fakeApi(subscription: function (Request $request, array $options) use (&$timeouts): mixed {
            $timeouts[] = $options['timeout'] ?? null;

            return Http::response(AudioFakes::subscription());
        });
        app(ElevenLabsAccount::class)->forget();
        newRequest();

        $this->get(VideoResource::getUrl('view', ['record' => $video]))->assertOk()->assertSee('1.000 de 600.000');

        expect($timeouts)->toBe([5]);
    });

    it('makes a bounded number of calls during an outage and shows «indisponível»', function (): void {
        Bus::fake();
        $video = app(AudioProduction::class)->start(AudioFakes::revision());
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response(['detail' => 'down'], 503));
        app(ElevenLabsAccount::class)->forget();
        $before = count(AudioFakes::subscriptionRequests());
        $url = VideoResource::getUrl('view', ['record' => $video]);

        newRequest();
        $this->get($url)->assertOk()->assertSee('indisponível');
        newRequest();
        $this->get($url)->assertOk();
        newRequest();
        Livewire::test(ViewVideo::class, ['record' => $video->getKey()]);

        // One call; the failure is remembered for 60 s.
        expect(count(AudioFakes::subscriptionRequests()) - $before)->toBe(1);

        $this->travel(61)->seconds();
        newRequest();
        $this->get($url)->assertOk();

        expect(count(AudioFakes::subscriptionRequests()) - $before)->toBe(2);
    });
});

describe('«Produzir» (L6, L7)', function (): void {
    it('is disabled below the Pro plan', function (): void {
        AudioFakes::fakeApi(subscription: fn (): mixed => Http::response([...AudioFakes::subscription(), 'tier' => 'free']));
        $revision = AudioFakes::revision();

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])->assertActionDisabled('produce');
    });

    it('answers a second click with a notification and no second video', function (): void {
        Bus::fake();
        $revision = AudioFakes::revision();
        $lock = Cache::lock(AudioProduction::produceLockKey($revision->getKey()), 30);
        $lock->get();

        Livewire::test(ViewScript::class, ['record' => $revision->script_id])
            ->callAction('produce')
            ->assertNotified('Não foi possível produzir');

        expect(Video::query()->count())->toBe(0);
        $lock->release();
    });

    it('answers «Refazer áudio» on a scene already queued with a notification', function (): void {
        Bus::fake();
        $video = app(AudioProduction::class)->start(AudioFakes::revision());
        $step = PipelineStep::query()->where('video_id', $video->getKey())->where('scene_key', 's001')->sole();
        $step->forceFill(['status' => PipelineStepStatus::Done])->save();

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->callAction(TestAction::make('redoAudio')->table($step))
            ->assertNotified('Áudio não refeito');

        app(AudioStepMarkers::class)->release($step->getKey());

        Livewire::test(StepsRelationManager::class, ['ownerRecord' => $video, 'pageClass' => ViewVideo::class])
            ->callAction(TestAction::make('redoAudio')->table($step))
            ->assertNotified('Áudio da cena s001 na fila');
    });
});

describe('completion problems (L3)', function (): void {
    it('shows the problem on the video page', function (): void {
        Bus::fake();
        $video = app(AudioProduction::class)->start(AudioFakes::revision());
        app(NarrationAssembler::class)->recordProblem($video, 'A narração completa não foi montada: <teste>.');

        $this->get(VideoResource::getUrl('view', ['record' => $video]))
            ->assertOk()
            ->assertSee('A narração completa não foi montada: &lt;teste&gt;.', escape: false);
    });
});
