/**
 * Variable cleaning and shared timing of the Remotion scene templates: a port of
 * `templates/hyperframes/_shared/scene.js` (same rules, same defaults, same limits), so both engines turn the
 * same variables into the same scene. Every value is untrusted: strings are cleaned (control characters removed,
 * whitespace collapsed, cut at a grapheme limit), colours must be `#rrggbb`, fonts only letters, digits, spaces,
 * `-`, `_`, media paths must be relative paths under `media/` (no `..`, no scheme), numbers are clamped; invalid
 * values fall back to the default.
 *
 * The scene length is `durationInFrames / fps` (from the request's `frames`), as the HyperFrames templates read
 * it from the root `data-duration` (= frames / fps); `duration_s` is not used.
 */

const COLOR = /^#[0-9a-fA-F]{6}$/;
const FONT = /^[A-Za-z0-9 _-]{1,60}$/;
const MEDIA = /^media\/[A-Za-z0-9_][A-Za-z0-9._-]*(\/[A-Za-z0-9_][A-Za-z0-9._-]*)*$/;
// eslint-disable-next-line no-control-regex
const CONTROL = /[\u0000-\u001F\u007F-\u009F\u2028\u2029]/g;
export const DEFAULT_FONT_STACK = 'Inter, "Noto Sans", sans-serif';

export const COMMON_DEFAULTS = {
  duration_s: 5,
  fade_in_ms: 300,
  fade_out_ms: 300,
  fade_color: '',
  color_primary: '#1e40af',
  color_background: '#0f172a',
  color_text: '#f8fafc',
  font_heading: 'Inter',
  font_body: 'Inter',
  logo: '',
  section: '',
  on_screen_text: '',
};

const segmenter = typeof Intl !== 'undefined' && Intl.Segmenter ? new Intl.Segmenter(undefined, { granularity: 'grapheme' }) : null;

export function graphemes(value) {
  return segmenter ? Array.from(segmenter.segment(value), (part) => part.segment) : Array.from(value);
}

/** Clean one-line text, at most `max` graphemes (cut with an ellipsis). */
export function text(value, max) {
  let input = value;
  if (typeof input === 'number' && Number.isFinite(input)) {
    input = String(input);
  }
  if (typeof input !== 'string') {
    return '';
  }
  const clean = input.replace(CONTROL, ' ').replace(/\s+/g, ' ').trim();
  const parts = graphemes(clean);
  if (max && parts.length > max) {
    return `${parts.slice(0, max - 1).join('').trimEnd()}\u2026`;
  }

  return clean;
}

export function number(value, fallback, min, max) {
  const parsed = typeof value === 'string' && value.trim() !== '' ? Number(value) : value;
  if (typeof parsed !== 'number' || !Number.isFinite(parsed)) {
    return fallback;
  }

  return Math.min(max, Math.max(min, parsed));
}

export function color(value, fallback) {
  return typeof value === 'string' && COLOR.test(value.trim()) ? value.trim().toLowerCase() : fallback;
}

export function font(value, fallback) {
  return typeof value === 'string' && FONT.test(value.trim()) ? value.trim() : fallback;
}

/** A relative path under `media/`, or '' (never a URL, never `..`). */
export function media(value) {
  if (typeof value !== 'string') {
    return '';
  }
  const trimmed = value.trim();

  return MEDIA.test(trimmed) && !trimmed.split('/').includes('..') ? trimmed : '';
}

export function choice(value, allowed, fallback) {
  return allowed.includes(value) ? value : fallback;
}

export function rgb(hex) {
  const n = parseInt(hex.slice(1), 16);

  return [(n >> 16) & 255, (n >> 8) & 255, n & 255].join(', ');
}

export function fontStack(name) {
  return name === 'Inter' ? DEFAULT_FONT_STACK : `"${name}", ${DEFAULT_FONT_STACK}`;
}

/**
 * URL of a cleaned media path on the service's per-job media server (`mediaBaseUrl` from the input props);
 * '' when the path or the base is empty.
 */
export function mediaUrl(base, mediaPath) {
  if (!mediaPath || typeof base !== 'string' || !/^http:\/\/127\.0\.0\.1:\d+\/[0-9a-f-]+$/.test(base)) {
    return '';
  }

  return `${base}/${mediaPath.split('/').map(encodeURIComponent).join('/')}`;
}

