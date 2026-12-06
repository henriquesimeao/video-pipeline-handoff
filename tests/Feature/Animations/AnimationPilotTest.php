<?php

declare(strict_types=1);

use App\Domain\Animations\Claude\AnimationSettings;
use App\Domain\Animations\Claude\AnthropicClient;
use App\Domain\Animations\Claude\AnthropicFailure;
use App\Domain\Animations\Claude\AnthropicUsage;
use App\Domain\Animations\Pilot\AnimationPilot;
use App\Domain\Animations\Pilot\AnimationPilotException;
use App\Domain\Animations\Pilot\AnimationPromptBuilder;
use App\Domain\Animations\Pilot\AnimationScene;
use App\Domain\Animations\Pilot\AnimationSceneLoader;
use App\Domain\Animations\Pilot\GeneratedPage;
use App\Domain\Animations\Pilot\PilotInterrupted;
use App\Domain\Animations\Pilot\PilotRun;
use App\Domain\Costs\CostMath;
use App\Models\CostLedger;
use Carbon\CarbonInterval;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\AnthropicFakes;
use Tests\Support\PilotFakes;
use Tests\Support\RenderFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    PilotFakes::setUp();
    PilotFakes::prices();
    PilotFakes::fakeRenderer();
});

afterEach(function (): void {
    PilotFakes::tearDown();
});

function pilotScene(string $sceneId = 's003'): AnimationScene
{
    return app(AnimationSceneLoader::class)->load(PilotFakes::video(PilotFakes::generatedScene($sceneId)), $sceneId);
}

/**
 * @param  list<mixed>  $answers
 */
function runPilot(array $answers, ?AnimationScene $scene = null): array
{
    $client = AnthropicFakes::client($answers);
    app()->instance(AnthropicClient::class, $client);
    $lines = [];
    $run = app(AnimationPilot::class)->run($scene ?? pilotScene(), function (string $line) use (&$lines): void {
        $lines[] = $line;
    });

    return [$run, $client, $lines];
}

