<?php

declare(strict_types=1);

namespace App\Domain\Animations\Pilot;

/**
 * Cheap checks of a `generated_animation` page in PHP (decision 110), made before the renderer sees it. The renderer
 * is the single source of truth for the page rules (`renderer/lib/generated.mjs`, `PAGE_RULES`; README of
 * `templates/hyperframes/generated_animation/landscape/`): its `/lint` checks every rule and the folder, and its
 * findings go back to Claude. Here only what is cheap and catches most slips of the model without a renderer round
 * trip, with the renderer's rule names:
 *
 * - `html_block` ({@see extract()}): the answer holds exactly one fenced ```html block;
 * - `page_too_large`: at most {@see MAX_BYTES} bytes (200 KiB);
 * - `bom`, `head_start`, `html_attribute`, `csp_meta`, `guard_script`: the exact prefix — `<!DOCTYPE html>` (any
 *   case), `<html …>`, `<head>`, {@see CSP_META}, {@see GUARD_SCRIPT}, separated only by HTML whitespace (tab, LF, FF,
 *   CR, space); only the first broken one is reported, as the renderer does. `<html>` may carry only `lang`
 *   (`[A-Za-z-]{1,20}`) and `data-composition-variables` (single-quoted JSON array without `<`, `>` or `&`), each at
 *   most once (`html_attribute`, T24e H-A);
 * - `root_duration` ({@see durationIssue()}, used when the page is written): exactly one `data-duration` and one
 *   `data-composition-id` in the whole file, comments and scripts included, any case.
 *
 * One rule is the pilot's own, because the renderer cannot see it: `determinism` refuses clocks, timers and unseeded
 * randomness ({@see CLOCK_TOKENS}) inside `<script>` bodies, with JavaScript comments masked (a frame must be a
 * function of the seek time alone). Text outside scripts (an HTML comment that says "no Math.random") is not looked at.
 *
 * The files around the page (`guard.js`, `_shared/`, `media/`) are written by Laravel, never by Claude.
 */
final class GeneratedPage
{
    public const string TEMPLATE_KEY = 'generated_animation';

    /** `data-composition-id` of the root, and the key of `window.__timelines` and `window.__hf.buildReady`. */
    public const string COMPOSITION_ID = 'generated_animation';

    public const string CSP = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:";

    public const string CSP_META = '<meta http-equiv="Content-Security-Policy" content="'.self::CSP.'">';

    public const string GUARD_FILE = 'guard.js';

    public const string GUARD_SCRIPT = '<script src="guard.js"></script>';

    /** First statement of the page's first `<style>` (`<link>` is refused by the renderer). */
    public const string SHARED_CSS_IMPORT = '@import url("_shared/scene.css");';

    public const string THREE_MODULE = './_vendor/three/three.module.js';

    /** Hard limit of the renderer (`page_too_large`): 200 KiB. */
    public const int MAX_BYTES = 204_800;

    /** Size the prompt asks for (a page this big is already a lot of hand-written animation). */
    public const int TARGET_BYTES = 40_960;

    public const array LAYOUTS = ['full', 'right'];

    public const string DEFAULT_LAYOUT = 'full';

    public const int BRIEF_MIN = 20;

    public const int BRIEF_MAX = 1500;

    /** Clocks, timers and unseeded randomness refused in scripts (rule `determinism`), with their patterns. */
    public const array CLOCK_TOKENS = [
        'Math.random' => '/\bMath\s*\.\s*random\b/',
        'Date' => '/\bDate\b/',
        'performance.now' => '/\bperformance\s*\.\s*now\b/',
        'requestAnimationFrame' => '/\brequestAnimationFrame\b/',
        'setTimeout' => '/\bsetTimeout\b/',
        'setInterval' => '/\bsetInterval\b/',
        'setAnimationLoop' => '/\bsetAnimationLoop\b/',
        'gsap.delayedCall' => '/\bgsap\s*\.\s*delayedCall\b/',
    ];

    /** HTML whitespace (never `\s`, which also matches U+00A0 and other characters the HTML parser keeps). */
    private const string HTML_SPACE = "\t\n\f\r ";

