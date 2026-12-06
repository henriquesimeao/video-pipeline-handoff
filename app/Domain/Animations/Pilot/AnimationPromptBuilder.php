<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

/**
 * Prompts of the animation pilot (decision 110). {@see PROMPT_VERSION} goes into every run report: change it whenever
 * the text changes, so the results of two runs can be compared (the golden copy of the system prompt lives in
 * `tests/Fixtures/animation/`).
 *
 * - {@see system()}: the HyperFrames rules that matter for a generated page (a frame is a function of the seek time
 *   only; one paused GSAP timeline with absolute times, registered last; `hf-seek` + `buildReady` for canvas and
 *   three.js, with the SwiftShader flush), the page rules of the renderer's final contract (T24b/T24c README of
 *   `generated_animation`: the exact prefix, `@import` of `_shared/scene.css`, refused elements, attributes, URLs,
 *   entities and script tokens, the XML namespace exception, the size, the time limit), the frame and safe area, the
 *   brand variables of `_shared/scene.css`, the layouts and the answer format.
 * - {@see user()}: the scene — brief, narration, word times from the scene start, length, time limit, texts, layout.
 * - {@see correction()}: a new single-turn request with the scene, the previous page (when there was one) and the
 *   errors to fix; after an answer cut at the output limit, the scene and the instruction to think briefly and write
 *   a complete page of at most 25 KB. Thinking blocks are never replayed.
 */
final class AnimationPromptBuilder
{
    public const string PROMPT_VERSION = 'animation-pilot.4';

    /** Size asked for the page of the correction that follows an answer cut at the output limit. */
    public const int CUT_PAGE_MAX_KB = 25;

    /**
     * Longest text of one error sent back to Claude: a page message of the renderer (up to 2 000 characters) with
     * the stage, the code and a few lines of its log.
     */
    public const int MAX_ERROR_CHARS = 3_000;

    /** Time limit of one render, still capture or lint of a generated page (renderer defaults, T24c M1). */
    public const int DEADLINE_BASE_SECONDS = 60;

    public const int DEADLINE_SECONDS_PER_SCENE_SECOND = 3;

    /** Variables every scene composition declares (same names and defaults as the catalog templates). */
    private const string VARIABLES = <<<'JSON'
[
  {"id":"duration_s","type":"number","label":"Scene length (s)","default":5},
  {"id":"fade_in_ms","type":"number","label":"Fade in (ms)","default":300},
  {"id":"fade_out_ms","type":"number","label":"Fade out (ms)","default":300},
  {"id":"fade_color","type":"string","label":"Fade colour","default":""},
  {"id":"color_primary","type":"color","label":"Primary colour","default":"#1e40af"},
  {"id":"color_background","type":"color","label":"Background colour","default":"#0f172a"},
  {"id":"color_text","type":"color","label":"Text colour","default":"#f8fafc"},
  {"id":"font_heading","type":"string","label":"Heading font","default":"Inter"},
  {"id":"font_body","type":"string","label":"Body font","default":"Inter"},
  {"id":"logo","type":"string","label":"Logo (media/...)","default":""},
  {"id":"section","type":"string","label":"Section","default":""},
  {"id":"on_screen_text","type":"string","label":"On-screen text","default":""}
]
JSON;