describe('AnimationPilot', function (): void {
    it('writes, lints, captures and renders a good page on the first call', function (): void {
        $scene = pilotScene();
        /** @var PilotRun $run */
        [$run, $client] = runPilot([AnthropicFakes::answer()], $scene);
        $attempt = $run->attempts[0];
        $dir = $attempt->compositionDir;
        $lint = PilotFakes::bodies('/lint');
        $snapshots = PilotFakes::bodies('/snapshots');
        $renders = PilotFakes::bodies('/renders');
        $duration = (float) $scene->durationSeconds;

        expect($run->succeeded())->toBeTrue()
            ->and($run->attempts)->toHaveCount(1)
            ->and($client->requests)->toHaveCount(1)
            ->and($client->requests[0]->model)->toBe('claude-opus-5-5')
            ->and($client->requests[0]->effort)->toBe('medium')
            ->and($client->requests[0]->maxTokens)->toBe(64_000)
            ->and($client->requests[0]->system)->toBe(app(AnimationPromptBuilder::class)->system())
            ->and($client->requests[0]->user)->toBe(app(AnimationPromptBuilder::class)->user($scene))
            // The folder: the page with the scene length, the guard and _shared, nothing else.
            ->and($dir)->toBe($run->runDir.'/1/composition')
            ->and(Storage::disk('local')->get($dir.'/index.html'))->toContain('data-duration="'.$scene->durationSeconds.'"')
            ->and(Storage::disk('local')->get($dir.'/guard.js'))->toBe(PilotFakes::GUARD)
            ->and(Storage::disk('local')->allFiles($dir))->toEqualCanonicalizing([$dir.'/index.html', $dir.'/guard.js', $dir.'/_shared/scene.css', $dir.'/_shared/scene.js'])
            ->and($lint)->toBe([['composition_dir' => $dir]])
            ->and($snapshots[0]['composition_dir'])->toBe($dir)
            ->and($snapshots[0]['output_dir'])->toBe($run->runDir.'/1/snapshots')
            ->and($snapshots[0]['at'])->toBe([round($duration * 0.1, 3), round($duration * 0.5, 3), round($duration * 0.9, 3)])
            ->and($snapshots[0]['variables'])->toBe($scene->variables)
            ->and($attempt->snapshots)->toHaveCount(3)
            ->and($renders)->toHaveCount(1)
            ->and($renders[0]['id'])->toMatch('/^pilot-s003-[a-z0-9]{6}-a1$/')
            ->and($renders[0]['composition_dir'])->toBe($dir)
            ->and($renders[0]['output'])->toBe($run->runDir.'/1/scene.mp4')
            ->and($renders[0]['fps'])->toBe(30)
            ->and($renders[0]['variables'])->toBe($scene->variables)
            ->and($attempt->render['ok'])->toBeTrue();
    });

    it('records the real usage of every call in the ledger, with the prices in force', function (): void {
        $scene = pilotScene();
        [$run] = runPilot([AnthropicFakes::response(AnthropicFakes::answer(), input: 5_000, output: 12_000)], $scene);
        $rows = CostLedger::query()->orderBy('units')->get();

        // 5 000 × 4 / 1M = 0.0200; 12 000 × 20 / 1M = 0.2400.
        expect($rows)->toHaveCount(2)
            ->and($rows->map(fn (CostLedger $row): array => [$row->provider, $row->operation, (string) $row->units, $row->unit_type, (string) $row->cost_usd, $row->pipeline_step_id])->all())->toBe([
                ['anthropic', 'animation', '5000.0000', 'tokens', '0.0200', null],
                ['anthropic', 'animation', '12000.0000', 'tokens', '0.2400', null],
            ])
            ->and($rows->pluck('video_id')->unique()->all())->toBe([$scene->video->getKey()])
            ->and($rows->pluck('channel_id')->unique()->all())->toBe([$scene->channel->getKey()])
            ->and($run->attempts[0]->costUsd)->toBe('0.2600')
            ->and($run->attempts[0]->ledgerIds)->toEqualCanonicalizing($rows->pluck('id')->all())
            ->and($run->costUsd())->toBe('0.2600');
    });

    it('sends lint errors back to Claude with the previous page, then renders the correction', function (): void {
        $calls = 0;
        PilotFakes::fakeRenderer(lint: function () use (&$calls): mixed {
            return ++$calls === 1
                ? Http::response(['ok' => false, 'errors' => [['rule' => 'timeline', 'message' => 'window.__timelines is never set', 'line' => 40]], 'warnings' => []])
                : Http::response(['ok' => true, 'errors' => [], 'warnings' => ['slow filter']]);
        });
        $first = AnthropicFakes::page(script: "tl.to('#dot', { opacity: 0.5 }, 1);");

        [$run, $client] = runPilot([AnthropicFakes::answer($first), AnthropicFakes::answer()]);
        $correction = $client->requests[1]->user;

        expect($run->succeeded())->toBeTrue()
            ->and($run->attempts)->toHaveCount(2)
            ->and($run->attempts[0]->errors)->toBe(['[timeline] line 40: window.__timelines is never set'])
            ->and($run->attempts[0]->render)->toBeNull()
            ->and($run->attempts[1]->kind)->toBe('correction')
            ->and($run->attempts[1]->lint['warnings'])->toBe([['rule' => 'lint', 'message' => 'slow filter']])
            ->and($correction)->toContain('rejected with these errors')
            ->and($correction)->toContain('- [timeline] line 40: window.__timelines is never set')
            ->and($correction)->toContain("```html\n".$first."\n```")
            ->and(PilotFakes::bodies('/snapshots'))->toHaveCount(1);
    });

    it('sends the render error of the page back to Claude', function (): void {
        $error = 'generated_animation page failed: window.__hf.buildReady["generated_animation"] rejected: Error: THREE is not defined';
        $failing = true;
        PilotFakes::fakeRenderer(renders: function (Request $request) use (&$failing, $error): mixed {
            $answer = ($failing ? PilotFakes::rendersFailing($error, ['line a', 'line b']) : PilotFakes::rendersDone())($request);
            if ($request->method() === 'GET') {
                $failing = false;
            }

            return $answer;
        });

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect($run->succeeded())->toBeTrue()
            ->and($run->attempts[0]->render['ok'])->toBeFalse()
            ->and($run->attempts[0]->errors)->toBe(["[render] {$error}\nline a\nline b"])
            ->and($client->requests[1]->user)->toContain('rejected: Error: THREE is not defined')
            ->and($run->attempts[1]->succeeded())->toBeTrue();
    });

    it('sends a stills failure of the page back to Claude', function (): void {
        $calls = 0;
        PilotFakes::fakeRenderer(snapshots: function (Request $request) use (&$calls): mixed {
            if (++$calls === 1) {
                return Http::response(['error' => ['code' => 'snapshot_failed', 'message' => 'page error: guard blocked fetch', 'log_tail' => ['console: blocked']]], 500);
            }

            return Http::response(['paths' => []]);
        });

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect($run->attempts[0]->errors[0])->toBe("[snapshots] snapshot_failed: page error: guard blocked fetch\nconsole: blocked")
            ->and($client->requests[1]->user)->toContain('guard blocked fetch')
            ->and($run->succeeded())->toBeTrue();
    });

    it('checks the page shape before the renderer and fails after the last attempt', function (): void {
        $bad = str_replace(GeneratedPage::GUARD_SCRIPT, '', AnthropicFakes::page());

        [$run, $client] = runPilot([AnthropicFakes::answer($bad), AnthropicFakes::answer($bad), 'no code block at all']);

        expect($run->succeeded())->toBeFalse()
            ->and($run->stopped)->toBeNull()
            ->and($client->requests)->toHaveCount(3)
            ->and($run->attempts[0]->staticErrors[0]['rule'])->toBe('guard_script')
            ->and($run->attempts[2]->staticErrors[0]['rule'])->toBe('html_block')
            ->and(pilotRequestsTo('/lint'))->toBe(0)
            ->and(pilotRequestsTo('/renders'))->toBe(0)
            ->and(CostLedger::query()->count())->toBe(6);
    });

    it('stops at a refusal and still records the billed tokens', function (): void {
        [$run, $client] = runPilot([AnthropicFailure::refusal(new AnthropicUsage(3_000, 50))]);

        expect($run->succeeded())->toBeFalse()
            ->and($client->requests)->toHaveCount(1)
            ->and($run->stopped)->toContain('O Claude recusou o pedido')
            ->and($run->attempts[0]->stopReason)->toBe('refusal')
            ->and($run->attempts[0]->usage?->inputTokens)->toBe(3_000)
            ->and(CostLedger::query()->count())->toBe(2);
    });

    it('asks again after an answer cut at max_tokens, without a previous page and without the same request', function (): void {
        [$run, $client] = runPilot([AnthropicFailure::maxTokens(new AnthropicUsage(3_000, 64_000), 64_000), AnthropicFakes::answer()]);
        $correction = $client->requests[1]->user;

        expect($run->succeeded())->toBeTrue()
            ->and($client->requests)->toHaveCount(2)
            ->and($correction)->not->toBe($client->requests[0]->user)
            ->and($correction)->toStartWith($client->requests[0]->user)
            ->and($correction)->toContain('ran out of output before the page was complete')
            ->and($correction)->toContain('Think briefly, then write the complete page directly: at most 25 KB.')
            ->and($correction)->toContain('Use a simpler scene if needed')
            ->and($correction)->not->toContain('Your previous answer for this scene failed')
            ->and($correction)->not->toContain('Write the page again from scratch')
            ->and(CostLedger::query()->count())->toBe(4);
    });

    it('treats an answer cut at the context window like a cut at max_tokens', function (): void {
        [$run, $client] = runPilot([AnthropicFailure::contextWindow(new AnthropicUsage(3_000, 40_000)), AnthropicFakes::answer()]);

        expect($run->succeeded())->toBeTrue()
            ->and($client->requests[1]->user)->toContain('Think briefly, then write the complete page directly: at most 25 KB.');
    });

    it('goes back to the generic correction when the call after a cut fails for another reason', function (): void {
        $bad = str_replace(GeneratedPage::GUARD_SCRIPT, '', AnthropicFakes::page());

        [, $client] = runPilot([
            AnthropicFailure::maxTokens(new AnthropicUsage(3_000, 64_000), 64_000),
            AnthropicFakes::answer($bad),
            AnthropicFakes::answer(),
        ]);

        expect($client->requests[1]->user)->toContain('Think briefly')
            ->and($client->requests[2]->user)->toContain('rejected with these errors')
            ->and($client->requests[2]->user)->toContain('[guard_script]')
            ->and($client->requests[2]->user)->not->toContain('Think briefly');
    });

    it('does not resend the earlier page when a cut follows a rejected page', function (): void {
        $bad = str_replace(GeneratedPage::GUARD_SCRIPT, '', AnthropicFakes::page());

        [, $client] = runPilot([
            AnthropicFakes::answer($bad),
            AnthropicFailure::maxTokens(new AnthropicUsage(3_000, 64_000), 64_000),
            AnthropicFakes::answer(),
        ]);

        expect($client->requests[1]->user)->toContain("```html\n".$bad."\n```")
            ->and($client->requests[2]->user)->toContain('ran out of output before the page was complete')
            ->and($client->requests[2]->user)->not->toContain("```html\n".$bad);
    });

    it('stops without another call when the renderer is unreachable', function (): void {
        PilotFakes::fakeRenderer(lint: fn (): mixed => throw new ConnectionException('down'));

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect($client->requests)->toHaveCount(1)
            ->and($run->stopped)->toStartWith('O renderer falhou em /lint por um motivo que não é da página (Renderer (connection_failed)');
    });

    it('stops on an HTTP error of the API', function (): void {
        [$run, $client] = runPilot([AnthropicFailure::http(529, 'overloaded_error', 'Overloaded'), AnthropicFakes::answer()]);

        expect($client->requests)->toHaveCount(1)
            ->and($run->stopped)->toBe('Falha na API do Claude: HTTP 529 (overloaded_error): Overloaded.')
            ->and(CostLedger::query()->count())->toBe(0);
    });

    it('never makes more calls than max_attempts', function (): void {
        config()->set('pipeline.animation.max_attempts', 2);
        $bad = str_replace(GeneratedPage::GUARD_SCRIPT, '', AnthropicFakes::page());

        [$run, $client] = runPilot([AnthropicFakes::answer($bad), AnthropicFakes::answer($bad), AnthropicFakes::answer()]);

        expect($client->requests)->toHaveCount(2)
            ->and($run->succeeded())->toBeFalse();
    });

    it('estimates the first call and a run with every attempt from the prompt sizes', function (): void {
        $scene = pilotScene();
        $prompts = app(AnimationPromptBuilder::class);
        $input = (int) ceil((mb_strlen($prompts->system()) + mb_strlen($prompts->user($scene))) / 3.5);
        $estimate = app(AnimationPilot::class)->estimate($scene);

        expect($estimate['first']->inputTokens)->toBe($input)
            ->and($estimate['first']->outputTokens)->toBe(24_000)
            ->and($estimate['first_usd'])->toBe(CostMath::add(CostMath::cost((string) $input, '4.000000', 1_000_000), '0.4800'))
            // The ceiling of one call: its input plus max_tokens (64 000) of output at US$ 20 per 1M = 1.2800.
            ->and($estimate['ceiling_usd'])->toBe(CostMath::add(CostMath::cost((string) $input, '4.000000', 1_000_000), '1.2800'))
            // Two corrections, each sending back a page of about the estimated output.
            ->and($estimate['worst_usd'])->toBe(CostMath::add(
                CostMath::cost((string) (3 * $input + 2 * 24_000), '4.000000', 1_000_000),
                CostMath::cost((string) (3 * 24_000), '20.000000', 1_000_000),
            ));
    });
});

