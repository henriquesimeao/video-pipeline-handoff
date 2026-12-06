import { lstat, mkdir, readdir, readFile, stat } from 'node:fs/promises';
import path from 'node:path';
import { compositionDurationSeconds, compositionRootAttributes, VENDOR_DIR } from './composition.mjs';
import { HttpError } from './errors.mjs';
import { SHARED_DIR, TEMPLATES_ROOT } from './templates.mjs';

/**
 * `generated_animation` pages (decision 110, T24b/T24c/T24e): an `index.html` written by Claude (T24a), HyperFrames only.
 * The template folder (`templates/hyperframes/generated_animation/landscape/`) holds no `index.html`, only `guard.js`
 * (the network guard) and a README; Laravel writes the scene folder: the generated `index.html`, `guard.js`, `_shared/`
 * and optional `media/`. The service renders, snapshots and lints a copy of that folder with `_vendor/` (GSAP +
 * three.js) installed in the copy.
 *
 * The page is untrusted code, so the service checks its shape ({@link checkGeneratedPage}, {@link checkGeneratedFolder})
 * at submit, at job start, `/lint` and `/snapshots` (422 `invalid_composition`, the message naming the rules), and the
 * browser keeps it off the network twice: the CSP meta ({@link CSP_META}) and `guard.js`, which also checks at run time
 * that the browser parsed them where the static rules expect them. These are defence in depth: the container's network
 * isolation (decision 111) is the boundary. Static rules cannot follow names computed at run time
 * (`window['loc' + 'ation']`) or escapes inside strings (`'\x6c'`); the runtime guard and the isolation cover those.
 *
 * The rules are written for the HTML parser, not for a tolerant reading: the page must **start** with an exact prefix
 * (no comment, no BOM, only HTML whitespace, `<html>` with only `lang` and `data-composition-variables`), and every
 * other rule looks at the whole file, raw (comments, `<style>`, `<textarea>`, strings inside scripts included), so no
 * construct can hide markup from them; this refuses some harmless pages, never the other way round.
 *
 * A folder is a generated page when its root `data-composition-id` is `generated_animation`, **or** the page text
 * names `generated_animation` anywhere (both compared in lower case, T24g L3), **or** it has a `guard.js` at the top (Laravel writes `guard.js` only for these
 * pages): such a page is always checked (a missing guard.js is refused, never rendered unchecked), and a generated page
 * that names another template in its root is refused for its root.
 *
 * Check, then use: the service checks the folder and renders a copy written from the bytes it checked (`index.html`) and
 * hard links of the rest. A writer that changes `_shared/` or `guard.js` between the check and the copy is not caught;
 * accepted while Laravel is the only writer of scene folders (T24e).
 */

export const GENERATED_TEMPLATE = 'generated_animation';
/** The Content-Security-Policy every generated page carries (the exact value of its CSP meta). */
export const CSP_POLICY = "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:";
/** First element of `<head>` of a generated page, exactly (byte for byte). */
export const CSP_META = `<meta http-equiv="Content-Security-Policy" content="${CSP_POLICY}">`;
/** Second element of `<head>`, exactly. */
export const GUARD_SCRIPT = '<script src="guard.js"></script>';
export const GUARD_NAME = 'guard.js';
/** Largest generated `index.html`, in bytes (200 KiB). */
export const MAX_PAGE_BYTES = 200 * 1024;
/**
 * Entries a generated scene folder may hold at its top: what Laravel writes and the `_vendor` an older service wrote
 * there (checked apart by `assertOwnVendor`). `.hyperframes/` is refused: the service renders a copy, so HyperFrames
 * never creates it in the scene folder (T24c L3).
 */
export const FOLDER_ENTRIES = new Map([
  ['index.html', 'file'], [GUARD_NAME, 'file'], [SHARED_DIR, 'directory'], ['media', 'directory'], [VENDOR_DIR, 'directory'],
]);
/** The guard Laravel copies (and the one the service compares the scene's copy with). */
export const GUARD_SOURCE = path.join(TEMPLATES_ROOT, GENERATED_TEMPLATE, 'landscape', GUARD_NAME);
/** The `_shared/` folder Laravel copies (the scene's copy must be byte-identical, T24c L3). */
export const SHARED_SOURCE = path.join(TEMPLATES_ROOT, SHARED_DIR);
/**
 * XML namespace names that may appear although they look like URLs: they are identifiers, never fetched, and a page
 * that creates SVG from a script needs `document.createElementNS('http://www.w3.org/2000/svg', …)`. Accepted only as a
 * whole quoted literal (`'…'`, `"…"` or `` `…` ``) that is not concatenated (`+` right before or after).
 */
export const XML_NAMESPACES = [
  'http://www.w3.org/2000/svg',
  'http://www.w3.org/1999/xlink',
  'http://www.w3.org/1999/xhtml',
  'http://www.w3.org/1998/Math/MathML',
  'http://www.w3.org/2000/xmlns/',
  'http://www.w3.org/XML/1998/namespace',
];
/**
 * Elements refused anywhere in the file (they navigate, embed another document, or open a connection).
 * `<a>` is refused only with an `href` (or `xlink:href`).
 */
export const REFUSED_ELEMENTS = ['base', 'iframe', 'frame', 'frameset', 'object', 'embed', 'form', 'portal', 'link'];
/**
 * Foreign content refused anywhere (M-A): `<math>` (its text integration points `mi`, `mo`, … put HTML back inside
 * MathML, where the static reading of scripts and end tags no longer holds), and the SVG HTML integration points
 * `<foreignObject>` and `<desc>` (an SVG `<title>` is refused inside `<svg>` only; in `<head>` it is the page title).
 */
export const REFUSED_FOREIGN = ['math', 'foreignobject', 'desc'];
/** Attributes `<html>` may carry (H-A): what HyperFrames reads (`data-composition-variables`) and `lang`. */
export const HTML_ATTRIBUTES = ['lang', 'data-composition-variables'];
/**
 * The root `data-duration` as the service and Laravel read and write it (M-B; `templates.mjs` and T14c/T24d use the
 * same form): lowercase, double-quoted, a plain decimal number. The page must hold exactly one case-insensitive
 * `data-duration` anywhere, and it must be this, on the composition root.
 */
export const ROOT_DURATION_PATTERN = /[\t\n\f\r ]data-duration="([0-9]+(?:\.[0-9]+)?)"/;
/**
 * JavaScript whitespace and block comments between two tokens (`window /* x *\/ . open`). JavaScript patterns use JS
 * whitespace (`\s`), which is what the JS parser skips; HTML patterns use {@link HTML_SPACE}.
 */
const JS_GAP = String.raw`(?:\s|\/\*[\s\S]*?\*\/)*`;
const js = (source) => new RegExp(source.replaceAll('_', JS_GAP));
/**
 * Tokens refused in scripts (inline `<script>` bodies), as JavaScript words (case-sensitive): navigation, other
 * windows and documents, workers, WebRTC, code from strings. The T24a prompt lists them.
 */