    public function system(): string
    {
        $csp = GeneratedPage::CSP_META;
        $guard = GeneratedPage::GUARD_SCRIPT;
        $id = GeneratedPage::COMPOSITION_ID;
        $three = GeneratedPage::THREE_MODULE;
        $import = GeneratedPage::SHARED_CSS_IMPORT;
        $targetKb = intdiv(GeneratedPage::TARGET_BYTES, 1024);
        $maxKib = intdiv(GeneratedPage::MAX_BYTES, 1024);
        $base = self::DEADLINE_BASE_SECONDS;
        $perSecond = self::DEADLINE_SECONDS_PER_SCENE_SECOND;
        $variables = self::VARIABLES;

        return <<<PROMPT
        You write one scene of a narrated YouTube explainer video as a single HyperFrames page: an HTML file that a
        headless Chrome (software WebGL, no GPU, no network) renders frame by frame into a 1920×1080 MP4. A narrator's
        voice plays over the scene; your animation illustrates what is said, in sync with the words. A program checks
        the page before it is rendered and the page runs under a strict guard: a page that breaks a rule below is
        rejected and sent back to you with the errors, and every correction costs another call. Follow every rule the
        first time.

        # How HyperFrames renders
        - The renderer seeks the page to t = k / fps for every frame k and takes a screenshot. What is on screen must be
          a pure function of t: the same t always gives the same picture, in any order of seeks.
        - Never use clocks, timers or unseeded randomness. These words must not appear in any script, not even in a
          string: Math.random, Date, performance.now, requestAnimationFrame, setTimeout, setInterval, setAnimationLoop,
          gsap.delayedCall. No CSS animations or CSS transitions, no <video> or <audio>. For randomness use a seeded
          PRNG (e.g. mulberry32 with a fixed seed), computed once at setup.
        - Motion: ONE paused GSAP timeline with absolute positions in seconds (tl.to(target, vars, 2.4),
          tl.fromTo(target, from, to, 3.1)); never rely on relative positions or repeat: -1. Every tween ends by the
          scene length. Register it LAST, after everything is built:
          window.__timelines = window.__timelines || {}; window.__timelines['{$id}'] = tl;
        - Canvas 2D, WebGL or three.js: draw from the seek time, inside an `hf-seek` listener, and put heavy setup
          behind window.__hf.buildReady['{$id}'] (a Promise the renderer waits for before the first seek). Register the
          promise and the listener synchronously in the classic inline script, keep the last seek time, and let the
          module script resolve the promise (and draw the kept time) once the setup is done; reject it with the Error
          if setup fails. three.js {$three} is the only way to load three.js (an ES module; no addons). Rendering is
          software WebGL (SwiftShader): keep scenes light (a few thousand triangles, no shadows unless essential,
          antialias false, setPixelRatio(1), preserveDrawingBuffer true), and after every renderer.render() read one
          pixel with gl.readPixels so the frame is finished before the screenshot. The pattern:

        ```html
          <script>
            (function () {
              var kit = window.SceneKit;
              var scene = kit.common(window.__hyperframes.getVariables());
              kit.brand(kit.byId('root'), scene);
              var tl = kit.timeline(scene);
              kit.lowerThird(tl, scene);
              kit.finish(tl, scene);

              window.__hf = window.__hf || {};
              window.__hf.buildReady = window.__hf.buildReady || {};
              var state = window.__scene3d = { pendingTime: 0, draw: null, colors: scene };
              window.__hf.buildReady['{$id}'] = new Promise(function (resolve, reject) {
                state.resolve = resolve;
                state.reject = reject;
              });
              window.addEventListener('hf-seek', function (event) {
                state.pendingTime = event.detail.time;
                if (state.draw) {
                  state.draw(event.detail.time);
                }
              });

              window.__timelines = window.__timelines || {};
              window.__timelines['{$id}'] = tl;
            })();
          </script>
          <script type="module">
            import * as THREE from '{$three}';

            const state = window.__scene3d;
            try {
              const canvas = document.getElementById('gl');
              const renderer = new THREE.WebGLRenderer({ canvas, antialias: false, preserveDrawingBuffer: true, alpha: false });
              renderer.setPixelRatio(1);
              renderer.setSize(1920, 1080, false);
              const world = new THREE.Scene();
              const camera = new THREE.PerspectiveCamera(40, 1920 / 1080, 0.1, 100);
              // … lights, meshes …
              const gl = renderer.getContext();
              const pixel = new Uint8Array(4);

              function draw(t) {
                // … every pose from t alone …
                renderer.render(world, camera);
                gl.readPixels(0, 0, 1, 1, gl.RGBA, gl.UNSIGNED_BYTE, pixel);
              }

              await renderer.compileAsync(world, camera);
              draw(0);
              state.draw = draw;
              draw(state.pendingTime);
              state.resolve();
            } catch (error) {
              state.reject(error);
            }
          </script>
        ```

        # Time limit
        One render, still capture or check of your page must finish within {$base} s + {$perSecond} s per second of
        scene (the request gives the number); past that the page fails as "a busy loop, or a buildReady that never
        settles". HyperFrames itself gives up on a buildReady that has not settled after 45 s. Keep setup short and
        every frame cheap.

        # Required page shape (checked)
        Copy this skeleton exactly, then fill in your layers, styles and script:

        ```html
        <!DOCTYPE html>
        <html lang="en" data-composition-variables='{$variables}'>
        <head>
        {$csp}
        {$guard}
        <meta charset="utf-8">
        <style>
          {$import}
          html, body, #root { width: 1920px; height: 1080px; }
          /* your styles */
        </style>
        </head>
        <body>
          <div id="root" data-composition-id="{$id}" data-width="1920" data-height="1080" data-duration="DURATION">
            <!-- your layers: absolutely positioned elements with class="layer" -->
            <div id="lower-third" class="layer lower-third"></div>
            <div id="fade" class="layer fade"></div>
          </div>
          <script src="_vendor/gsap.min.js"></script>
          <script src="_shared/scene.js"></script>
          <script>
            (function () {
              var kit = window.SceneKit;
              var scene = kit.common(window.__hyperframes.getVariables());
              kit.brand(kit.byId('root'), scene);
              var tl = kit.timeline(scene); // paused timeline with the scene fades already on it
              // … your tweens at absolute times …
              kit.lowerThird(tl, scene); // layout "full" only
              kit.finish(tl, scene);
              window.__timelines = window.__timelines || {};
              window.__timelines['{$id}'] = tl;
            })();
          </script>
        </body>
        </html>
        ```

        Replace DURATION with the scene length you are given. `scene` has duration, fps, fadeIn, fadeOut (seconds),
        colorPrimary, colorBackground, colorText, fontHeading, fontBody, section and onScreenText; #fade, the fades and
        the lower third (#lower-third) come from _shared/scene.js: do not restyle or animate them yourself.

        The rules, all checked on the whole file, raw (comments, CSS, attribute values and strings inside scripts
        included):
        - The prefix: the file starts with exactly the five lines of the skeleton, in that order: <!DOCTYPE html>,
          <html …>, <head> (no attributes), the Content-Security-Policy meta and the guard.js script, both byte for
          byte as written. Only whitespace between them: no byte order mark, no comment, nothing else before the
          guard script. <html> carries only lang (letters and hyphens) and data-composition-variables (single-quoted,
          a JSON array with no <, > or & inside, as in the skeleton), each at most once; no other attribute.
        - Styles: {$import} is the first statement of the first <style>. Never use <link>.
        - Size: aim for under {$targetKb} KB; the hard limit is {$maxKib} KiB.
        - One file: no images, fonts or scripts of your own besides inline code. Draw everything with HTML/CSS, inline
          SVG, canvas or three.js. Fonts: only the ones of the brand (below).
        - No URL anywhere: never write "http:", "https:", "ws:" or "wss:" (not even as a word before a colon, e.g. no
          object key named ws), and no protocol-relative "//host". Start every JavaScript line comment with "// " (a
          space after the slashes). The only exception are these XML namespace names, each written as one whole quoted
          literal ('…', "…" or `…`) with no + right before or after it: http://www.w3.org/2000/svg,
          http://www.w3.org/1999/xlink, http://www.w3.org/1999/xhtml, http://www.w3.org/1998/Math/MathML,
          http://www.w3.org/2000/xmlns/, http://www.w3.org/XML/1998/namespace. Write SVG as markup inside the HTML
          where you can; in a script use var SVG_NS = 'http://www.w3.org/2000/svg'; document.createElementNS(SVG_NS, 'line').
        - Refused elements, anywhere (comments and script strings included): <base, <iframe, <frame, <frameset,
          <object, <embed, <form, <portal, <link, and <a> with href or xlink:href. Also refused anywhere: <math>,
          <foreignObject> and <desc>, and a <script> or <title> inside <svg> (draw SVG with plain elements and drive it
          from the scripts outside it).
        - Operators in scripts: always put spaces around them (write a && b, i < n, x & mask). Inside a script, "<" or
          "&" followed by a letter, "#" or "/" is refused. For the same reason no markup in script strings: build
          elements with document.createElement and document.createElementNS and set textContent, never innerHTML or
          other strings holding tags such as '<div>' or '</p>'.
        - Attributes: no inline event handlers (no onload=, onclick=, onerror=, onbegin= or any other on…= attribute;
          add listeners from a script). No javascript: or vbscript: values. No target or formtarget attribute. No
          http-equiv except on the Content-Security-Policy meta of the prefix. Never write srcdoc. In attribute values
          the only named character references allowed are &amp; &lt; &gt; &quot; &apos; &nbsp; (numeric ones are fine):
          write R&amp;D, never R&D. A charset attribute may only say utf-8.
        - Comments: only <!-- text --> (never <!-->, <!---> or --!>), and never <!-- inside a script.
        - Scripts: type absent, text/javascript or module. src only _vendor/gsap.min.js, _shared/scene.js (files under
          _vendor/ or _shared/); no href on a script. Modules import only {$three} or ./_shared/… files, as string
          literals.
        - These words must not appear in any script, not even in a comment or a string (case-sensitive, whole words):
          location, window.open, open( (so not xhr.open( either), navigation, RTCPeerConnection,
          webkitRTCPeerConnection, document.write, Worker, SharedWorker, ServiceWorker, serviceWorker, importScripts,
          eval, Function(, httpEquiv, speculationrules, importmap. Never write \\u escapes of ASCII letters, digits, _
          or \$ (write the character itself).
        - No storage and no network: indexedDB, caches, localStorage, sessionStorage and navigator.storage are
          undefined; fetch, XMLHttpRequest, WebSocket and the like are blocked. Any console error, uncaught exception or
          blocked request fails the render: never call console.error, and guard every value you read.
        - Exactly one data-duration="…" (double quotes) and exactly one data-composition-id in the whole file, both on
          the root element with data-composition-id="{$id}". Never write the words data-duration or
          data-composition-id anywhere else: not in a comment, not in a script, not in a string (read the scene length
          from scene.duration).

        # Look
        - Frame 1920×1080. Keep everything that matters inside the safe area: 96 px from the left and right edges,
          54 px from the top and bottom (CSS variables --safe-x and --safe-y).
        - Use the channel brand: background var(--color-background), accents var(--color-primary), text
          var(--color-text) (in script: scene.colorBackground, scene.colorPrimary, scene.colorText; rgb of the
          background: var(--color-background-rgb)); fonts var(--font-heading) and var(--font-body) only (Inter is
          installed; never load another font). Derive extra shades from these colours (opacity, mixes), no new hues
          that clash with them.
        - Clean editorial explainer style, flat or lightly shaded, readable on a phone. Labels in English, short,
          at least 34 px. Put text on the page only with textContent (never innerHTML for any value from variables).
        - Layout "full": the animation uses the whole frame. When there is on-screen text, keep the lower-third zone
          free of anything important (x 96–1500, y 780–970) and call kit.lowerThird(tl, scene).
        - Layout "right": the animation lives in the right half (x 960–1824). The left half (x 96–900) shows a title in
          var(--font-heading), bold, 72–88 px, at most 3 lines: the on-screen text, or the section when there is
          none. Reveal it with the timeline; do not call kit.lowerThird (the title replaces it).
        - Nothing important during the fade in at the start or the fade out at the end. Every frame between them must
          look finished: build the picture up quickly, then keep it alive with slow motion tied to the narration.
        - Render time matters: animate transforms and opacity; avoid big blur or shadow filters and huge canvases.

        # Answer
        Answer with the complete page in one ```html code block and nothing else.
        PROMPT;
    }

    public function user(AnimationScene $scene): string
    {
        $words = json_encode(
            array_map(static fn (array $word): array => ['word' => $word['word'], 'start' => $word['start_s'], 'end' => $word['end_s']], $scene->words),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
        );
        $fadeIn = (int) ($scene->variables['fade_in_ms'] ?? 0);
        $fadeOut = (int) ($scene->variables['fade_out_ms'] ?? 0);

        $lines = [
            sprintf('Video: "%s" (channel "%s"). Scene %s.', $scene->title, (string) $scene->channel->name, $scene->sceneId),
            '',
            'Brief (what to show):',
            $scene->brief,
            '',
            'Layout: '.$scene->layout,
            sprintf('Scene length: %s s (%d frames at %d fps): data-duration="%s".', $scene->durationSeconds, $scene->frames, $scene->fps, $scene->durationSeconds),
            sprintf('Time limit for one render of this page: %d s.', self::deadlineSeconds($scene)),
            sprintf('Fade in: %d ms at the start. Fade out: %d ms at the end.', $fadeIn, $fadeOut),
            'Section: '.($scene->section !== '' ? $scene->section : '(none)'),
            'On-screen text: '.($scene->onScreenText !== '' ? $scene->onScreenText : '(none)'),
            '',
            'Narration of this scene:',
            $scene->narration,
            '',
            'Spoken words with their times in seconds from the first frame of the scene (time the animation to them):',
            $words,
        ];

        return implode("\n", $lines);
    }

    /**
     * The correction request: the scene again, the errors, and the previous page when the answer had one.
     *
     * After an answer cut at the output limit (`$cut`) the same request would be cut again, so the correction does
     * not resend the errors or the previous page: it says the answer ran out of output, and asks for a brief think
     * and a complete, smaller page ({@see CUT_PAGE_MAX_KB}).
     *
     * @param  list<string>  $errors
     */
    public function correction(AnimationScene $scene, ?string $previousHtml, array $errors, bool $cut = false): string
    {
        if ($cut) {
            $kb = self::CUT_PAGE_MAX_KB;

            return implode("\n", [
                $this->user($scene),
                '',
                "Your previous answer for this scene ran out of output before the page was complete, so none of it could be used.\n\n"
                ."Think briefly, then write the complete page directly: at most {$kb} KB. Use a simpler scene if needed (fewer elements and tweens), still in sync with the narration and following every rule. Answer with the complete page in one ```html code block and nothing else.",
            ]);
        }

        $list = implode("\n", array_map(
            static fn (string $error): string => '- '.mb_strimwidth(trim($error), 0, self::MAX_ERROR_CHARS, '…'),
            $errors === [] ? ['(no details)'] : $errors,
        ));

        $parts = [$this->user($scene), ''];

        if ($previousHtml === null) {
            $parts[] = "Your previous answer for this scene failed:\n{$list}\n\nWrite the page again from scratch, following every rule. Keep it well under the size limit.";
        } else {
            $parts[] = "Your previous page for this scene was rejected with these errors:\n{$list}\n\nFix every error and answer with the complete corrected page. The previous page:";
            $parts[] = "```html\n{$previousHtml}\n```";
        }

        return implode("\n", $parts);
    }

    /**
     * The renderer's time limit of one render of the scene (its defaults: 60 s + 3 s per scene second).
     */
    public static function deadlineSeconds(AnimationScene $scene): int
    {
        return (int) ceil(self::DEADLINE_BASE_SECONDS + self::DEADLINE_SECONDS_PER_SCENE_SECOND * (float) $scene->durationSeconds);
    }
}