    /**
     * The HTML of the answer's single fenced ```html block.
     *
     * @throws PageRejected when the answer has no ```html block, or more than one fenced block
     */
    public static function extract(string $answer): string
    {
        preg_match_all('/^[ \t]*```[ \t]*([A-Za-z0-9_-]*)[ \t]*\r?\n(.*?)\r?\n[ \t]*```[ \t]*$/ms', $answer, $blocks, PREG_SET_ORDER);

        $html = array_values(array_filter($blocks, static fn (array $block): bool => strtolower($block[1]) === 'html'));

        if (count($blocks) !== 1 || count($html) !== 1) {
            throw new PageRejected([new PageIssue('html_block', sprintf(
                'Answer with exactly one fenced ```html block and nothing else in a code fence (found %d fenced block(s), %d of them html).',
                count($blocks),
                count($html),
            ))]);
        }

        return $html[0][2];
    }

    /**
     * @return list<PageIssue> empty when the page passes the PHP checks (the renderer's `/lint` checks the rest)
     */
    public static function check(string $html): array
    {
        $issues = [];

        if (strlen($html) > self::MAX_BYTES) {
            $issues[] = new PageIssue('page_too_large', sprintf('index.html is %d bytes; at most %d bytes (200 KiB). Aim for under 40 KB.', strlen($html), self::MAX_BYTES));
        }

        $prefix = self::prefix($html);
        if ($prefix !== null) {
            $issues[] = $prefix;
        }

        array_push($issues, ...self::determinism($html));

        return $issues;
    }

    /**
     * The first broken rule of the exact prefix, or null.
     */
    private static function prefix(string $html): ?PageIssue
    {
        if (str_starts_with($html, "\u{FEFF}")) {
            return new PageIssue('bom', 'The page must not start with a byte order mark (save it as UTF-8 without BOM).', 1);
        }

        $fail = static fn (string $rule, string $message, int $offset): PageIssue => new PageIssue($rule, $message, self::line($html, $offset));

        if (strtolower(substr($html, 0, 15)) !== '<!doctype html>') {
            return $fail('head_start', 'The page must start with <!DOCTYPE html>, with nothing before it (no comment, no whitespace).', 0);
        }

        $at = self::skipSpace($html, 15);
        $root = strtolower(substr($html, $at, 5)) === '<html' ? self::startTag($html, $at, 5) : null;
        if ($root === null) {
            return $fail('head_start', 'After <!DOCTYPE html> only whitespace, then <html …> (no comment).', $at);
        }

        $problem = self::htmlAttributeProblem($root);
        if ($problem !== null) {
            return $fail('html_attribute', $problem, $at);
        }

        $at = self::skipSpace($html, $root['end']);
        if (strtolower(substr($html, $at, 6)) !== '<head>') {
            return $fail('head_start', 'After <html …> only whitespace, then <head> (no attributes, no comment).', $at);
        }

        $at = self::skipSpace($html, $at + 6);
        if (substr($html, $at, strlen(self::CSP_META)) !== self::CSP_META) {
            return $fail('csp_meta', 'The first element of <head> must be exactly '.self::CSP_META.' (only whitespace before it).', $at);
        }

        $at = self::skipSpace($html, $at + strlen(self::CSP_META));
        if (substr($html, $at, strlen(self::GUARD_SCRIPT)) !== self::GUARD_SCRIPT) {
            return $fail('guard_script', 'The second element of <head> must be exactly '.self::GUARD_SCRIPT.' (only whitespace before it).', $at);
        }

        return null;
    }

    /**
     * One issue per clock token found in a `<script>` body (comments masked), at its first occurrence.
     *
     * @return list<PageIssue>
     */
    private static function determinism(string $html): array
    {
        $found = [];

        foreach (self::scriptBodies($html) as [$body, $bodyStart]) {
            $code = self::maskComments($body);

            foreach (self::CLOCK_TOKENS as $token => $pattern) {
                if (! isset($found[$token]) && preg_match($pattern, $code, $match, PREG_OFFSET_CAPTURE) === 1) {
                    $found[$token] = new PageIssue('determinism', sprintf(
                        '%s is not allowed in scripts (also not in strings): every frame must be a function of the seek time alone (use the GSAP timeline, hf-seek and a seeded PRNG).',
                        $token,
                    ), self::line($html, $bodyStart + $match[0][1]));
                }
            }
        }

        return array_values($found);
    }