export const SCRIPT_TOKENS = [
  ['location', /\blocation\b/],
  ['window.open', js(String.raw`\bwindow_\._open\b`)],
  ['open(', js(String.raw`\bopen_\(`)],
  ['navigation', /\bnavigation\b/],
  ['RTCPeerConnection', /\bRTCPeerConnection\b/],
  ['webkitRTCPeerConnection', /\bwebkitRTCPeerConnection\b/],
  ['document.write', js(String.raw`\bdocument_\._write`)],
  ['Worker', /\bWorker\b/],
  ['SharedWorker', /\bSharedWorker\b/],
  ['ServiceWorker', /\b[Ss]erviceWorker/],
  ['importScripts', /\bimportScripts\b/],
  ['eval', /\beval\b/],
  ['Function(', js(String.raw`\bFunction_\(`)],
  ['httpEquiv', /\bhttpEquiv\b/],
  ['speculationrules', /speculationrules/i],
  ['importmap', /importmap/i],
];
/** `<script type>` values a page may use (absent or empty is a classic script). */
const SCRIPT_TYPES = ['', 'text/javascript', 'module'];
/** Named character references allowed in attribute values (every other one is refused; numeric ones are decoded). */
const NAMED_ENTITIES = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0' };
/** `<script src>` a generated page may use: a file under `_vendor/` or `_shared/` (optional `./`; guard.js only in the prefix). */
const SCRIPT_SOURCE = /^(?:\.\/)?(?:_vendor|_shared)\/[A-Za-z0-9_][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_][A-Za-z0-9._-]*)*$/;
/** Module specifier a generated page may import: `./_vendor/…` or `./_shared/…`. */
const MODULE_SOURCE = /^\.\/(?:_vendor|_shared)\/[A-Za-z0-9_][A-Za-z0-9._-]*(?:\/[A-Za-z0-9_][A-Za-z0-9._-]*)*$/;
/** Findings reported per rule, at most (a page full of URLs gives 10 lines, not thousands). */
const MAX_PER_RULE = 10;
/** HTML whitespace (tab, LF, FF, CR, space), never JavaScript's `\s` (which also matches U+00A0, U+FEFF, U+2028…). */
const HTML_SPACE = '\t\n\f\r ';
const isSpace = (char) => char !== undefined && HTML_SPACE.includes(char);
const isAsciiAlpha = (char) => char !== undefined && /^[A-Za-z]$/.test(char);
/** ASCII-only lower case, as the HTML tokenizer does (never `toLowerCase()`, which also folds U+212A KELVIN SIGN…). */
const lowerAscii = (text) => text.replace(/[A-Z]+/g, (letters) => letters.toLowerCase());
/** Elements whose content the HTML parser reads as text (in HTML content; `plaintext` never ends). */
const RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea', 'title', 'xmp', 'noembed', 'noframes', 'noscript', 'iframe', 'plaintext'];
/** C0 control characters other than tab, LF, FF and CR (M-E). */
const CONTROL_CHARACTERS = /[\u0000-\u0008\u000B\u000E-\u001F]/g;

/**
 * @typedef {{rule: string, message: string, line?: number}} Finding
 * @typedef {{name: string, raw: string, quote: string, value: string|null, entityError: string|null}} Attribute
 *   `value` is the decoded value (null when it holds a refused reference, see `entityError`); `quote` is `"`, `'` or
 *   `''` (unquoted)
 * @typedef {{name: string, start: number, end: number, attributes: Attribute[], duplicates: string[], selfClosing: boolean}} StartTag
 *   `duplicates`: names of attributes given more than once (the first one wins)
 */

/** 1-based line of each offset of `text`. */
function lineFinder(text) {
  const starts = [0];
  for (let index = text.indexOf('\n'); index !== -1; index = text.indexOf('\n', index + 1)) {
    starts.push(index + 1);
  }

  return (offset) => {
    let low = 0;
    let high = starts.length - 1;
    while (low < high) {
      const middle = (low + high + 1) >> 1;
      if (starts[middle] <= offset) {
        low = middle;
      } else {
        high = middle - 1;
      }
    }

    return low + 1;
  };
}

/** Short excerpt of `text` at `offset` for a message (one line, at most 80 characters). */
function excerpt(text, offset) {
  return text.slice(offset, offset + 80).split('\n')[0];
}

/**
 * Decodes the character references of an attribute value the way the HTML parser does for the references a page may
 * use: numeric ones (`&#104;`, `&#x68;`, with or without `;`) and {@link NAMED_ENTITIES} (with `;`). Any other named
 * reference makes the value refused (`entityError`): the parser would decode many of them (`&colon;`, `&sol;`,
 * `&NewLine;`…), so they could hide a URL from the rules.
 *
 * @returns {{value: string|null, entityError: string|null}}
 */
export function decodeAttributeValue(raw) {
  let error = null;
  const value = raw.replace(/&(?:#[xX]([0-9A-Fa-f]+);?|#([0-9]+);?|([A-Za-z][A-Za-z0-9]*);?)/g, (match, hex, decimal, name) => {
    if (hex !== undefined || decimal !== undefined) {
      const code = hex !== undefined ? Number.parseInt(hex, 16) : Number.parseInt(decimal, 10);
      return code > 0 && code <= 0x10ffff && !(code >= 0xd800 && code <= 0xdfff) ? String.fromCodePoint(code) : '\ufffd';
    }
    if (Object.hasOwn(NAMED_ENTITIES, name) && match.endsWith(';')) {
      return NAMED_ENTITIES[name];
    }
    error ??= match;

    return match;
  });

  return error ? { value: null, entityError: error } : { value, entityError: null };
}

/**
 * The start tag at `start` (`html[start]` is `<`, followed by an ASCII letter), tokenized as the HTML tokenizer does
 * (tag name up to whitespace, `/` or `>`, ASCII lower-cased; `/` between attributes skipped, and `/>` marks the tag
 * self-closing; attribute names up to whitespace, `/`, `>` or `=`; double-, single- and unquoted values; the first of
 * duplicated attributes wins and the others are listed in `duplicates`). Null when the file ends inside the tag (the
 * parser drops such a tag). With `html[start + 1] === '/'` it reads an end tag the same way.
 *
 * @returns {StartTag|null}
 */
