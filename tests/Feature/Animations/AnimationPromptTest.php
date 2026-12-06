<?php

declare(strict_types=1);

use App\Domain\Animations\Pilot\AnimationPilotException;
use App\Domain\Animations\Pilot\AnimationPromptBuilder;
use App\Domain\Animations\Pilot\AnimationSceneLoader;
use App\Domain\Animations\Pilot\GeneratedPage;
use App\Domain\Render\ScenePlanner;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Models\Asset;
use App\Models\PipelineStep;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PilotFakes;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Storage::fake('local');
    PilotFakes::setUp();
});

afterEach(function (): void {
    PilotFakes::tearDown();
});

function loader(): AnimationSceneLoader
{
    return app(AnimationSceneLoader::class);
}

function prompts(): AnimationPromptBuilder
{
    return app(AnimationPromptBuilder::class);
}

describe('AnimationSceneLoader', function (): void {
    it('reads the brief and layout of a generated_animation scene and times its words from the scene start', function (): void {
        $video = PilotFakes::video(PilotFakes::generatedScene('s002', ['brief' => 'Otis on an open platform as the rope is cut.', 'layout' => 'right']));
        $scene = loader()->load($video, 's002');
        $timing = app(ScenePlanner::class)->sceneTimings($video)['s002'];
        $offsetMs = $timing->audioStartMs - $timing->startFrame * 1000 / 30;

        expect($scene->brief)->toBe('Otis on an open platform as the rope is cut.')
            ->and($scene->layout)->toBe('right')
            ->and($scene->frames)->toBe($timing->frames)
            ->and($scene->durationSeconds)->toBe($timing->durationSeconds(30))
            ->and($scene->standaloneTiming)->toBeFalse()
            ->and($scene->section)->toBe('The safety brake')
            // The scene's audio starts in the middle of the 700 ms pause: about 350 ms after its first frame.
            ->and($offsetMs)->toBeGreaterThan(330.0)->toBeLessThan(370.0)
            ->and($scene->words[0])->toBe(['word' => 'In', 'start_s' => round($offsetMs / 1000, 3), 'end_s' => round((2 * PilotFakes::MS_PER_CHAR + $offsetMs) / 1000, 3)])
            ->and(count($scene->words))->toBe(count(preg_split('/\s+/', trim($scene->narration))))
            ->and($scene->variables['duration_s'])->toBe((float) $timing->durationSeconds(30))
            ->and($scene->variables['fade_in_ms'])->toBe(350)
            ->and($scene->variables['section'])->toBe('The safety brake')
            ->and($scene->variables['color_background'])->toBe('#0f172a');
    });

    it('takes --brief and --layout over the params, also for a scene of another type', function (): void {
        $video = PilotFakes::video();
        $scene = loader()->load($video, 's005', '  A cutaway of a modern shaft with the machinery labelled.  ', 'right');

        expect($scene->brief)->toBe('A cutaway of a modern shaft with the machinery labelled.')
            ->and($scene->layout)->toBe('right')
            ->and(loader()->load($video, 's005', 'A cutaway of a modern shaft with the machinery.')->layout)->toBe('full');
    });

    it('refuses what the pilot cannot run', function (Closure $load, string $message): void {
        expect($load)->toThrow(AnimationPilotException::class, $message);
    })->with([
        'no brief' => [fn () => loader()->load(PilotFakes::video(), 's005'), 'A cena s005 não é «generated_animation»: informe o brief com --brief="…".'],
        'short brief' => [fn () => loader()->load(PilotFakes::video(), 's005', 'too short'), 'O brief deve ter de 20 a 1500 caracteres (tem 9).'],
        'long brief' => [fn () => loader()->load(PilotFakes::video(), 's005', str_repeat('x', 1501)), 'O brief deve ter de 20 a 1500 caracteres (tem 1501).'],
        'layout' => [fn () => loader()->load(PilotFakes::video(), 's005', 'A cutaway of a modern shaft.', 'left'), '--layout deve ser full ou right.'],
        'unknown scene' => [fn () => loader()->load(PilotFakes::video(), 's099', 'A cutaway of a modern shaft.'), 'A cena s099 não existe na revisão deste vídeo.'],
        'no alignment' => [fn () => loader()->load(PilotFakes::video(withoutAlignment: ['s005']), 's005', 'A cutaway of a modern shaft.'), 'A cena s005 ainda não tem o áudio pronto'],
    ]);

    it('refuses a scene whose audio step is not done', function (): void {
        $video = PilotFakes::video();
        PipelineStep::query()->where('video_id', $video->getKey())->where('step', PipelineStepName::Audio)->where('scene_key', 's005')->sole()
            ->update(['status' => PipelineStepStatus::Running]);

        loader()->load($video, 's005', 'A cutaway of a modern shaft.');
    })->throws(AnimationPilotException::class, 'A cena s005 ainda não tem o áudio pronto');

    it('refuses Shorts', function (): void {
        $video = PilotFakes::video();
        $video->forceFill(['short_key' => 'sh01'])->save();

        loader()->load($video, 's002', 'A cutaway of a modern shaft.');
    })->throws(AnimationPilotException::class, 'O piloto só roda em cenas do vídeo longo');

    it('times the scene alone when another scene has no audio yet', function (): void {
        $video = PilotFakes::video();
        Asset::query()->where('video_id', $video->getKey())->where('type', AssetType::Audio)->where('scene_key', 's001')->delete();
        $scene = loader()->load($video, 's005', 'A cutaway of a modern shaft.');
        $audioMs = mb_strlen($scene->narration) * PilotFakes::MS_PER_CHAR;

        expect($scene->standaloneTiming)->toBeTrue()
            ->and($scene->frames)->toBe(intdiv(($audioMs + 1_000) * 30 + 500, 1000))
            ->and($scene->words[0]['start_s'])->toBe(0.0);
    });
});

