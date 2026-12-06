/*
 * Shared script of the HyperFrames scene templates (T14a), copied next to each scene's index.html as
 * `_shared/scene.js` and loaded after `_vendor/gsap.min.js`. Defines `window.SceneKit`.
 *
 * Every value of `window.__hyperframes.getVariables()` is treated as untrusted text: strings are cleaned
 * (control characters removed, whitespace collapsed, cut at a grapheme limit), colours must be `#rrggbb`,
 * font names may only contain letters, digits, spaces and `-`/`_`, media paths must be relative paths under
 * `media/` (no `..`, no scheme, so nothing is loaded from the network), numbers are clamped. Invalid values fall
 * back to the declared default. Text reaches the page only through `textContent`.
 *
 * Motion is deterministic: one paused GSAP timeline with absolute positions, registered by the template in
 * `window.__timelines[<composition id>]`, ending exactly at the root `data-duration` ({@link finish}); the scene
 * length comes from that attribute (what HyperFrames renders), `duration_s` only when the root has none.
 */
(function () {
  'use strict';

  var COLOR = /^#[0-9a-fA-F]{6}$/;
  var FONT = /^[A-Za-z0-9 _-]{1,60}$/;
  var MEDIA = /^media\/[A-Za-z0-9_][A-Za-z0-9._-]*(\/[A-Za-z0-9_][A-Za-z0-9._-]*)*$/;
  var CONTROL = /[\u0000-\u001F\u007F-\u009F\u2028\u2029]/g;
  var DEFAULT_FONT_STACK = 'Inter, "Noto Sans", sans-serif';
  /** Frame rate when the root has no valid `data-fps` (decision 67). */
  var DEFAULT_FPS = 30;

  var COMMON_DEFAULTS = {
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
    on_screen_text: ''
  };

  var segmenter = typeof Intl !== 'undefined' && Intl.Segmenter ? new Intl.Segmenter(undefined, { granularity: 'grapheme' }) : null;

  function graphemes(value) {
    if (segmenter) {
      return Array.from(segmenter.segment(value), function (part) { return part.segment; });
    }

    return Array.from(value);
  }

  /** Clean one-line text, at most `max` graphemes (cut with an ellipsis). */
  function text(value, max) {
    if (typeof value === 'number' && isFinite(value)) {
      value = String(value);
    }
    if (typeof value !== 'string') {
      return '';
    }
    var clean = value.replace(CONTROL, ' ').replace(/\s+/g, ' ').trim();
    var parts = graphemes(clean);
    if (max && parts.length > max) {
      return parts.slice(0, max - 1).join('').trimEnd() + '\u2026';
    }

    return clean;
  }

  function number(value, fallback, min, max) {
    var parsed = typeof value === 'string' && value.trim() !== '' ? Number(value) : value;
    if (typeof parsed !== 'number' || !isFinite(parsed)) {
      return fallback;
    }

    return Math.min(max, Math.max(min, parsed));
  }

  function color(value, fallback) {
    return typeof value === 'string' && COLOR.test(value.trim()) ? value.trim().toLowerCase() : fallback;
  }

  function font(value, fallback) {
    return typeof value === 'string' && FONT.test(value.trim()) ? value.trim() : fallback;
  }

  /** A relative path under `media/`, or '' (never a URL, never `..`). */
  function media(value) {
    if (typeof value !== 'string') {
      return '';
    }
    var path = value.trim();

    return MEDIA.test(path) && path.split('/').indexOf('..') === -1 ? path : '';
  }

  function choice(value, allowed, fallback) {
    return allowed.indexOf(value) === -1 ? fallback : value;
  }

  function rgb(hex) {
    var n = parseInt(hex.slice(1), 16);

    return [(n >> 16) & 255, (n >> 8) & 255, n & 255].join(', ');
  }

  function fontStack(name) {
    return name === 'Inter' ? DEFAULT_FONT_STACK : '"' + name + '", ' + DEFAULT_FONT_STACK;
  }

  /** A positive finite number from an attribute value, or null. */
  function positive(value) {
    if (typeof value !== 'string' || value.trim() === '') {
      return null;
    }
    var parsed = Number(value);

    return isFinite(parsed) && parsed > 0 ? parsed : null;
  }

  /**
   * The composition root's `data-duration` (what HyperFrames renders: ceil(data-duration × fps) frames) and
   * `data-fps` (default 30). The root is the element with `data-composition-id`.
   *
   * @returns {{duration: number|null, fps: number}}
   */
  function rootTiming(root) {
    var element = root || (typeof document !== 'undefined' && document.querySelector ? document.querySelector('[data-composition-id]') : null);
    var read = function (name) {
      return element && element.getAttribute ? element.getAttribute(name) : null;
    };
    var fps = positive(read('data-fps'));

    return { duration: positive(read('data-duration')), fps: fps && fps <= 240 ? fps : DEFAULT_FPS };
  }

  /**
   * Common variables, cleaned. The scene length is the root `data-duration` (T14c writes it, README "Frames");
   * `duration_s` is only the fallback when the root has none. Fades are clamped so that together they never
   * exceed the scene. `fade_color` defaults to `color_background` (decision 90: no dip to black).
   *
   * @param {object} raw variables from `window.__hyperframes.getVariables()`
   * @param {Element} [root] composition root (default: the element with `data-composition-id`)
   */
  function common(raw, root) {
    var v = raw || {};
    var timing = rootTiming(root);
    var duration = timing.duration !== null
      ? Math.min(86400, Math.max(0.01, timing.duration))
      : number(v.duration_s, COMMON_DEFAULTS.duration_s, 0.1, 86400);
    var fadeIn = number(v.fade_in_ms, COMMON_DEFAULTS.fade_in_ms, 0, 5000) / 1000;
    var fadeOut = number(v.fade_out_ms, COMMON_DEFAULTS.fade_out_ms, 0, 5000) / 1000;
    if (fadeIn + fadeOut > duration) {
      var scale = duration / (fadeIn + fadeOut);
      fadeIn *= scale;
      fadeOut *= scale;
    }
    var colorBackground = color(v.color_background, COMMON_DEFAULTS.color_background);

    return {
      duration: duration,
      fps: timing.fps,
      fadeIn: fadeIn,
      fadeOut: fadeOut,
      fadeColor: color(v.fade_color, colorBackground),
      colorPrimary: color(v.color_primary, COMMON_DEFAULTS.color_primary),
      colorBackground: colorBackground,
      colorText: color(v.color_text, COMMON_DEFAULTS.color_text),
      fontHeading: font(v.font_heading, COMMON_DEFAULTS.font_heading),
      fontBody: font(v.font_body, COMMON_DEFAULTS.font_body),
      logo: media(v.logo),
      section: text(v.section, 80),
      onScreenText: text(v.on_screen_text, 120)
    };
  }

  function byId(id) {
    return document.getElementById(id);
  }

  function setText(element, value) {
    if (element) {
      element.textContent = value;
    }
  }

  /** Brand colours and fonts as CSS custom properties on #root. */
  function brand(root, scene) {
    root.style.setProperty('--color-primary', scene.colorPrimary);
    root.style.setProperty('--color-background', scene.colorBackground);
    root.style.setProperty('--color-background-rgb', rgb(scene.colorBackground));
    root.style.setProperty('--color-text', scene.colorText);
    root.style.setProperty('--font-heading', fontStack(scene.fontHeading));
    root.style.setProperty('--font-body', fontStack(scene.fontBody));
    root.style.setProperty('--fade-color', scene.fadeColor);
  }

  /** Shows an <img> with a media path; leaves it empty and invisible when the path is ''. */
  function image(element, path, opacity) {
    if (!element || !path) {
      return false;
    }
    element.setAttribute('src', path);
    element.style.opacity = String(opacity === undefined ? 1 : opacity);

    return true;
  }

  /**
   * Creates the paused timeline with the scene fades. The template registers it itself in
   * `window.__timelines` (HyperFrames lint looks for that line in the composition file).
   * Frames are sampled at k / fps (fps from the root `data-fps`, default 30), so the last frame of a scene is at
   * duration − 1/fps: the fade out ends there, and the first and last frames are fully `fade_color` when the
   * fades are on.
   */
  function timeline(scene) {
    var tl = gsap.timeline({ paused: true });
    var fade = byId('fade');
    var lastFrame = Math.max(0, scene.duration - 1 / scene.fps);
    if (fade) {
      if (scene.fadeIn > 0) {
        tl.fromTo(fade, { opacity: 1 }, { opacity: 0, duration: scene.fadeIn, ease: 'power1.out' }, 0);
      }
      if (scene.fadeOut > 0) {
        var fadeOut = Math.min(scene.fadeOut, lastFrame);
        tl.fromTo(fade, { opacity: 0 }, { opacity: 1, duration: Math.max(0.001, fadeOut), ease: 'power1.in', immediateRender: false }, lastFrame - fadeOut);
      }
    }

    return tl;
  }

  /** Last call of a template: nothing may extend the timeline past the scene. */
  function finish(tl, scene) {
    tl.set({}, {}, scene.duration);

    return tl;
  }

  /**
   * Window in which an element may be on screen between the fades: [start, end], end ≥ start.
   */
  function window_(scene, delay) {
    var start = Math.min(scene.fadeIn + delay, scene.duration * 0.4);
    var end = Math.max(start, scene.duration - scene.fadeOut);

    return { start: start, end: end };
  }

  /**
   * Animated lower third (#lower-third) with `on_screen_text`: slides in after the fade in, out before the
   * fade out; stays on until the end when the scene is too short to animate it out.
   */
  function lowerThird(tl, scene) {
    var element = byId('lower-third');
    if (!element || scene.onScreenText === '') {
      return;
    }
    setText(element, scene.onScreenText);
    if (graphemes(scene.onScreenText).length > 70) {
      element.classList.add('is-long');
    }
    var span = window_(scene, 0.35);
    var inDuration = Math.min(0.45, Math.max(0.01, (span.end - span.start) / 3));
    tl.fromTo(element, { opacity: 0, x: -40 }, { opacity: 1, x: 0, duration: inDuration, ease: 'power2.out' }, span.start);
    var outStart = span.end - 0.35;
    if (outStart - (span.start + inDuration) >= 1) {
      tl.to(element, { opacity: 0, x: -20, duration: 0.3, ease: 'power1.in' }, outStart);
    }
  }

  /** Section kicker (#kicker) shown with a short rise. */
  function kicker(tl, scene, delay) {
    var element = byId('kicker');
    if (!element || scene.section === '') {
      return;
    }
    setText(element, scene.section);
    tl.fromTo(element, { opacity: 0, y: 16 }, { opacity: 0.9, y: 0, duration: 0.4, ease: 'power2.out' }, window_(scene, delay).start);
  }

  window.SceneKit = {
    COMMON_DEFAULTS: COMMON_DEFAULTS,
    text: text,
    number: number,
    color: color,
    font: font,
    media: media,
    choice: choice,
    graphemes: graphemes,
    rootTiming: rootTiming,
    common: common,
    byId: byId,
    setText: setText,
    brand: brand,
    image: image,
    timeline: timeline,
    finish: finish,
    span: window_,
    lowerThird: lowerThird,
    kicker: kicker
  };
})();