export function readStartTag(html, start) {
  let at = start + 1;
  if (html[at] === '/') {
    at += 1;
  }
  let name = '';
  while (at < html.length && !isSpace(html[at]) && html[at] !== '/' && html[at] !== '>') {
    name += html[at];
    at += 1;
  }
  const attributes = [];
  const duplicates = [];
  const seen = new Set();
  const add = (attributeName, raw, quote) => {
    const lower = lowerAscii(attributeName);
    if (seen.has(lower)) {
      duplicates.push(lower);
      return;
    }
    seen.add(lower);
    attributes.push({ name: lower, raw, quote, ...decodeAttributeValue(raw) });
  };
  for (;;) {
    let slash = false;
    while (isSpace(html[at]) || html[at] === '/') {
      slash = html[at] === '/';
      at += 1;
    }
    if (at >= html.length) {
      return null;
    }
    if (html[at] === '>') {
      return { name: lowerAscii(name), start, end: at + 1, attributes, duplicates, selfClosing: slash };
    }
    let attributeName = html[at];
    at += 1;
    while (at < html.length && !isSpace(html[at]) && !['/', '>', '='].includes(html[at])) {
      attributeName += html[at];
      at += 1;
    }
    while (isSpace(html[at])) {
      at += 1;
    }
    if (html[at] !== '=') {
      add(attributeName, '', '');
      continue;
    }
    at += 1;
    while (isSpace(html[at])) {
      at += 1;
    }
    const quote = html[at];
    if (quote === '"' || quote === "'") {
      const close = html.indexOf(quote, at + 1);
      if (close === -1) {
        return null;
      }
      add(attributeName, html.slice(at + 1, close), quote);
      at = close + 1;
    } else {
      let raw = '';
      while (at < html.length && !isSpace(html[at]) && html[at] !== '>') {
        raw += html[at];
        at += 1;
      }
      add(attributeName, raw, '');
    }
  }
}

/**
 * Every start tag of the file (`<` + ASCII letter, wherever it is: comments, `<style>`, script strings included),
 * tokenized with {@link readStartTag}.
 *
 * @returns {StartTag[]}
 */
function startTags(html) {
  const tags = [];
  for (let at = html.indexOf('<'); at !== -1; at = html.indexOf('<', at + 1)) {
    if (isAsciiAlpha(html[at + 1])) {
      const tag = readStartTag(html, at);
      if (tag) {
        tags.push(tag);
      }
    }
  }

  return tags;
}

/** Offset after HTML whitespace from `position`. */
function skipSpace(html, position) {
  let at = position;
  while (isSpace(html[at])) {
    at += 1;
  }

  return at;
}

/**
 * H-A: `<html>` may carry only {@link HTML_ATTRIBUTES}, each once: `lang` matching `[A-Za-z-]{1,20}`, and
 * `data-composition-variables` single-quoted, a JSON array, without `<`, `>` or `&` (the double quotes of its JSON are
 * the only quotes of the other kind allowed: HyperFrames reads the declaration from there). Nothing in `<html>` can then
 * look like markup to any reader (the browser, HyperFrames' head finder, a text search for the guard script).
 *
 * @returns {string|null} what is wrong, or null
 */
function htmlAttributeProblem(root) {
  if (root.duplicates.length > 0) {
    return `<html> repeats ${root.duplicates[0]}`;
  }
  for (const attribute of root.attributes) {
    if (attribute.name === 'lang') {
      if (!/^[A-Za-z-]{1,20}$/.test(attribute.raw)) {
        return `<html lang> must be letters and hyphens only (1 to 20), e.g. lang="en"; got ${JSON.stringify(attribute.raw.slice(0, 30))}`;
      }
    } else if (attribute.name === 'data-composition-variables') {
      if (attribute.quote !== "'") {
        return "<html data-composition-variables> must be single-quoted ('[…]'), its JSON using double quotes";
      }
      if (/[<>&]/.test(attribute.raw)) {
        return '<html data-composition-variables> may not contain <, > or &';
      }
      let parsed = null;
      try {
        parsed = JSON.parse(attribute.raw);
      } catch {
        parsed = null;
      }
      if (!Array.isArray(parsed)) {
        return '<html data-composition-variables> must be a JSON array';
      }
    } else {
      return `<html> may carry only ${HTML_ATTRIBUTES.join(' and ')}; refused ${attribute.name.slice(0, 40)}`;
    }
  }

  return null;
}

/**
 * The exact prefix (H1): `<!DOCTYPE html>` (any case), `<html …>` (attributes as {@link htmlAttributeProblem}),
 * `<head>`, {@link CSP_META}, {@link GUARD_SCRIPT}, separated only by HTML whitespace. No BOM, no comment, nothing else
 * before the guard script.
 *
 * @returns {{findings: Finding[], end: number, cspAt: number, guardAt: number}} `end` is the offset after the guard
 *   script, `cspAt` / `guardAt` the offsets of the CSP meta / guard script of the prefix (all -1 when it is broken)
 */
function prefixFindings(html, lineAt) {
  // On a broken prefix the page is refused anyway; the first exact CSP meta and guard script are then not reported a
  // second time (http_equiv, script_source). Only a valid prefix gives offsets that the rest of the service uses.
  const broken = (findings) => {
    const cspAt = html.indexOf(CSP_META);
    const guardAt = html.indexOf(GUARD_SCRIPT);

    return { findings, end: -1, cspAt, guardAt };
  };
  if (html.startsWith('\uFEFF')) {
    return broken([{ rule: 'bom', message: 'the page must not start with a byte order mark (save it as UTF-8 without BOM)', line: 1 }]);
  }
  let at = 0;
  const fail = (rule, message) => broken([{ rule, message, line: lineAt(at) }]);
  if (html.slice(0, 15).toLowerCase() !== '<!doctype html>') {
    return fail('head_start', 'the page must start with <!DOCTYPE html>, with nothing before it (no comment, no whitespace)');
  }
  at = skipSpace(html, 15);
  const root = html.slice(at, at + 5).toLowerCase() === '<html' ? readStartTag(html, at) : null;
  if (!root || root.name !== 'html') {
    return fail('head_start', 'after <!DOCTYPE html> only whitespace, then <html …> (no comment)');
  }
  const attributeProblem = htmlAttributeProblem(root);
  if (attributeProblem) {
    return fail('html_attribute', attributeProblem);
  }
  at = skipSpace(html, root.end);
  if (html.slice(at, at + 6).toLowerCase() !== '<head>') {
    return fail('head_start', 'after <html …> only whitespace, then <head> (no attributes, no comment)');
  }
  at = skipSpace(html, at + 6);
  if (!html.startsWith(CSP_META, at)) {
    return fail('csp_meta', `the first element of <head> must be exactly ${CSP_META} (only whitespace before it)`);
  }
  const cspAt = at;
  at = skipSpace(html, at + CSP_META.length);
  if (!html.startsWith(GUARD_SCRIPT, at)) {
    // The CSP meta itself is fine: it is not reported again as http_equiv.
    return { ...fail('guard_script', `the second element of <head> must be exactly ${GUARD_SCRIPT} (only whitespace before it)`), cspAt };
  }

  return { findings: [], end: at + GUARD_SCRIPT.length, cspAt, guardAt: at };
}

/** Whether a namespace literal starting at `index` is a whole quoted, not concatenated, literal. */
function isNamespaceLiteral(html, index, namespace) {
  const quote = html[index - 1];
  if (!['"', "'", '`'].includes(quote) || html[index + namespace.length] !== quote) {
    return false;
  }
  const before = html.slice(0, index - 1).replace(/[\t\n\f\r ]+$/, '');
  const after = html.slice(index + namespace.length + 1).replace(/^[\t\n\f\r ]+/, '');

  return !before.endsWith('+') && !after.startsWith('+');
}