function pilotRequestsTo(string $path): int
{
    return count(RenderFakes::requests($path));
}

/**
 * An error answer of the render service.
 *
 * @param  array<string, string>  $headers
 */
function rendererError(int $status, string $code, string $message, array $headers = [], array $tail = []): mixed
{
    return Http::response(['error' => array_filter(['code' => $code, 'message' => $message, 'log_tail' => $tail])], $status, $headers);
}

describe('AnimationPilot and the renderer (T24d)', function (): void {
    it('stops without another paid call on renderer errors that are not the page', function (string $stage, Closure $answer, string $shown): void {
        match ($stage) {
            'lint' => PilotFakes::fakeRenderer(lint: $answer),
            'snapshots' => PilotFakes::fakeRenderer(snapshots: $answer),
            'render' => PilotFakes::fakeRenderer(renders: fn (Request $request): mixed => $request->method() === 'POST' ? $answer() : PilotFakes::rendersDone()($request)),
        };

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect($client->requests)->toHaveCount(1)
            ->and($run->succeeded())->toBeFalse()
            ->and($run->attempts)->toHaveCount(1)
            ->and($run->stopped)->toStartWith('O renderer falhou em /'.($stage === 'render' ? 'renders' : $stage).' por um motivo que não é da página (')
            ->and($run->stopped)->toContain($shown)
            ->and($run->stopped)->toEndWith('o piloto parou sem outra chamada ao Claude.')
            ->and($run->attempts[0]->errors)->toBe([]);
    })->with([
        'lint 503 engine_unavailable' => ['lint', fn (): mixed => rendererError(503, 'engine_unavailable', 'three.js files not verified'), 'HTTP 503 (engine_unavailable)'],
        'lint 500' => ['lint', fn (): mixed => rendererError(500, 'internal', 'boom'), 'HTTP 500 (internal)'],
        'lint 422 other code' => ['lint', fn (): mixed => rendererError(422, 'path_escape', 'composition_dir escapes'), 'HTTP 422 (path_escape)'],
        'snapshots 507' => ['snapshots', fn (): mixed => rendererError(507, 'insufficient_storage', 'free space below 10 GB'), 'HTTP 507 (insufficient_storage)'],
        'snapshots 502' => ['snapshots', fn (): mixed => rendererError(502, 'bad_gateway', 'x'), 'HTTP 502 (bad_gateway)'],
        'snapshots 500 other code' => ['snapshots', fn (): mixed => rendererError(500, 'internal', 'x'), 'HTTP 500 (internal)'],
        'render 503 engine_unavailable' => ['render', fn (): mixed => rendererError(503, 'engine_unavailable', 'x'), 'HTTP 503 (engine_unavailable)'],
        'render 507' => ['render', fn (): mixed => rendererError(507, 'insufficient_storage', 'x'), 'HTTP 507 (insufficient_storage)'],
        'render 422 other code' => ['render', fn (): mixed => rendererError(422, 'invalid_value', 'fps'), 'HTTP 422 (invalid_value)'],
    ]);

    it('sends a 422 invalid_composition back to Claude, in full', function (string $stage): void {
        $message = 'generated_animation page refused: script_token (line 40): scripts may not use location '.str_repeat('x', 1_800).' END';
        $calls = 0;
        $answer = function () use (&$calls, $message): mixed {
            return ++$calls === 1 ? rendererError(422, 'invalid_composition', $message) : null;
        };
        match ($stage) {
            'lint' => PilotFakes::fakeRenderer(lint: fn (): mixed => $answer() ?? Http::response(['ok' => true, 'errors' => [], 'warnings' => []])),
            'render' => PilotFakes::fakeRenderer(renders: fn (Request $request): mixed => ($request->method() === 'POST' ? $answer() : null) ?? PilotFakes::rendersDone()($request)),
        };

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect(mb_strlen($message))->toBeGreaterThan(1_850)
            ->and($run->succeeded())->toBeTrue()
            ->and($client->requests)->toHaveCount(2)
            ->and($run->attempts[0]->errors)->toBe(["[{$stage}] invalid_composition: {$message}"])
            ->and($client->requests[1]->user)->toContain("- [{$stage}] invalid_composition: {$message}\n");
    })->with(['lint', 'render']);

    it('sends a 2 000-character snapshot_failed message back to Claude in full', function (): void {
        $prefix = 'generated_animation page failed: ';
        $message = $prefix.str_repeat('x', 2_000 - mb_strlen($prefix));
        $calls = 0;
        PilotFakes::fakeRenderer(snapshots: function (Request $request) use (&$calls, $message): mixed {
            return ++$calls === 1
                ? rendererError(500, 'snapshot_failed', $message, tail: ['tail line'])
                : Http::response(['paths' => []]);
        });

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect(mb_strlen($message))->toBe(2_000)
            ->and($client->requests)->toHaveCount(2)
            ->and($client->requests[1]->user)->toContain("- [snapshots] snapshot_failed: {$message}\ntail line\n")
            ->and($run->succeeded())->toBeTrue();
    });

    it('sends a failed render with the page message back to Claude, and stops on any other failed render', function (array $status, bool $correction): void {
        $failing = true;
        PilotFakes::fakeRenderer(renders: function (Request $request) use (&$failing, $status): mixed {
            if ($request->method() === 'POST') {
                return PilotFakes::rendersDone()($request);
            }
            if ($failing) {
                $failing = false;

                return Http::response(RenderFakes::status(basename($request->url()), 'failed', $status));
            }

            return PilotFakes::rendersDone()($request);
        });

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect($client->requests)->toHaveCount($correction ? 2 : 1)
            ->and($run->succeeded())->toBe($correction)
            ->and($run->attempts[0]->render['ok'])->toBeFalse();

        if ($correction) {
            expect($client->requests[1]->user)->toContain($status['error']);
        } else {
            expect($run->stopped)->toContain('falhou por um motivo que não é da página')
                ->and($run->stopped)->toContain($status['error_code'] ?? $status['error']);
        }
    })->with([
        'page errors' => [['error' => 'generated_animation page failed: [network-guard] network request blocked (fetch x)', 'error_code' => null], true],
        'page deadline' => [['error' => 'generated_animation page failed: the render did not finish within 72.0 s (GENERATED_TIMEOUT_BASE_S + GENERATED_TIMEOUT_PER_S × the scene seconds): a busy loop, or a buildReady that never settles?', 'error_code' => null], true],
        'refused at job start' => [['error' => 'generated_animation page refused: csp_meta: …', 'error_code' => 'invalid_composition'], true],
        'interrupted' => [['error' => 'interrompido', 'error_code' => 'interrupted'], false],
        'other failure' => [['error' => 'hyperframes render: exit code 1', 'error_code' => null], false],
    ]);

    it('retries busy answers of /lint, /snapshots and the status, then goes on', function (): void {
        $busy = ['lint' => 2, 'snapshots' => 1, 'status' => 1];
        $retry = fn (): mixed => rendererError(503, 'busy', 'all slots taken', ['Retry-After' => '2']);
        PilotFakes::fakeRenderer(
            lint: function () use (&$busy, $retry): mixed {
                return $busy['lint']-- > 0 ? $retry() : Http::response(['ok' => true, 'errors' => [], 'warnings' => []]);
            },
            snapshots: function (Request $request) use (&$busy, $retry): mixed {
                return $busy['snapshots']-- > 0 ? $retry() : Http::response(['paths' => ['a.png', 'b.png', 'c.png']]);
            },
            renders: function (Request $request) use (&$busy, $retry): mixed {
                return $request->method() === 'GET' && $busy['status']-- > 0 ? $retry() : PilotFakes::rendersDone()($request);
            },
        );

        [$run, $client] = runPilot([AnthropicFakes::answer()]);

        expect($run->succeeded())->toBeTrue()
            ->and($client->requests)->toHaveCount(1)
            ->and(PilotFakes::bodies('/lint'))->toHaveCount(3)
            ->and(PilotFakes::bodies('/snapshots'))->toHaveCount(2)
            ->and(PilotFakes::bodies('/renders', 'GET'))->toHaveCount(2);
        Sleep::assertSlept(fn (CarbonInterval $duration): bool => (int) $duration->totalSeconds === 2, 4);
    });

    it('stops when the renderer stays busy', function (): void {
        PilotFakes::fakeRenderer(lint: fn (): mixed => rendererError(503, 'busy', 'all slots taken', ['Retry-After' => '1']));

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect($client->requests)->toHaveCount(1)
            ->and(PilotFakes::bodies('/lint'))->toHaveCount(5)
            ->and($run->stopped)->toContain('HTTP 503 (busy)');
    });

    it('stops when the render runs past render_wait_seconds', function (): void {
        config()->set('pipeline.animation.render_wait_seconds', 9);
        config()->set('pipeline.animation.render_poll_seconds', 3);
        PilotFakes::fakeRenderer(renders: fn (Request $request): mixed => $request->method() === 'POST'
            ? Http::response(RenderFakes::status((string) $request['id'], 'running'), 202)
            : Http::response(RenderFakes::status(basename($request->url()), 'running')));

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect($client->requests)->toHaveCount(1)
            ->and(PilotFakes::bodies('/renders', 'GET'))->toHaveCount(3)
            ->and($run->attempts[0]->render['error'])->toBe('timeout')
            ->and($run->stopped)->toContain('não terminou em 9 s depois de começar');
    });

    it('does not count the time queued in the service against render_wait_seconds', function (): void {
        config()->set('pipeline.animation.render_wait_seconds', 9);
        config()->set('pipeline.animation.queue_wait_seconds', 30);
        config()->set('pipeline.animation.render_poll_seconds', 3);
        $polls = 0;
        PilotFakes::fakeRenderer(renders: function (Request $request) use (&$polls): mixed {
            if ($request->method() === 'POST') {
                PilotFakes::rendersDone()($request);

                return Http::response(RenderFakes::status((string) $request['id'], 'queued'), 202);
            }
            $polls++;

            // 6 polls queued (18 s, more than render_wait_seconds), 2 running, then done.
            return $polls <= 6 ? Http::response(RenderFakes::status(basename($request->url()), 'queued'))
                : ($polls <= 8 ? Http::response(RenderFakes::status(basename($request->url()), 'running')) : PilotFakes::rendersDone()($request));
        });

        [$run] = runPilot([AnthropicFakes::answer()]);

        expect($run->succeeded())->toBeTrue()
            ->and($polls)->toBe(9);
    });

    it('stops when the render stays queued past queue_wait_seconds', function (): void {
        config()->set('pipeline.animation.queue_wait_seconds', 6);
        config()->set('pipeline.animation.render_poll_seconds', 3);
        PilotFakes::fakeRenderer(renders: fn (Request $request): mixed => $request->method() === 'POST'
            ? Http::response(RenderFakes::status((string) $request['id'], 'queued'), 202)
            : Http::response(RenderFakes::status(basename($request->url()), 'queued')));

        [$run, $client] = runPilot([AnthropicFakes::answer(), AnthropicFakes::answer()]);

        expect($client->requests)->toHaveCount(1)
            ->and(PilotFakes::bodies('/renders', 'GET'))->toHaveCount(2)
            ->and($run->attempts[0]->render['error'])->toBe('queue_timeout')
            ->and($run->stopped)->toContain('ficou na fila do renderer por mais de 6 s');
    });

    it('sends a page without data-duration="…" back as root_duration, before the renderer', function (): void {
        $bad = str_replace(' data-duration="5"', " data-duration='5'", AnthropicFakes::page());

        [$run, $client] = runPilot([AnthropicFakes::answer($bad), AnthropicFakes::answer()]);

        expect($run->succeeded())->toBeTrue()
            ->and($run->attempts[0]->staticErrors[0]['rule'])->toBe('root_duration')
            ->and($client->requests[1]->user)->toContain('[root_duration]')
            ->and(PilotFakes::bodies('/lint'))->toHaveCount(1);
    });

    it('sends a page that mentions data-duration or data-composition-id twice back as root_duration, writing nothing', function (string $page, string $found): void {
        [$run, $client] = runPilot([AnthropicFakes::answer($page), AnthropicFakes::answer()]);

        expect($run->succeeded())->toBeTrue()
            ->and($run->attempts[0]->staticErrors[0]['rule'])->toBe('root_duration')
            ->and($run->attempts[0]->staticErrors[0]['message'])->toContain($found)
            ->and($run->attempts[0]->compositionDir)->toBeNull()
            ->and($client->requests[1]->user)->toContain('[root_duration]')
            ->and(PilotFakes::bodies('/lint'))->toHaveCount(1);
    })->with([
        'comment' => [AnthropicFakes::page(body: '<!-- data-duration="9" -->'), '(found 2 and 1)'],
        'script string' => [AnthropicFakes::page(script: "var id = 'DATA-COMPOSITION-ID';"), '(found 1 and 2)'],
    ]);

    it('sends a page whose <html> carries another attribute back as html_attribute, before the renderer', function (): void {
        $bad = str_replace('<html lang="en"', '<html lang="en" onload="start()"', AnthropicFakes::page());

        [$run, $client] = runPilot([AnthropicFakes::answer($bad), AnthropicFakes::answer()]);

        expect($run->succeeded())->toBeTrue()
            ->and($run->attempts[0]->staticErrors[0]['rule'])->toBe('html_attribute')
            ->and($client->requests[1]->user)->toContain('[html_attribute]')
            ->and(PilotFakes::bodies('/lint'))->toHaveCount(1);
    });

    it('writes the duration into the single double-quoted data-duration, at most 6 decimals', function (): void {
        $scene = pilotScene();
        [$run] = runPilot([AnthropicFakes::answer()], $scene);
        $html = (string) Storage::disk('local')->get($run->attempts[0]->compositionDir.'/index.html');

        expect($run->succeeded())->toBeTrue()
            ->and(preg_match_all('/data-duration/i', $html))->toBe(1)
            ->and(preg_match_all('/\bdata-duration="([0-9]+(?:\.[0-9]{1,6})?)"/', $html, $matches))->toBe(1)
            ->and($matches[1][0])->toBe($scene->durationSeconds)
            ->and($html)->not->toContain('data-duration="5"');
    });

    it('records the usage of a stream that broke after message_start', function (): void {
        [$run, $client] = runPilot([
            AnthropicFailure::incomplete(new AnthropicUsage(7_000, 2_500)),
            AnthropicFailure::http(200, 'overloaded_error', 'Overloaded', new AnthropicUsage(7_000, 1)),
        ]);

        // 7 000 × 4 + 2 500 × 20 = 0.0280 + 0.0500; then 0.0280 + 0.00002 → 0.0280 (rounded per row).
        expect($client->requests)->toHaveCount(2)
            ->and($run->attempts[0]->costUsd)->toBe('0.0780')
            ->and($run->attempts[1]->usage?->inputTokens)->toBe(7_000)
            ->and($run->stopped)->toContain('overloaded_error')
            ->and(CostLedger::query()->count())->toBe(4);
    });

    it('ends on an unexpected error with the attempts so far, never the key', function (): void {
        PilotFakes::fakeRenderer(lint: fn (): mixed => throw new RuntimeException('disk exploded near '.AnthropicFakes::KEY));
        $client = AnthropicFakes::client([AnthropicFakes::response(AnthropicFakes::answer(), input: 5_000, output: 12_000), AnthropicFakes::answer()]);
        app()->instance(AnthropicClient::class, $client);

        try {
            app(AnimationPilot::class)->run(pilotScene());
            $this->fail('No interruption.');
        } catch (PilotInterrupted $interrupted) {
            expect($interrupted->run->attempts)->toHaveCount(1)
                ->and($interrupted->run->costUsd())->toBe('0.2600')
                ->and($interrupted->run->stopped)->toBe('Erro inesperado (RuntimeException): disk exploded near [redacted]')
                ->and($interrupted->getPrevious())->toBeInstanceOf(RuntimeException::class)
                ->and($client->requests)->toHaveCount(1)
                ->and(CostLedger::query()->count())->toBe(2);
        }
    });
});