    /**
     * The body of every `<script …>` start tag (wherever it is), up to the next `</script` followed by HTML
     * whitespace, `/` or `>`, or the end of the file; with the offset where it starts.
     *
     * @return list<array{0: string, 1: int}>
     */
    private static function scriptBodies(string $html): array
    {
        preg_match_all('~<script(?=[\t\n\f\r />])~i', $html, $tags, PREG_OFFSET_CAPTURE);
        $bodies = [];

        foreach ($tags[0] as [, $offset]) {
            $start = self::startTag($html, $offset, 7)['end'] ?? null;
            if ($start === null) {
                continue;
            }

            $end = preg_match('~</script(?=[\t\n\f\r />])~i', $html, $close, PREG_OFFSET_CAPTURE, $start) === 1 ? $close[0][1] : strlen($html);
            $bodies[] = [substr($html, $start, $end - $start), $start];
        }

        return $bodies;
    }

    /**
     * The start tag at `$offset` whose name is `$nameLength` bytes long (`<html`, `<script`), tokenized as the
     * renderer does (`readStartTag` of `lib/generated.mjs`, which follows the HTML tokenizer): `/` between
     * attributes is skipped, names run up to whitespace, `/`, `>` or `=`, values are double-quoted, single-quoted or
     * unquoted (a quoted value may hold `>` and newlines), names are lower-cased (ASCII), and the first of repeated
     * attributes wins (the others are listed in `duplicates`). Null when the name goes on (another element) or the
     * file ends inside the tag.
     *
     * @return array{end: int, attributes: list<array{name: string, raw: string, quote: string}>, duplicates: list<string>}|null
     */
    private static function startTag(string $html, int $offset, int $nameLength): ?array
    {
        $length = strlen($html);
        $at = $offset + $nameLength;

        if ($at >= $length || ! str_contains(self::HTML_SPACE.'/>', $html[$at])) {
            return null;
        }

        $attributes = [];
        $duplicates = [];
        $seen = [];
        $add = static function (string $name, string $raw, string $quote) use (&$attributes, &$duplicates, &$seen): void {
            $name = strtolower($name);

            if (isset($seen[$name])) {
                $duplicates[] = $name;

                return;
            }

            $seen[$name] = true;
            $attributes[] = ['name' => $name, 'raw' => $raw, 'quote' => $quote];
        };

        while (true) {
            while ($at < $length && ($html[$at] === '/' || str_contains(self::HTML_SPACE, $html[$at]))) {
                $at++;
            }

            if ($at >= $length) {
                return null;
            }

            if ($html[$at] === '>') {
                return ['end' => $at + 1, 'attributes' => $attributes, 'duplicates' => $duplicates];
            }

            $name = $html[$at];
            $at++;
            $run = strcspn($html, self::HTML_SPACE.'/>=', $at);
            $name .= substr($html, $at, $run);
            $at = self::skipSpace($html, $at + $run);

            if (($html[$at] ?? '') !== '=') {
                $add($name, '', '');

                continue;
            }

            $at = self::skipSpace($html, $at + 1);
            $quote = $html[$at] ?? '';

            if ($quote === '"' || $quote === "'") {
                $close = strpos($html, $quote, $at + 1);

                if ($close === false) {
                    return null;
                }

                $add($name, substr($html, $at + 1, $close - $at - 1), $quote);
                $at = $close + 1;

                continue;
            }

            $run = strcspn($html, self::HTML_SPACE.'>', $at);
            $add($name, substr($html, $at, $run), '');
            $at += $run;
        }
    }