/** Offsets of URLs (`http:`, `https:`, `ws:`, `wss:`, protocol-relative `//host`) in `text`, except namespace literals. */
function urlOffsets(text) {
  const offsets = [];
  for (const match of text.matchAll(/\b(?:https?|wss?):/gi)) {
    const namespace = XML_NAMESPACES.find((name) => text.startsWith(name, match.index));
    if (namespace && isNamespaceLiteral(text, match.index, namespace)) {
      continue;
    }
    offsets.push(match.index);
  }
  for (const match of text.matchAll(/(^|["'(=,`\t\n\f\r ])\/\/(?=[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+|localhost\b|\[)/g)) {
    offsets.push(match.index + match[1].length);
  }

  return offsets;
}

/**
 * Every URL in the file (comments included) and every URL hidden in an attribute value behind character references
 * (`src="&#104;ttp://…"`); `javascript:`/`vbscript:` in an attribute value; named references other than
 * {@link NAMED_ENTITIES} in attribute values.
 *
 * @returns {Finding[]}
 */
function urlFindings(html, tags, lineAt) {
  const findings = [];
  const add = (offset, shown) => findings.push({ rule: 'external_url', message: `no URL may appear in the page (it may only use files of its own folder): ${shown}`, line: lineAt(offset) });
  for (const offset of urlOffsets(html)) {
    add(offset, excerpt(html, offset));
  }
  for (const tag of tags) {
    for (const attribute of tag.attributes) {
      if (attribute.entityError) {
        findings.push({ rule: 'attribute_entity', message: `attribute values may use only &amp; &lt; &gt; &quot; &apos; &nbsp; and numeric references; refused ${attribute.entityError.slice(0, 40)} in <${tag.name} ${attribute.name}>`, line: lineAt(tag.start) });
        continue;
      }
      if (attribute.value === attribute.raw) {
        continue;
      }
      const decoded = attribute.value;
      if (!XML_NAMESPACES.includes(decoded) && urlOffsets(` ${decoded}`).length > 0) {
        add(tag.start, `<${tag.name} ${attribute.name}="${decoded.slice(0, 60)}"> (after decoding character references)`);
      }
    }
    for (const attribute of tag.attributes) {
      const value = (attribute.value ?? attribute.raw).replace(/[\u0000-\u0020]/g, '');
      if (/^(?:javascript|vbscript):/i.test(value)) {
        findings.push({ rule: 'javascript_url', message: `no javascript: URL may appear in an attribute: <${tag.name} ${attribute.name}>`, line: lineAt(tag.start) });
      }
    }
  }
  findings.sort((a, b) => a.line - b.line);

  return findings;
}

/**
 * H2: elements that navigate or embed ({@link REFUSED_ELEMENTS}, `<a href>`), `target`/`formtarget` attributes
 * (M-D: they open other browsing contexts), `http-equiv` other than the prefix's CSP meta, `srcdoc`, inline event
 * handlers (`on…` attributes run code the script rules do not see), and the comment forms that end a comment where a
 * naive reading would not (`<!-->`, `<!--->`, `--!>`).
 *
 * @returns {Finding[]}
 */
function elementFindings(html, tags, prefix, lineAt) {
  const findings = [];
  const pattern = new RegExp(`<(${REFUSED_ELEMENTS.join('|')})(?=[${HTML_SPACE}/>]|$)`, 'gi');
  for (const match of html.matchAll(pattern)) {
    findings.push({ rule: 'refused_element', message: `<${match[1].toLowerCase()}> may not appear anywhere in the page (comments and script strings included)`, line: lineAt(match.index) });
  }
  for (const tag of tags) {
    if (tag.name === 'a' && tag.attributes.some((attribute) => attribute.name === 'href' || attribute.name.endsWith(':href'))) {
      findings.push({ rule: 'refused_element', message: '<a> with an href may not appear in the page (no links: a page never navigates)', line: lineAt(tag.start) });
    }
    const target = tag.attributes.find((attribute) => attribute.name === 'target' || attribute.name === 'formtarget');
    if (target) {
      findings.push({ rule: 'target_attribute', message: `${target.name} attributes are refused (<${tag.name} ${target.name}>): a page never opens another window`, line: lineAt(tag.start) });
    }
    const handler = tag.attributes.find((attribute) => /^on[a-z]+$/.test(attribute.name));
    if (handler) {
      findings.push({ rule: 'event_handler', message: `inline event handlers are refused (<${tag.name} ${handler.name}>); add listeners from a script`, line: lineAt(tag.start) });
    }
  }
  const allowedHttpEquiv = prefix.cspAt === -1 ? -1 : prefix.cspAt + '<meta '.length;
  for (const match of html.matchAll(/http-equiv/gi)) {
    if (match.index !== allowedHttpEquiv) {
      findings.push({ rule: 'http_equiv', message: 'http-equiv may appear only on the Content-Security-Policy meta of the prefix', line: lineAt(match.index) });
    }
  }
  for (const match of html.matchAll(/srcdoc/gi)) {
    findings.push({ rule: 'srcdoc', message: 'srcdoc may not appear in the page', line: lineAt(match.index) });
  }
  for (const match of html.matchAll(/<!--->|<!-->|--!>/g)) {
    findings.push({ rule: 'comment_syntax', message: `${match[0]} is refused (it ends an HTML comment where a reader would not expect it); write comments as <!-- text -->`, line: lineAt(match.index) });
  }
  findings.sort((a, b) => a.line - b.line);

  return findings;
}

/**
 * Inline script bodies: every `<script …>` start tag anywhere except the prefix's guard script (H-A: located by the
 * prefix check, never by a text search, so a `<script` elsewhere in the file is always checked), up to the next
 * `</script` followed by whitespace, `/` or `>` (where the HTML parser ends it once `<!--` is refused inside), or the
 * end of the file.
 *
 * @returns {{tag: StartTag, body: string, bodyStart: number}[]}
 */
function scriptBodies(html, tags, prefix) {
  const close = new RegExp(`</script(?=[${HTML_SPACE}/>])`, 'gi');

  return tags.filter((tag) => tag.name === 'script' && tag.start !== prefix.guardAt).map((tag) => {
    close.lastIndex = tag.end;
    const end = close.exec(html)?.index ?? html.length;

    return { tag, body: html.slice(tag.end, end), bodyStart: tag.end };
  });
}

/**
 * `<script src>` only under `_vendor/` or `_shared/`, no SVG `href` on a script, `type` only classic or `module`, no
 * `charset` (rule `charset`, M-E); inline scripts: no `<!--` (it changes where the parser ends the script), no `&`
 * followed by a letter, `#` or `/` and no `<` followed by a letter or `/` (M-A: markup and character references mean
 * something else wherever a script is not raw text; write `a && b`, `i < n` with spaces, build markup with the DOM),
 * no {@link SCRIPT_TOKENS}, no `\u` escape of an ASCII identifier character (`\u006cocation`), and imports only
 * {@link MODULE_SOURCE} (static `import … from`, `import '…'`, `export … from`, and `import('…')` with a string
 * literal).
 *
 * @returns {Finding[]}
 */
function scriptFindings(html, tags, prefix, lineAt) {
  const findings = [];
  for (const { tag, body, bodyStart } of scriptBodies(html, tags, prefix)) {
    const attributes = new Map(tag.attributes.map((attribute) => [attribute.name, attribute.value ?? attribute.raw]));
    const type = (attributes.get('type') ?? '').trim().toLowerCase();
    if (!SCRIPT_TYPES.includes(type)) {
      findings.push({ rule: 'script_type', message: `<script type> may be absent, text/javascript or module; refused type="${type.slice(0, 40)}"`, line: lineAt(tag.start) });
    }
    if ([...attributes.keys()].some((name) => name === 'href' || name.endsWith(':href'))) {
      findings.push({ rule: 'script_source', message: 'a <script> may not have an href (SVG scripts load files through it)', line: lineAt(tag.start) });
    }
    if (attributes.has('src')) {
      const source = attributes.get('src');
      if (!SCRIPT_SOURCE.test(source) || source.split('/').includes('..')) {
        findings.push({ rule: 'script_source', message: `scripts load only files under _vendor/ and _shared/; refused src="${source.slice(0, 80)}"`, line: lineAt(tag.start) });
      }
    }
    const offsetOf = (index) => bodyStart + index;
    const comment = body.indexOf('<!--');
    if (comment !== -1) {
      findings.push({ rule: 'script_comment', message: '<!-- may not appear inside a script', line: lineAt(offsetOf(comment)) });
    }
    const markup = /&[A-Za-z#/]|<[A-Za-z/]/.exec(body);
    if (markup) {
      findings.push({ rule: 'script_markup', message: `scripts may not contain & followed by a letter, # or /, nor < followed by a letter or / (found ${JSON.stringify(markup[0])}); write a && b and i < n with spaces, and build elements with the DOM, not markup strings`, line: lineAt(offsetOf(markup.index)) });
    }
    for (const [token, pattern] of SCRIPT_TOKENS) {
      const found = pattern.exec(body);
      if (found) {
        findings.push({ rule: 'script_token', message: `scripts may not use ${token} (navigation, other windows, workers, WebRTC and code from strings are refused, also in comments and strings)`, line: lineAt(offsetOf(found.index)) });
      }
    }
    for (const found of body.matchAll(/\\u(?:\{0*([0-9A-Fa-f]{1,6})\}|([0-9A-Fa-f]{4}))/g)) {
      const code = Number.parseInt(found[1] ?? found[2], 16);
      if (code < 0x80 && /[A-Za-z0-9_$]/.test(String.fromCharCode(code))) {
        findings.push({ rule: 'script_escape', message: `\\u escapes of ASCII letters, digits, _ and $ are refused in scripts (${found[0]}); write the character itself`, line: lineAt(offsetOf(found.index)) });
        break;
      }
    }
    const statics = new RegExp(String.raw`(^|[^\w$.])(?:import|export)${JS_GAP}(?:[\w$*{}\s,]+?${JS_GAP}from${JS_GAP})?(["'])([^"'\n]*)\2`, 'g');
    for (const found of body.matchAll(statics)) {
      if (!MODULE_SOURCE.test(found[3]) || found[3].split('/').includes('..')) {
        findings.push({ rule: 'module_import', message: `modules may be imported only from ./_vendor/… or ./_shared/…; refused "${found[3].slice(0, 80)}"`, line: lineAt(offsetOf(found.index)) });
      }
    }
    for (const found of body.matchAll(new RegExp(String.raw`(^|[^\w$.])import${JS_GAP}\(`, 'g'))) {
      const literal = new RegExp(String.raw`${JS_GAP}(["'])([^"'\n]*)\1${JS_GAP}[,)]`, 'y');
      literal.lastIndex = found.index + found[0].length;
      const value = literal.exec(body);
      if (!value) {
        findings.push({ rule: 'module_import', message: 'import() needs a string literal path under ./_vendor/ or ./_shared/', line: lineAt(offsetOf(found.index)) });
      } else if (!MODULE_SOURCE.test(value[2]) || value[2].split('/').includes('..')) {
        findings.push({ rule: 'module_import', message: `modules may be imported only from ./_vendor/… or ./_shared/…; refused import("${value[2].slice(0, 80)}")`, line: lineAt(offsetOf(found.index)) });
      }
    }
  }

  return findings;
}

/**
 * M-B: exactly one `data-composition-id` in the file and exactly one `data-duration` (both counted raw and
 * case-insensitively: comments, scripts and any quoting included), on the same start tag, the composition root:
 * `data-composition-id` is `generated_animation` and the duration is written as {@link ROOT_DURATION_PATTERN} (the form
 * Laravel writes and the service reads; positive). The service's own root reading
 * ({@link compositionDurationSeconds}) must give the same value.
 *
 * @returns {Finding[]}
 */
function rootFindings(html, tags, lineAt) {
  const ids = [...html.matchAll(/data-composition-id/gi)];
  const roots = tags.filter((tag) => tag.attributes.some((attribute) => attribute.name === 'data-composition-id'));
  const root = roots.length === 1 ? roots[0] : null;
  const id = root?.attributes.find((attribute) => attribute.name === 'data-composition-id');
  if (ids.length !== 1 || !root || id.value !== GENERATED_TEMPLATE || compositionRootAttributes(html)?.get('data-composition-id') !== GENERATED_TEMPLATE) {
    return [{
      rule: 'composition_root',
      message: `the page needs exactly one data-composition-id (found ${ids.length}, comments and scripts included), on its root element, data-composition-id="${GENERATED_TEMPLATE}"`,
      ...(ids[1] ? { line: lineAt(ids[1].index) } : {}),
    }];
  }
  const durations = [...html.matchAll(/data-duration/gi)];
  const written = ROOT_DURATION_PATTERN.exec(html.slice(root.start, root.end));
  const attribute = root.attributes.find((entry) => entry.name === 'data-duration');
  const seconds = written ? Number(written[1]) : Number.NaN;
  const ok = durations.length === 1 && written && attribute?.quote === '"' && attribute.raw === written[1]
    && seconds > 0 && compositionDurationSeconds(html) === seconds;
  if (!ok) {
    return [{
      rule: 'root_duration',
      message: `the page must have exactly one data-duration (found ${durations.length}, any case, comments and scripts included), on the composition root, written data-duration="<seconds>" (a positive number)`,
      ...(durations.length > 0 ? { line: lineAt(durations.at(-1).index) } : {}),
    }];
  }

  return [];
}

/**
 * M-A: no `<script>` (and no `<title>`) inside `<svg>`, where it is foreign content: the parser decodes character
 * references and reads markup inside it, so the script rules would not see what runs; and the foreign elements of
 * {@link REFUSED_FOREIGN} anywhere.
 *
 * The SVG depth at each tag is followed the way the parser does it, erring on the side of a deeper nesting: in HTML
 * content, comments, bogus comments and the text of {@link RAW_TEXT_ELEMENTS} are skipped exactly; inside `<svg>`,
 * comments and CDATA are skipped, the text of those elements is still searched for `<svg`/`<script`/`<title` start
 * tags but never for end tags, and `<svg/>` opens nothing. An end tag closes the innermost open `<svg>` of its name.
 * Integration points (which would put HTML back inside SVG) are refused, so the depth never needs them.
 *
 * @returns {Finding[]}
 */
function foreignFindings(html, lineAt) {
  const findings = [];
  const refused = new RegExp(`<(${REFUSED_FOREIGN.join('|')})(?=[${HTML_SPACE}/>]|$)`, 'gi');
  for (const match of html.matchAll(refused)) {
    findings.push({ rule: 'foreign_content', message: `<${match[0].slice(1)}> may not appear in the page (MathML and SVG integration points are refused)`, line: lineAt(match.index) });
  }
  const stack = [];
  const startTag = (tag) => {
    if (stack.length > 0 && (tag.name === 'script' || tag.name === 'title')) {
      findings.push({ rule: 'foreign_content', message: `<${tag.name}> may not appear inside <svg> (it is parsed as SVG there: references are decoded and markup is read)`, line: lineAt(tag.start) });
    }
    if ((tag.name === 'svg' || tag.name === 'math') && !tag.selfClosing) {
      stack.push(tag.name);
    }
  };
  let at = 0;
  while (at < html.length) {
    const open = html.indexOf('<', at);
    if (open === -1) {
      break;
    }
    const next = html[open + 1];
    const skipTo = (end, length) => (end === -1 ? html.length : end + length);
    if (html.startsWith('<!--', open)) {
      at = skipTo(html.indexOf('-->', open + 4), 3);
    } else if (stack.length > 0 && html.startsWith('<![CDATA[', open)) {
      at = skipTo(html.indexOf(']]>', open + 9), 3);
    } else if (next === '!' || next === '?' || (next === '/' && !isAsciiAlpha(html[open + 2]))) {
      at = skipTo(html.indexOf('>', open + 1), 1);
    } else if (next === '/') {
      const tag = readStartTag(html, open);
      if (!tag) {
        break;
      }
      const index = stack.lastIndexOf(tag.name);
      if (index !== -1) {
        stack.length = index;
      }
      at = tag.end;
    } else if (isAsciiAlpha(next)) {
      const tag = readStartTag(html, open);
      if (!tag) {
        break;
      }
      startTag(tag);
      at = tag.end;
      if (RAW_TEXT_ELEMENTS.includes(tag.name)) {
        const close = tag.name === 'plaintext' ? -1 : html.slice(at).search(new RegExp(`</${tag.name}(?=[${HTML_SPACE}/>])`, 'i'));
        const end = close === -1 ? html.length : at + close;
        if (stack.length > 0) {
          for (let inner = html.indexOf('<', at); inner !== -1 && inner < end; inner = html.indexOf('<', inner + 1)) {
            const nested = isAsciiAlpha(html[inner + 1]) ? readStartTag(html, inner) : null;
            if (nested) {
              startTag(nested);
            }
          }
        }
        at = end;
      }
    } else {
      at = open + 1;
    }
  }

  return findings;
}

/**
 * M-E: valid UTF-8 (bytes) or well-formed UTF-16 (a string), no C0 control character other than tab, LF, FF and CR,
 * and every `charset` attribute (`<meta charset>`, `<script charset>`, …) `utf-8`.
 *
 * @returns {Finding[]}
 */
function encodingFindings(page, html, tags, lineAt) {
  const findings = [];
  const valid = Buffer.isBuffer(page)
    ? (() => {
      try {
        new TextDecoder('utf-8', { fatal: true }).decode(page);
        return true;
      } catch {
        return false;
      }
    })()
    : html.isWellFormed();
  if (!valid) {
    findings.push({ rule: 'invalid_utf8', message: 'the page must be valid UTF-8' });
  }
  for (const match of html.matchAll(CONTROL_CHARACTERS)) {
    const code = match[0].codePointAt(0).toString(16).toUpperCase().padStart(4, '0');
    findings.push({ rule: 'control_character', message: `control character U+${code} refused (only tab, LF, FF and CR)`, line: lineAt(match.index) });
  }
  for (const tag of tags) {
    for (const attribute of tag.attributes.filter((entry) => entry.name === 'charset')) {
      const values = [attribute.raw, attribute.value ?? ''].map((value) => value.trim().toLowerCase());
      if (values.some((value) => value !== 'utf-8')) {
        findings.push({ rule: 'charset', message: `the only charset allowed is utf-8; refused <${tag.name} charset="${attribute.raw.slice(0, 40)}">`, line: lineAt(tag.start) });
      }
    }
  }

  return findings;
}

/**
 * `page_too_large` finding for a page of `bytes` bytes.
 *
 * @returns {Finding}
 */
export function pageSizeFinding(bytes) {
  return { rule: 'page_too_large', message: `index.html is ${bytes} bytes; at most ${MAX_PAGE_BYTES} bytes (200 KiB)` };
}

/** Rules of {@link checkGeneratedPage}, in the order findings are reported. */
export const PAGE_RULES = [
  'page_too_large', 'bom', 'invalid_utf8', 'control_character', 'head_start', 'html_attribute', 'csp_meta', 'guard_script',
  'charset', 'external_url', 'attribute_entity', 'javascript_url', 'refused_element', 'foreign_content', 'target_attribute',
  'event_handler', 'http_equiv', 'srcdoc', 'comment_syntax', 'script_type', 'script_source', 'script_comment',
  'script_markup', 'script_token', 'script_escape', 'module_import', 'composition_root', 'root_duration',
];

/**
 * Shape rules of a generated `index.html` (pure; Laravel's T24a/T24d checks mirror only the prefix, the size and the
 * duration rules, and ask `/lint` for the rest). Empty when the page is fine. Rules: {@link PAGE_RULES} (README
 * "Required shape").
 *
 * @param {string|Buffer} page
 * @returns {Finding[]}
 */
export function checkGeneratedPage(page) {
  const bytes = Buffer.isBuffer(page) ? page.length : Buffer.byteLength(page, 'utf8');
  const tooLarge = bytes > MAX_PAGE_BYTES ? [pageSizeFinding(bytes)] : [];
  if (bytes > 4 * MAX_PAGE_BYTES) {
    return tooLarge;
  }
  const html = Buffer.isBuffer(page) ? page.toString('utf8') : page;
  const lineAt = lineFinder(html);
  const prefix = prefixFindings(html, lineAt);
  const tags = startTags(html);
  const found = [
    ...prefix.findings,
    ...encodingFindings(page, html, tags, lineAt),
    ...urlFindings(html, tags, lineAt),
    ...elementFindings(html, tags, prefix, lineAt),
    ...foreignFindings(html, lineAt),
    ...scriptFindings(html, tags, prefix, lineAt),
    ...rootFindings(html, tags, lineAt),
  ];
  const byRule = new Map();
  for (const finding of found) {
    const list = byRule.get(finding.rule) ?? [];
    if (list.length < MAX_PER_RULE) {
      list.push(finding);
    }
    byRule.set(finding.rule, list);
  }

  return [...tooLarge, ...PAGE_RULES.flatMap((rule) => byRule.get(rule) ?? [])];
}

/** Relative paths (POSIX) of every entry under `dir`, folders ending with `/`, sorted; symlinks reported as such. */
async function listTree(dir, relative = '') {
  const entries = [];
  for (const entry of await readdir(path.join(dir, relative), { withFileTypes: true })) {
    const name = relative === '' ? entry.name : `${relative}/${entry.name}`;
    if (entry.isDirectory()) {
      entries.push(`${name}/`, ...await listTree(dir, name));
    } else {
      entries.push(entry.isFile() ? name : `${name} (not a regular file)`);
    }
  }

  return entries.sort();
}

/**
 * `_shared/` of the scene byte-identical to the image's (`templates/hyperframes/_shared/`): same entries, same bytes.
 *
 * @returns {Promise<Finding[]>}
 */
async function sharedFindings(dir, sharedSource) {
  const own = path.join(dir, SHARED_DIR);
  const info = await lstat(own).catch(() => null);
  if (!info?.isDirectory()) {
    return [{ rule: 'shared_file', message: '_shared/ is missing from the scene folder (copy templates/hyperframes/_shared/)' }];
  }
  const [mine, expected] = await Promise.all([listTree(own), listTree(sharedSource)]);
  const extra = mine.filter((name) => !expected.includes(name));
  const missing = expected.filter((name) => !mine.includes(name));
  if (extra.length > 0 || missing.length > 0) {
    return [{ rule: 'shared_file', message: `_shared/ differs from templates/hyperframes/_shared/ (${[...extra.map((name) => `extra ${name}`), ...missing.map((name) => `missing ${name}`)].slice(0, 5).join(', ')}); copy it again` }];
  }
  for (const name of expected.filter((entry) => !entry.endsWith('/'))) {
    const [a, b] = await Promise.all([readFile(path.join(own, name)), readFile(path.join(sharedSource, name))]);
    if (!a.equals(b)) {
      return [{ rule: 'shared_file', message: `_shared/${name} differs from templates/hyperframes/_shared/${name}; copy it again` }];
    }
  }

  return [];
}

/**
 * Folder rules of a generated scene (`dir` absolute, already known to hold no symlink): only `index.html`, `guard.js`,
 * `_shared/`, `media/` (and a `_vendor/` checked by `assertOwnVendor`) at the top (`extra_file`; `.hyperframes/` too,
 * T24c L3), `guard.js` byte-identical to the template's (`guard_file`) and `_shared/` byte-identical to the image's
 * (`shared_file`).
 *
 * @returns {Promise<Finding[]>}
 */
export async function checkGeneratedFolder(dir, { guardSource = GUARD_SOURCE, sharedSource = SHARED_SOURCE } = {}) {
  const findings = [];
  for (const entry of await readdir(dir, { withFileTypes: true })) {
    const kind = FOLDER_ENTRIES.get(entry.name);
    const ok = kind === 'file' ? entry.isFile() : kind === 'directory' ? entry.isDirectory() : false;
    if (!ok) {
      const note = entry.name === '.hyperframes' ? ' (left by an earlier render outside the service; remove it)' : '';
      findings.push({ rule: 'extra_file', message: `the scene folder may hold only index.html, guard.js, _shared/ and media/; found ${entry.name}${entry.isDirectory() ? '/' : ''}${note}` });
    }
  }
  const [own, expected] = await Promise.all([
    readFile(path.join(dir, GUARD_NAME)).catch(() => null),
    readFile(guardSource),
  ]);
  if (own === null) {
    findings.push({ rule: 'guard_file', message: 'guard.js is missing from the scene folder (copy templates/hyperframes/generated_animation/landscape/guard.js)' });
  } else if (!own.equals(expected)) {
    findings.push({ rule: 'guard_file', message: 'guard.js differs from templates/hyperframes/generated_animation/landscape/guard.js (copy it again)' });
  }
  findings.push(...await sharedFindings(dir, sharedSource));

  return findings.slice(0, 2 * MAX_PER_RULE);
}

/**
 * Whether a scene folder holds a generated page: its root says `generated_animation`, the page names
 * `generated_animation` anywhere, or it has a top-level `guard.js` (see the module docblock). A page that may be
 * generated is checked as one, so a missing guard.js is refused rather than rendered unchecked.
 *
 * @param {string} dir absolute
 * @param {string} html the composition page
 */
export async function isGeneratedComposition(dir, html) {
  const text = String(html);
  // T24g L3: compared in lower case, so `Generated_Animation` anywhere (or as the root id) still counts as a generated page.
  const lower = text.toLowerCase();
  const rootId = compositionRootAttributes(text)?.get('data-composition-id');
  if (String(rootId ?? '').toLowerCase() === GENERATED_TEMPLATE || lower.includes(GENERATED_TEMPLATE)) {
    return true;
  }

  return Boolean(await lstat(path.join(dir, GUARD_NAME)).catch(() => null));
}

/** One line per finding: `rule (line n): message`. */
export function describeFindings(findings) {
  return findings.map((finding) => `${finding.rule}${finding.line ? ` (line ${finding.line})` : ''}: ${finding.message}`).join('; ');
}

/**
 * Refuses (422 `invalid_composition`, the message naming every broken rule) a generated scene whose page or folder
 * breaks a rule; `composition` must be `index.html`.
 *
 * @param {{dir: string, composition: string, html: string|Buffer}} scene
 */
export async function assertGeneratedComposition({ dir, composition, html }) {
  const findings = composition === 'index.html'
    ? [...checkGeneratedPage(html), ...await checkGeneratedFolder(dir)]
    : [{ rule: 'composition', message: `a ${GENERATED_TEMPLATE} scene renders index.html (got ${composition})` }];
  if (findings.length > 0) {
    throw new HttpError(422, 'invalid_composition', `${GENERATED_TEMPLATE} page refused: ${describeFindings(findings)}`.slice(0, 2000));
  }
}

/**
 * The page with a script inserted right after the prefix's guard script (variables for a snapshot): anywhere earlier
 * would put it ahead of the CSP meta and the guard, which guard.js checks at run time. The offset is the one the prefix
 * check returns (H-A), never a text search: a page holding the guard script's text elsewhere cannot move the insert.
 *
 * @param {string} html a page that passed {@link checkGeneratedPage}
 * @param {string} script
 * @throws {Error} when the page's prefix is broken
 */
export function insertAfterGuard(html, script) {
  const prefix = prefixFindings(html, lineFinder(html));
  if (prefix.findings.length > 0) {
    throw new Error(`insertAfterGuard: the page has no valid prefix (${describeFindings(prefix.findings)})`);
  }

  return html.slice(0, prefix.end) + script + html.slice(prefix.end);
}

/**
 * Deadline (ms) of one render, snapshot or lint of a generated page (T24c M1): `base + perSecond × seconds` of its root
 * `data-duration` (`GENERATED_TIMEOUT_BASE_S` 60 + `GENERATED_TIMEOUT_PER_S` 3 by default).
 */
export function generatedTimeoutMs(html, { generatedTimeoutBaseMs = 60_000, generatedTimeoutPerSecondMs = 3_000 } = {}) {
  const seconds = compositionDurationSeconds(html) ?? 0;

  return Math.ceil(generatedTimeoutBaseMs + generatedTimeoutPerSecondMs * seconds);
}

/** Message of a generated page that ran past {@link generatedTimeoutMs}. */
export function generatedTimeoutMessage(label, timeoutMs) {
  return `${GENERATED_TEMPLATE} page failed: ${label} did not finish within ${(timeoutMs / 1000).toFixed(1)} s `
    + '(GENERATED_TIMEOUT_BASE_S + GENERATED_TIMEOUT_PER_S × the scene seconds): a busy loop, or a buildReady that never settles?';
}

/** Message of a generated page whose browser profile and temporary files passed GENERATED_TEMP_MAX_MB. */
export function generatedTempMessage(label, bytes, limitBytes) {
  const mb = (value) => (value / (1024 * 1024)).toFixed(1);

  return `${GENERATED_TEMPLATE} page failed: the browser profile and temporary files of ${label} grew to ${mb(bytes)} MB `
    + `(at most ${mb(limitBytes)} MB, GENERATED_TEMP_MAX_MB): does the page write browser storage or large blobs?`;
}

/** Bytes of the regular files under `dir` (0 when it is missing; entries that vanish meanwhile count 0). */
export async function treeBytes(dir) {
  let entries;
  try {
    entries = await readdir(dir, { withFileTypes: true });
  } catch {
    return 0;
  }
  let total = 0;
  for (const entry of entries) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) {
      total += await treeBytes(full);
    } else if (entry.isFile()) {
      total += await stat(full).then((info) => info.size, () => 0);
    }
  }

  return total;
}

/**
 * The temp folder of one render, snapshot or `/lint` of a generated page (T24e M-C): Chrome's profile and HyperFrames'
 * temporary files go there (`env` sets TMPDIR, TMP and TEMP; HyperFrames makes its profile with
 * `mkdtemp(os.tmpdir())`), inside the job's work folder or next to the staged copy, so they are removed with it (also
 * after a kill, and by `RenderQueue.recover()` after a restart). Its size is checked every `intervalMs` while the
 * child runs and once more at `finish()`; above `limitBytes` the returned `signal` aborts (the child's process group is
 * killed) and `finish()` reports `exceeded`.
 *
 * @param {{dir: string, limitBytes: number, intervalMs?: number, signal?: AbortSignal|null}} options
 * @returns {Promise<{env: Record<string, string>, signal: AbortSignal, finish: () => Promise<{bytes: number, exceeded: boolean}>}>}
 */
export async function watchGeneratedTemp({ dir, limitBytes, intervalMs = 2000, signal = null }) {
  await mkdir(dir, { recursive: true });
  const controller = new AbortController();
  const forward = () => controller.abort();
  if (signal?.aborted) {
    controller.abort();
  } else {
    signal?.addEventListener('abort', forward, { once: true });
  }
  let largest = 0;
  let running = null;
  const check = () => {
    running ??= treeBytes(dir).then((bytes) => {
      largest = Math.max(largest, bytes);
      if (largest > limitBytes) {
        controller.abort();
      }
    }).finally(() => {
      running = null;
    });

    return running;
  };
  const timer = setInterval(check, intervalMs);
  timer.unref?.();

  return {
    env: { TMPDIR: dir, TMP: dir, TEMP: dir },
    signal: controller.signal,
    finish: async () => {
      clearInterval(timer);
      signal?.removeEventListener('abort', forward);
      await running;
      await check();

      return { bytes: largest, exceeded: largest > limitBytes };
    },
  };
}

/** Characters of the page's own messages kept in a job error (T24a sends them back to Claude). */
export const PAGE_MESSAGE_CHARS = 2000;
const ANSI = /\x1b\[[0-9;?]*[A-Za-z]/g;
/**
 * Lines of `hyperframes render` / `snapshot` output that come from the page: console errors and uncaught exceptions
 * (HyperFrames prints them as `[Browser:ERROR]` / `[Browser:PAGEERROR]`), guard hits, a rejected `buildReady` or a
 * runtime start-up error, and failed loads of the page's own files.
 */
const PAGE_ERROR = /\[Browser:(?:ERROR|PAGEERROR)\]|\[network-guard\]|buildReady\[[^\]]*\] rejected|HyperFrames runtime failed|\[non-blocking\] Failed to load resource/;

/**
 * Page errors seen in the output of a generated page's render (deduplicated, at most 50 lines). A generated page
 * that logs any of them fails its job, with {@link PageErrors#message} as the error.
 */
export class PageErrors {
  constructor() {
    /** @type {string[]} */
    this.lines = [];
  }

  /** @param {string[]} lines */
  static from(lines) {
    const errors = new PageErrors();
    for (const line of lines) {
      errors.push(line);
    }

    return errors;
  }

  /** @param {string} line one line of HyperFrames output */
  push(line) {
    const clean = String(line).replace(ANSI, '').trim();
    if (PAGE_ERROR.test(clean) && !this.lines.includes(clean) && this.lines.length < 50) {
      this.lines.push(clean);
    }
  }

  found() {
    return this.lines.length > 0;
  }

  /** `generated_animation page failed: <the page's messages, joined with " | ", first 2 000 characters>`. */
  message() {
    return `${GENERATED_TEMPLATE} page failed: ${this.lines.join(' | ').slice(0, PAGE_MESSAGE_CHARS)}`;
  }
}

/**
 * Findings of `hyperframes lint --json` (`{errorCount, warningCount, findings: [{severity, code, message, …}]}`):
 * errors and warnings as `{rule: "hyperframes:<code>", message, line?}`; info findings are left out. Output that is
 * not that JSON is one error `hyperframes_lint` with `failure` as the message.
 *
 * @param {{stdout: string}} result
 * @param {string} failure
 * @returns {{errors: Finding[], warnings: Finding[]}}
 */
export function lintFindings(result, failure) {
  let parsed;
  try {
    parsed = JSON.parse(result.stdout);
  } catch {
    parsed = null;
  }
  if (!parsed || !Array.isArray(parsed.findings)) {
    return { errors: [{ rule: 'hyperframes_lint', message: `hyperframes lint gave no findings: ${failure}` }], warnings: [] };
  }
  const errors = [];
  const warnings = [];
  for (const finding of parsed.findings) {
    const item = {
      rule: `hyperframes:${typeof finding?.code === 'string' ? finding.code : 'unknown'}`,
      message: String(finding?.message ?? '').slice(0, 500),
      ...(Number.isInteger(finding?.line) ? { line: finding.line } : {}),
    };
    if (finding?.severity === 'error') {
      errors.push(item);
    } else if (finding?.severity === 'warning') {
      warnings.push(item);
    }
  }
  if (errors.length === 0 && Number(parsed.errorCount) > 0) {
    errors.push({ rule: 'hyperframes_lint', message: `hyperframes lint reported ${parsed.errorCount} error(s) without details` });
  }

  return { errors, warnings };
}