/**
 * The `pipeline.animation` block as the config file builds it with these environment variables set.
 *
 * @param  array<string, string>  $env
 * @return array<string, mixed>
 */
function animationConfigWithEnv(array $env): array
{
    foreach ($env as $name => $value) {
        putenv("{$name}={$value}");
    }

    try {
        return (require config_path('pipeline.php'))['animation'];
    } finally {
        foreach (array_keys($env) as $name) {
            putenv($name);
        }
    }
}

describe('AnimationPilot output budget (T24h)', function (): void {
    it('defaults to effort medium, 64 000 output tokens and a 24 000 token estimate', function (): void {
        $config = animationConfigWithEnv([]);

        expect($config['effort'])->toBe('medium')
            ->and($config['max_tokens'])->toBe(64_000)
            ->and($config['estimated_output_tokens'])->toBe(24_000)
            ->and(AnimationSettings::problems())->toBe([]);
    });

    it('reads effort, max tokens and the estimated output from the environment', function (): void {
        $config = animationConfigWithEnv([
            'ANIMATION_EFFORT' => 'xhigh',
            'ANIMATION_MAX_TOKENS' => '100000',
            'ANIMATION_ESTIMATED_OUTPUT_TOKENS' => '30000',
        ]);
        config()->set('pipeline.animation', [...config('pipeline.animation'), ...$config]);

        $scene = pilotScene();
        [, $client] = runPilot([AnthropicFakes::answer()], $scene);
        $estimate = app(AnimationPilot::class)->estimate($scene);

        // Env values are strings; the request carries them as the integer and the lower-case effort.
        expect($config['effort'])->toBe('xhigh')
            ->and($config['max_tokens'])->toBe('100000')
            ->and($client->requests[0]->effort)->toBe('xhigh')
            ->and($client->requests[0]->maxTokens)->toBe(100_000)
            ->and($estimate['first']->outputTokens)->toBe(30_000)
            ->and($estimate['ceiling_usd'])->toBe(CostMath::add(CostMath::cost((string) $estimate['first']->inputTokens, '4.000000', 1_000_000), '2.0000'));
    });

    it('accepts the effort in any case and the limits of the range', function (string $effort, string $maxTokens, string $estimated): void {
        config()->set('pipeline.animation.effort', $effort);
        config()->set('pipeline.animation.max_tokens', $maxTokens);
        config()->set('pipeline.animation.estimated_output_tokens', $estimated);

        expect(AnimationSettings::problems())->toBe([])
            ->and(AnimationSettings::effort())->toBe(strtolower(trim($effort)))
            ->and(AnimationSettings::maxTokens())->toBe((int) $maxTokens)
            ->and(AnimationSettings::estimatedOutputTokens())->toBe((int) $estimated);
    })->with([
        'low, minimum' => ['low', '1000', '1'],
        'spaces and case' => [' High ', ' 64000 ', '24000'],
        'xhigh, maximum' => ['XHIGH', '128000', '128000'],
    ]);

    it('refuses invalid settings before any paid call, naming the variable', function (string $key, mixed $value, string $message): void {
        config()->set("pipeline.animation.{$key}", $value);
        $client = AnthropicFakes::client([AnthropicFakes::answer()]);
        app()->instance(AnthropicClient::class, $client);
        $scene = pilotScene();

        expect(AnimationSettings::problems())->toHaveCount(1)
            ->and(fn () => AnimationPilot::assertConfigured())->toThrow(AnimationPilotException::class, $message)
            ->and(fn () => AnimationPilot::assertConfigured())->toThrow(AnimationPilotException::class, 'Corrija o .env; nada foi enviado ao Claude.')
            ->and(fn () => app(AnimationPilot::class)->run($scene))->toThrow(AnimationPilotException::class, $message)
            ->and($client->requests)->toBe([])
            ->and(CostLedger::query()->count())->toBe(0);
    })->with([
        'effort unknown' => ['effort', 'extreme', 'ANIMATION_EFFORT inválido («extreme»): use low, medium, high, xhigh.'],
        'effort empty' => ['effort', '', 'ANIMATION_EFFORT inválido («»): use low, medium, high, xhigh.'],
        'max tokens text' => ['max_tokens', 'lots', 'ANIMATION_MAX_TOKENS inválido («lots»): use um número inteiro de 1000 a 128000.'],
        'max tokens below range' => ['max_tokens', '999', 'ANIMATION_MAX_TOKENS inválido («999»)'],
        'max tokens above range' => ['max_tokens', 128_001, 'ANIMATION_MAX_TOKENS inválido («128001»)'],
        'max tokens decimal' => ['max_tokens', '64000.5', 'ANIMATION_MAX_TOKENS inválido («64000.5»)'],
        'max tokens negative' => ['max_tokens', '-5', 'ANIMATION_MAX_TOKENS inválido («-5»)'],
        'estimated zero' => ['estimated_output_tokens', '0', 'ANIMATION_ESTIMATED_OUTPUT_TOKENS inválido («0»): use um número inteiro de 1 a 128000.'],
        'estimated above range' => ['estimated_output_tokens', '128001', 'ANIMATION_ESTIMATED_OUTPUT_TOKENS inválido («128001»)'],
    ]);

    it('lists every invalid setting at once', function (): void {
        config()->set('pipeline.animation.effort', 'x');
        config()->set('pipeline.animation.max_tokens', '5');
        config()->set('pipeline.animation.estimated_output_tokens', 'y');

        expect(AnimationSettings::problems())->toHaveCount(3)
            ->and(AnimationSettings::effort())->toBe('medium')
            ->and(AnimationSettings::maxTokens())->toBe(64_000)
            ->and(AnimationSettings::estimatedOutputTokens())->toBe(24_000);
    });

    it('asks, after a cut, for a shorter page without the previous page or the errors', function (): void {
        $scene = pilotScene();
        $builder = app(AnimationPromptBuilder::class);
        $generic = $builder->correction($scene, '<html>old</html>', ['[lint] bad']);
        $afterCut = $builder->correction($scene, '<html>old</html>', ['[lint] bad'], cut: true);

        expect($afterCut)->not->toBe($generic)
            ->and($afterCut)->toStartWith($builder->user($scene))
            ->and($afterCut)->toContain('ran out of output before the page was complete, so none of it could be used.')
            ->and($afterCut)->toContain('Think briefly, then write the complete page directly: at most 25 KB.')
            ->and($afterCut)->toContain('Use a simpler scene if needed')
            ->and($afterCut)->not->toContain('<html>old</html>')
            ->and($afterCut)->not->toContain('[lint] bad')
            ->and($generic)->not->toContain('Think briefly');
    });
});
