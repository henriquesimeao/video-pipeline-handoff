<?php

declare(strict_types=1);

use App\Domain\Animations\Pilot\GeneratedPage;
use App\Domain\Animations\Pilot\PageIssue;
use App\Domain\Animations\Pilot\PageRejected;
use Tests\Support\AnthropicFakes;

/**
 * @return list<string>
 */
function pageRules(string $html): array
{
    return array_map(static fn (PageIssue $issue): string => $issue->rule, GeneratedPage::check($html));
}

describe('GeneratedPage::check', function (): void {
    it('accepts the renderer\'s sample pages (GSAP + SVG, and three.js)', function (string $sample): void {
        // Byte copies of renderer/tests/fixtures/generated/{svg,three}/index.html (T24b/T24c).
        $page = (string) file_get_contents(base_path("tests/Fixtures/animation/generated/{$sample}/index.html"));

        expect($page)->toStartWith('<!DOCTYPE html>')
            ->and(GeneratedPage::check($page))->toBe([]);
    })->with(['svg', 'three']);

    it('accepts the fake page of the tests', function (): void {
        expect(GeneratedPage::check(AnthropicFakes::page()))->toBe([]);
    });

    it('refuses a page above 200 KiB', function (): void {
        $big = AnthropicFakes::page(body: '<div class="layer">'.str_repeat('a', GeneratedPage::MAX_BYTES).'</div>');
        $limit = AnthropicFakes::page(body: '<div class="layer">'.str_repeat('a', GeneratedPage::MAX_BYTES - strlen(AnthropicFakes::page(body: '<div class="layer"></div>'))).'</div>');

        expect(GeneratedPage::MAX_BYTES)->toBe(204_800)
            ->and(strlen($limit))->toBe(GeneratedPage::MAX_BYTES)
            ->and(pageRules($big))->toBe(['page_too_large'])
            ->and(pageRules($limit))->toBe([]);
    });

    it('refuses a byte order mark', function (): void {
        expect(pageRules("\u{FEFF}".AnthropicFakes::page()))->toBe(['bom']);
    });

    it('requires the exact start: doctype, html, head', function (string $page): void {
        expect(pageRules($page))->toBe(['head_start']);
    })->with([
        'whitespace before the doctype' => [' '.AnthropicFakes::page()],
        'comment before the doctype' => ['<!-- x -->'.AnthropicFakes::page()],
        'no doctype' => [str_replace('<!DOCTYPE html>', '', AnthropicFakes::page())],
        'comment after the doctype' => [str_replace('<!DOCTYPE html>', '<!DOCTYPE html><!-- x -->', AnthropicFakes::page())],
        'other element than html' => [str_replace('<html lang="en"', '<htmlx lang="en"', AnthropicFakes::page())],
        'head with attributes' => [str_replace('<head>', '<head id="h">', AnthropicFakes::page())],
        'no-break space before head' => [str_replace("\n<head>", "\u{00A0}<head>", AnthropicFakes::page())],
    ]);

    it('accepts any doctype case and html attributes on several lines', function (): void {
        $page = str_replace(['<!DOCTYPE html>', '<html lang="en"'], ['<!doctype HTML>', "<html\n  LANG=\"pt-BR\""], AnthropicFakes::page());

        expect(GeneratedPage::check($page))->toBe([]);
    });

    it('accepts an html tag with only lang, only the variables, or nothing', function (string $tag): void {
        $page = (string) preg_replace('/<html[^>]*data-composition-variables=\'[^\']*\'>/', $tag, AnthropicFakes::page());

        expect($page)->toContain($tag)
            ->and(GeneratedPage::check($page))->toBe([]);
    })->with([
        'lang only' => ['<html lang="en">'],
        'variables only' => ['<html data-composition-variables=\'[{"id":"x","type":"number","default":1}]\'>'],
        'empty array' => ['<html data-composition-variables=\'[]\'>'],
        'bare' => ['<html>'],
    ]);

    it('refuses an html attribute other than lang and the variables, or a bad value (html_attribute)', function (string $tag, string $message): void {
        $page = (string) preg_replace('/<html[^>]*data-composition-variables=\'[^\']*\'>/', $tag, AnthropicFakes::page());
        $issues = GeneratedPage::check($page);

        expect(array_map(static fn (PageIssue $issue): string => $issue->rule, $issues))->toBe(['html_attribute'])
            ->and($issues[0]->message)->toContain($message)
            ->and($issues[0]->line)->toBe(2);
    })->with([
        'class' => ['<html lang="en" class="dark">', 'may carry only lang and data-composition-variables; refused class'],
        'event handler' => ['<html lang="en" onload="x()">', 'refused onload'],
        'style' => ['<html style="color: red">', 'refused style'],
        'title with a >' => ['<html lang="en" title="a > b">', 'refused title'],
        'repeated lang' => ['<html lang="en" lang="fr">', '<html> repeats lang'],
        'repeated, other case' => ['<html lang="en" LANG="fr">', '<html> repeats lang'],
        'repeated variables' => ['<html data-composition-variables=\'[]\' data-composition-variables=\'[]\'>', '<html> repeats data-composition-variables'],
        'lang with a digit' => ['<html lang="en1">', '<html lang> must be letters and hyphens only (1 to 20)'],
        'lang too long' => ['<html lang="'.str_repeat('a', 21).'">', '<html lang> must be letters and hyphens only (1 to 20)'],
        'empty lang' => ['<html lang="">', '<html lang> must be letters and hyphens only'],
        'lang without a value' => ['<html lang>', '<html lang> must be letters and hyphens only'],
        'lang with a trailing newline' => ["<html lang=\"en\n\">", '<html lang> must be letters and hyphens only'],
        'lang unquoted markup' => ['<html lang=en"x>', '<html lang> must be letters and hyphens only'],
        'variables double-quoted' => ['<html data-composition-variables="[]">', "must be single-quoted ('[…]')"],
        'variables unquoted' => ['<html data-composition-variables=[]>', 'must be single-quoted'],
        'variables with <' => ['<html data-composition-variables=\'[{"label":"a<b"}]\'>', 'may not contain <, > or &'],
        'variables with >' => ['<html data-composition-variables=\'[{"label":"a>b"}]\'>', 'may not contain <, > or &'],
        'variables with &' => ['<html data-composition-variables=\'[{"label":"R&amp;D"}]\'>', 'may not contain <, > or &'],
        'variables an object' => ['<html data-composition-variables=\'{"id":"x"}\'>', 'must be a JSON array'],
        'variables not JSON' => ['<html data-composition-variables=\'[{id:"x"}]\'>', 'must be a JSON array'],
        'variables a string' => ['<html data-composition-variables=\'"x"\'>', 'must be a JSON array'],
        'variables empty' => ['<html data-composition-variables=\'\'>', 'must be a JSON array'],
    ]);

    it('reads the html tag like the HTML tokenizer: a slash separates attributes, a quoted value may hold newlines', function (): void {
        $tag = "<html lang=\"en\"/data-composition-variables='[\n  {\"id\":\"x\"}\n]'>";
        $page = (string) preg_replace('/<html[^>]*data-composition-variables=\'[^\']*\'>/', $tag, AnthropicFakes::page());

        expect($page)->toContain($tag)
            ->and(GeneratedPage::check($page))->toBe([]);
    });

    it('reports the html_attribute before the head rules', function (): void {
        $page = str_replace(['<html lang="en"', '<head>'], ['<html lang="en" id="x"', '<header>'], AnthropicFakes::page());

        expect(pageRules($page))->toBe(['html_attribute']);
    });

    it('requires the CSP meta first in head, exactly', function (string $page): void {
        expect(pageRules($page))->toBe(['csp_meta']);
    })->with([
        'missing' => [str_replace(GeneratedPage::CSP_META, '', AnthropicFakes::page())],
        'other policy' => [str_replace("'self' blob:", 'blob:', AnthropicFakes::page())],
        'self-closing' => [str_replace(GeneratedPage::CSP_META, substr(GeneratedPage::CSP_META, 0, -1).' />', AnthropicFakes::page())],
        'after the charset meta' => [str_replace("<head>\n", "<head>\n<meta charset=\"utf-8\">\n", AnthropicFakes::page())],
        'comment before it' => [str_replace("<head>\n", "<head>\n<!-- x -->\n", AnthropicFakes::page())],
    ]);

    it('requires guard.js right after the CSP meta, exactly', function (string $page): void {
        expect(pageRules($page))->toBe(['guard_script']);
    })->with([
        'missing' => [str_replace(GeneratedPage::GUARD_SCRIPT, '', AnthropicFakes::page())],
        './guard.js' => [str_replace('src="guard.js"', 'src="./guard.js"', AnthropicFakes::page())],
        'comment before it' => [str_replace(GeneratedPage::CSP_META, GeneratedPage::CSP_META.'<!-- x -->', AnthropicFakes::page())],
    ]);

    it('leaves the other page rules to the renderer', function (): void {
        // A <link>, a URL and no data-duration are refused by /lint, not here.
        $page = str_replace(' data-duration="5"', '', AnthropicFakes::page(body: '<link rel="stylesheet" href="https://x.test/a.css">'));

        expect(GeneratedPage::check($page))->toBe([]);
    });

    it('refuses clocks, timers and unseeded randomness in scripts', function (string $code, string $token): void {
        $issues = GeneratedPage::check(AnthropicFakes::page(script: $code));

        expect(array_map(static fn (PageIssue $issue): string => $issue->rule, $issues))->toBe(['determinism'])
            ->and($issues[0]->message)->toStartWith($token.' is not allowed')
            ->and($issues[0]->line)->toBeGreaterThan(20);
    })->with([
        ['var r = Math.random();', 'Math.random'],
        ['var d = Date.now();', 'Date'],
        ['var d = new Date();', 'Date'],
        ['var p = performance . now();', 'performance.now'],
        ['requestAnimationFrame(function () {});', 'requestAnimationFrame'],
        ['setTimeout(function () {}, 10);', 'setTimeout'],
        ['setInterval(function () {}, 10);', 'setInterval'],
        ['renderer.setAnimationLoop(draw);', 'setAnimationLoop'],
        ['gsap.delayedCall(1, f);', 'gsap.delayedCall'],
        ["var label = 'Date of the patent';", 'Date'],
    ]);

    it('finds them in module scripts too, with their line', function (): void {
        $page = str_replace('</body>', "<script type=\"module\">\nimport * as THREE from './_vendor/three/three.module.js';\nconst r = Math.random();\n</script>\n</body>", AnthropicFakes::page());
        $issues = GeneratedPage::check($page);
        $line = substr_count(substr($page, 0, (int) strpos($page, 'Math.random')), "\n") + 1;

        expect($issues)->toHaveCount(1)
            ->and($issues[0]->line)->toBe($line);
    });

    it('ignores those names in JavaScript comments and outside scripts', function (): void {
        $page = AnthropicFakes::page(
            body: '<!-- no Math.random(), no setTimeout() here --><div class="layer">Date</div>',
            script: "// never Math.random() here\n/* nor setTimeout()\n or Date */ tl.to('#dot', { opacity: 1 }, 1); // performance.now()",
        );

        expect(GeneratedPage::check($page))->toBe([]);
    });

    it('does not take // inside a string for a comment', function (): void {
        expect(pageRules(AnthropicFakes::page(script: "var s = 'a // b'; var r = Math.random();")))->toBe(['determinism']);
    });
});