/**
 * Common variables, cleaned (same as `SceneKit.common`). Fades are clamped so that together they never exceed
 * the scene; `fade_color` defaults to `color_background` (decision 90).
 *
 * @param {Record<string, unknown>} raw
 * @param {number} durationInFrames
 * @param {number} fps
 */
export function common(raw, durationInFrames, fps) {
  const v = raw || {};
  const duration = Math.min(86400, Math.max(0.01, durationInFrames / fps));
  let fadeIn = number(v.fade_in_ms, COMMON_DEFAULTS.fade_in_ms, 0, 5000) / 1000;
  let fadeOut = number(v.fade_out_ms, COMMON_DEFAULTS.fade_out_ms, 0, 5000) / 1000;
  if (fadeIn + fadeOut > duration) {
    const scale = duration / (fadeIn + fadeOut);
    fadeIn *= scale;
    fadeOut *= scale;
  }
  const colorBackground = color(v.color_background, COMMON_DEFAULTS.color_background);

  return {
    duration,
    fps,
    fadeIn,
    fadeOut,
    fadeColor: color(v.fade_color, colorBackground),
    colorPrimary: color(v.color_primary, COMMON_DEFAULTS.color_primary),
    colorBackground,
    colorText: color(v.color_text, COMMON_DEFAULTS.color_text),
    fontHeading: font(v.font_heading, COMMON_DEFAULTS.font_heading),
    fontBody: font(v.font_body, COMMON_DEFAULTS.font_body),
    logo: media(v.logo),
    section: text(v.section, 80),
    onScreenText: text(v.on_screen_text, 120),
  };
}

/** Brand colours and fonts as CSS custom properties (set on #root, like `SceneKit.brand`). */
export function brandStyle(scene) {
  return {
    '--color-primary': scene.colorPrimary,
    '--color-background': scene.colorBackground,
    '--color-background-rgb': rgb(scene.colorBackground),
    '--color-text': scene.colorText,
    '--font-heading': fontStack(scene.fontHeading),
    '--font-body': fontStack(scene.fontBody),
    '--fade-color': scene.fadeColor,
  };
}

/** Window in which an element may be on screen between the fades (`SceneKit.span`). */
export function span(scene, delay) {
  const start = Math.min(scene.fadeIn + delay, scene.duration * 0.4);

  return { start, end: Math.max(start, scene.duration - scene.fadeOut) };
}

/**
 * Scene fades on `#fade` (`SceneKit.timeline`): frames are sampled at k / fps, so the fade out ends on the last
 * frame (duration − 1/fps); with fades on, the first and last frames are fully `fade_color`.
 *
 * @param {import('./motion.js').Timeline} tl
 */
export function fades(tl, scene) {
  const lastFrame = Math.max(0, scene.duration - 1 / scene.fps);
  if (scene.fadeIn > 0) {
    tl.fromTo('fade', { opacity: 1 }, { opacity: 0, duration: scene.fadeIn, ease: 'power1.out' }, 0);
  }
  if (scene.fadeOut > 0) {
    const fadeOut = Math.min(scene.fadeOut, lastFrame);
    tl.fromTo('fade', { opacity: 0 }, { opacity: 1, duration: Math.max(0.001, fadeOut), ease: 'power1.in', immediateRender: false }, lastFrame - fadeOut);
  }
}

/** Lower third with `on_screen_text` (`SceneKit.lowerThird`). Returns whether it is shown and long. */
export function lowerThird(tl, scene) {
  if (scene.onScreenText === '') {
    return { shown: false, long: false };
  }
  const window = span(scene, 0.35);
  const inDuration = Math.min(0.45, Math.max(0.01, (window.end - window.start) / 3));
  tl.fromTo('lower-third', { opacity: 0, x: -40 }, { opacity: 1, x: 0, duration: inDuration, ease: 'power2.out' }, window.start);
  const outStart = window.end - 0.35;
  if (outStart - (window.start + inDuration) >= 1) {
    tl.to('lower-third', { opacity: 0, x: -20, duration: 0.3, ease: 'power1.in' }, outStart);
  }

  return { shown: true, long: graphemes(scene.onScreenText).length > 70 };
}

/** Section kicker with a short rise (`SceneKit.kicker`). */
export function kicker(tl, scene, delay) {
  if (scene.section === '') {
    return false;
  }
  tl.fromTo('kicker', { opacity: 0, y: 16 }, { opacity: 0.9, y: 0, duration: 0.4, ease: 'power2.out' }, span(scene, delay).start);

  return true;
}