    /**
     * `<html>` may carry only `lang` and `data-composition-variables`, each at most once (T24e H-A): `lang` matches
     * `[A-Za-z-]{1,20}`; `data-composition-variables` is single-quoted, a JSON array, with no `<`, `>` or `&` (the
     * double quotes of its JSON are the only quotes of the other kind allowed). No `<html>` attribute can then look
     * like markup to any reader. The renderer's wording, first problem only.
     *
     * @param  array{end: int, attributes: list<array{name: string, raw: string, quote: string}>, duplicates: list<string>}  $root
     */
    private static function htmlAttributeProblem(array $root): ?string
    {
        if ($root['duplicates'] !== []) {
            return sprintf('<html> repeats %s', $root['duplicates'][0]);
        }

        foreach ($root['attributes'] as $attribute) {
            if ($attribute['name'] === 'lang') {
                if (preg_match('/^[A-Za-z-]{1,20}$/D', $attribute['raw']) !== 1) {
                    return sprintf('<html lang> must be letters and hyphens only (1 to 20), e.g. lang="en"; got %s', json_encode(mb_substr($attribute['raw'], 0, 30), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                }

                continue;
            }

            if ($attribute['name'] !== 'data-composition-variables') {
                return sprintf('<html> may carry only lang and data-composition-variables; refused %s', mb_substr($attribute['name'], 0, 40));
            }

            if ($attribute['quote'] !== "'") {
                return "<html data-composition-variables> must be single-quoted ('[…]'), its JSON using double quotes";
            }

            if (preg_match('/[<>&]/', $attribute['raw']) === 1) {
                return '<html data-composition-variables> may not contain <, > or &';
            }

            if (! is_array(json_decode($attribute['raw']))) {
                return '<html data-composition-variables> must be a JSON array';
            }
        }

        return null;
    }

    /**
     * The `root_duration` issue of a page with not exactly one `data-duration` and one `data-composition-id` in the
     * whole file (both counted raw and case-insensitively: comments, scripts and any quoting included), or null.
     * Laravel writes the duration into the single match, so a second mention anywhere (even in a comment) could not
     * be told apart from the root's.
     */
    public static function durationIssue(string $html): ?PageIssue
    {
        $counts = [];
        $lines = [];

        foreach (['data-duration', 'data-composition-id'] as $word) {
            $found = preg_match_all('/'.$word.'/i', $html, $matches, PREG_OFFSET_CAPTURE);
            $counts[$word] = (int) $found;

            if ($found > 1) {
                $lines[] = self::line($html, $matches[0][1][1]);
            }
        }

        if ($counts['data-duration'] === 1 && $counts['data-composition-id'] === 1) {
            return null;
        }

        return new PageIssue('root_duration', sprintf(
            'The page must have exactly one data-duration and one data-composition-id in the whole file, comments, scripts and strings included (found %d and %d): write each only once, on the root element (<div id="root" data-composition-id="%s" … data-duration="…">), never in a comment or a script (read the length from SceneKit.common(…).duration).',
            $counts['data-duration'],
            $counts['data-composition-id'],
            self::COMPOSITION_ID,
        ), $lines[0] ?? null);
    }

    /**
     * The script with its `//` and `/* *\/` comments replaced by spaces (newlines kept, so offsets and lines stay);
     * strings and template literals are left as they are.
     */
    private static function maskComments(string $code): string
    {
        $length = strlen($code);
        $out = $code;
        $quote = null;

        for ($at = 0; $at < $length; $at++) {
            $char = $code[$at];

            if ($quote !== null) {
                if ($char === '\\') {
                    $at++;
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === '"' || $char === "'" || $char === '`') {
                $quote = $char;

                continue;
            }

            if ($char !== '/' || $at + 1 >= $length) {
                continue;
            }

            if ($code[$at + 1] === '/') {
                $end = strpos($code, "\n", $at);
                $end = $end === false ? $length : $end;
            } elseif ($code[$at + 1] === '*') {
                $end = strpos($code, '*/', $at + 2);
                $end = $end === false ? $length : $end + 2;
            } else {
                continue;
            }

            for ($mask = $at; $mask < $end; $mask++) {
                if ($out[$mask] !== "\n") {
                    $out[$mask] = ' ';
                }
            }
            $at = $end - 1;
        }

        return $out;
    }

    private static function skipSpace(string $html, int $offset): int
    {
        return $offset >= strlen($html) ? $offset : $offset + strspn($html, self::HTML_SPACE, $offset);
    }

    private static function line(string $html, int $offset): int
    {
        return substr_count(substr($html, 0, $offset), "\n") + 1;
    }
}