describe('GeneratedPage::durationIssue', function (): void {
    it('accepts a page with one data-duration and one data-composition-id', function (): void {
        expect(GeneratedPage::durationIssue(AnthropicFakes::page()))->toBeNull();
    });

    it('refuses any other count, anywhere in the file, in any case', function (string $page, int $durations, int $ids): void {
        $issue = GeneratedPage::durationIssue($page);

        expect($issue?->rule)->toBe('root_duration')
            ->and($issue->message)->toContain(sprintf('(found %d and %d)', $durations, $ids));
    })->with([
        'duration in an html comment' => [str_replace('<div class="layer fade"', '<!-- data-duration="5" --><div class="layer fade"', AnthropicFakes::page(body: '<div class="layer fade"></div>')), 2, 1],
        'duration in a script' => [AnthropicFakes::page(script: "var d = 'data-duration';"), 2, 1],
        'duration in upper case' => [AnthropicFakes::page(script: '// DATA-DURATION is set by Laravel'), 2, 1],
        'duration in a style comment' => [str_replace('</style>', "/* data-duration */\n</style>", AnthropicFakes::page()), 2, 1],
        'second duration on another element' => [AnthropicFakes::page(body: '<div data-duration="2"></div>'), 2, 1],
        'composition id in a comment' => [AnthropicFakes::page(body: '<!-- data-composition-id -->'), 1, 2],
        'composition id in a script' => [AnthropicFakes::page(script: "var id = 'data-composition-id';"), 1, 2],
        'composition id in mixed case' => [AnthropicFakes::page(body: '<div Data-Composition-Id="other"></div>'), 1, 2],
        'both' => [AnthropicFakes::page(script: '// data-duration data-composition-id'), 2, 2],
        'no duration' => [str_replace(' data-duration="5"', '', AnthropicFakes::page()), 0, 1],
        'no composition id' => [str_replace(' data-composition-id="generated_animation"', '', AnthropicFakes::page()), 1, 0],
    ]);

    it('gives the line of the second occurrence', function (): void {
        $page = AnthropicFakes::page(script: '// data-duration');
        $line = substr_count(substr($page, 0, (int) strrpos($page, 'data-duration')), "\n") + 1;

        expect(GeneratedPage::durationIssue($page)?->line)->toBe($line);
    });
});

describe('GeneratedPage::extract', function (): void {
    it('returns the single html block', function (): void {
        expect(GeneratedPage::extract(AnthropicFakes::answer('<p>page</p>')))->toBe('<p>page</p>');
    });

    it('refuses an answer without exactly one fenced html block', function (string $answer): void {
        try {
            GeneratedPage::extract($answer);
            $this->fail('No rejection.');
        } catch (PageRejected $rejected) {
            expect($rejected->issues[0]->rule)->toBe('html_block');
        }
    })->with([
        'no block' => ['<html></html>'],
        'two html blocks' => ["```html\n<p>a</p>\n```\n\n```html\n<p>b</p>\n```"],
        'html and js' => ["```html\n<p>a</p>\n```\n\n```js\nx()\n```"],
        'other language' => ["```xml\n<p>a</p>\n```"],
    ]);
});