describe('AnimationPromptBuilder', function (): void {
    it('has a version and the HyperFrames rules, the renderer\'s page rules, safe area, brand and layouts', function (): void {
        $system = prompts()->system();
        $flat = (string) preg_replace('/\s+/', ' ', $system);

        expect(AnimationPromptBuilder::PROMPT_VERSION)->toBe('animation-pilot.3')
            ->and($system)->toContain("<!DOCTYPE html>\n<html lang=\"en\" data-composition-variables=")
            ->and($system)->toContain("<head>\n".GeneratedPage::CSP_META."\n".GeneratedPage::GUARD_SCRIPT)
            ->and($system)->toContain("<style>\n  ".GeneratedPage::SHARED_CSS_IMPORT)
            ->and($flat)->toContain('Never use <link>')
            ->and($system)->toContain("import * as THREE from '".GeneratedPage::THREE_MODULE."'")
            ->and($system)->toContain("window.addEventListener('hf-seek'")
            ->and($system)->toContain('window.__hf = window.__hf || {};')
            ->and($system)->toContain("window.__hf.buildReady['generated_animation'] = new Promise(")
            ->and($system)->toContain('gl.readPixels(0, 0, 1, 1, gl.RGBA, gl.UNSIGNED_BYTE, pixel);')
            ->and($system)->toContain("window.__timelines['generated_animation'] = tl;")
            ->and($flat)->toContain('Register it LAST')
            ->and($flat)->toContain('seeded PRNG')
            ->and($flat)->toContain('Math.random, Date, performance.now, requestAnimationFrame, setTimeout, setInterval, setAnimationLoop, gsap.delayedCall')
            ->and($flat)->toContain('60 s + 3 s per second of scene')
            ->and($flat)->toContain('aim for under 40 KB; the hard limit is 200 KiB')
            ->and($flat)->toContain('<base, <iframe, <frame, <frameset, <object, <embed, <form, <portal, <link, and <a> with href or xlink:href')
            ->and($flat)->toContain('<math>, <foreignObject> and <desc>, and a <script> or <title> inside <svg>')
            ->and($flat)->toContain('always put spaces around them (write a && b, i < n, x & mask)')
            ->and($flat)->toContain('"<" or "&" followed by a letter, "#" or "/" is refused')
            ->and($flat)->toContain('build elements with document.createElement and document.createElementNS and set textContent, never innerHTML or other strings holding tags')
            ->and($flat)->toContain('No target or formtarget attribute')
            ->and($flat)->toContain('A charset attribute may only say utf-8')
            ->and($flat)->toContain('<html> carries only lang (letters and hyphens) and data-composition-variables (single-quoted, a JSON array with no <, > or & inside')
            ->and($flat)->toContain('Exactly one data-duration="…" (double quotes) and exactly one data-composition-id in the whole file, both on the root element')
            ->and($flat)->toContain('Never write the words data-duration or data-composition-id anywhere else: not in a comment, not in a script, not in a string')
            ->and($flat)->toContain('no onload=, onclick=, onerror=, onbegin= or any other on…= attribute')
            ->and($flat)->toContain('No javascript: or vbscript: values')
            ->and($flat)->toContain('&amp; &lt; &gt; &quot; &apos; &nbsp;')
            ->and($flat)->toContain('open( (so not xhr.open( either)')
            ->and($flat)->toContain('location, window.open,')
            ->and($flat)->toContain('eval, Function(, httpEquiv, speculationrules, importmap')
            ->and($flat)->toContain('Never write \u escapes of ASCII letters, digits, _ or $')
            ->and($flat)->toContain('Start every JavaScript line comment with "// "')
            ->and($flat)->toContain('with no + right before or after it: http://www.w3.org/2000/svg, http://www.w3.org/1999/xlink')
            ->and($system)->toContain('data-composition-id="generated_animation" data-width="1920" data-height="1080" data-duration="DURATION"')
            ->and($flat)->toContain('96 px from the left and right edges')
            ->and($flat)->toContain('var(--color-primary)')
            ->and($flat)->toContain('x 96–1500, y 780–970')
            ->and($flat)->toContain('Layout "right": the animation lives in the right half')
            ->and($flat)->toContain('Answer with the complete page in one ```html code block and nothing else.');
    });

    it('gives a skeleton that passes the PHP checks once the duration is filled in', function (): void {
        preg_match_all('/```html\n(.*?)\n```/s', prompts()->system(), $blocks);
        $skeleton = array_values(array_filter($blocks[1], static fn (string $block): bool => str_starts_with($block, '<!DOCTYPE html>')));

        expect($skeleton)->toHaveCount(1)
            ->and(GeneratedPage::check(str_replace('DURATION', '5', $skeleton[0])))->toBe([]);
    });

    it('declares the variables of the skeleton as a real JSON array a page may carry (T24e H-A)', function (): void {
        preg_match("/<html lang=\"en\" data-composition-variables='(.*?)'>/s", prompts()->system(), $match);
        $variables = json_decode($match[1] ?? '', false);

        expect($match[1] ?? null)->not->toBeNull()
            ->and($match[1])->not->toMatch('/[<>&]/')
            ->and($variables)->toBeArray()->not->toBeEmpty()
            ->and(array_map(static fn (object $variable): string => $variable->id, $variables))->toContain('duration_s', 'on_screen_text');
    });

    it('shows scripts that pass the renderer\'s script_markup rule and never mention the root attributes', function (): void {
        preg_match_all('~^```html\n(.*?)\n```$~ms', prompts()->system(), $blocks);
        preg_match_all('~<script(?:\s[^>]*)?>(.*?)</script>~s', implode("\n", $blocks[1]), $scripts);

        expect($blocks[1])->toHaveCount(2)
            ->and($scripts[1])->not->toBeEmpty();

        foreach ($scripts[1] as $body) {
            expect($body)->not->toMatch('/&[A-Za-z#\/]|<[A-Za-z\/]/')
                ->and($body)->not->toMatch('/data-duration|data-composition-id/i');
        }
    });

    it('matches the golden copy of the system prompt of this version', function (): void {
        // Regenerate the file (and bump PROMPT_VERSION) whenever the text changes on purpose.
        $golden = base_path('tests/Fixtures/animation/system-prompt.'.AnimationPromptBuilder::PROMPT_VERSION.'.txt');

        expect(is_file($golden))->toBeTrue()
            ->and(prompts()->system())->toBe(file_get_contents($golden));
    });

    it('describes the scene with its words relative to the scene start', function (): void {
        $video = PilotFakes::video(fn (array $payload): array => PilotFakes::generatedScene('s003')($payload));
        $scene = loader()->load($video, 's003');
        $user = prompts()->user($scene);

        expect($user)->toContain('Brief (what to show):'."\n".'A safety brake whose spring-loaded teeth bite into the guide rail.')
            ->and($user)->toContain('Layout: full')
            ->and($user)->toContain(sprintf('Scene length: %s s (%d frames at 30 fps): data-duration="%s".', $scene->durationSeconds, $scene->frames, $scene->durationSeconds))
            ->and($user)->toContain(sprintf('Time limit for one render of this page: %d s.', (int) ceil(60 + 3 * (float) $scene->durationSeconds)))
            ->and($user)->toContain('Fade in: 150 ms at the start. Fade out: 350 ms at the end.')
            ->and($user)->toContain('Section: The safety brake')
            ->and($user)->toContain('On-screen text: No tension on the rope = brakes lock')
            ->and($user)->toContain("Narration of this scene:\n".$scene->narration)
            ->and($user)->toContain('{"word":"The","start":'.$scene->words[0]['start_s'].',"end":'.$scene->words[0]['end_s'].'}');
    });

    it('builds corrections with or without the previous page', function (): void {
        $scene = loader()->load(PilotFakes::video(PilotFakes::generatedScene('s003')), 's003');

        $withPage = prompts()->correction($scene, '<html>old</html>', ['[lint] bad', str_repeat('y', 4_000)]);
        $withoutPage = prompts()->correction($scene, null, ['cut']);

        expect($withPage)->toStartWith(prompts()->user($scene))
            ->and($withPage)->toContain("rejected with these errors:\n- [lint] bad\n- ".str_repeat('y', 2_999).'…')
            ->and($withPage)->toEndWith("```html\n<html>old</html>\n```")
            ->and($withoutPage)->toContain("Your previous answer for this scene failed:\n- cut")
            ->and($withoutPage)->toContain('Write the page again from scratch');
    });
});
