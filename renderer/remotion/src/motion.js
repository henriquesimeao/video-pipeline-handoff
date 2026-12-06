/**
 * Deterministic timeline for the Remotion scene templates: the subset of GSAP the HyperFrames templates use
 * (`fromTo`, `to`, absolute positions, the eases below), evaluated as a pure function of the time, so a frame
 * depends only on `useCurrentFrame()` (no timers, no randomness, no DOM).
 *
 * Semantics follow a paused GSAP timeline played forwards (HyperFrames seeks it to frame / fps):
 * - before any tween of a property starts, the property has its CSS value, or the `from` value of the last
 *   `fromTo` created with `immediateRender` (GSAP's default for `fromTo`; `immediateRender: false` opts out);
 * - a tween that has started renders `from + (to − from) × ease(progress)`; after its end it holds `to`;
 * - a `to` tween starts from the value the property has when it starts.
 *
 * Transforms are written like GSAP's CSSPlugin: `translate(xPercent%, yPercent%) translate(x, y) scale(sx, sy)`.
 */

const clamp01 = (p) => (p <= 0 ? 0 : p >= 1 ? 1 : p);

function powerEase(exponent) {
  const easeIn = (p) => p ** exponent;

  return {
    in: easeIn,
    out: (p) => 1 - (1 - p) ** exponent,
    inOut: (p) => (p < 0.5 ? easeIn(p * 2) / 2 : 1 - easeIn((1 - p) * 2) / 2),
  };
}

/** GSAP `back` with an overshoot (default 1.70158, as in GSAP). */
function backEase(overshoot) {
  return {
    in: (p) => p * p * ((overshoot + 1) * p - overshoot),
    out: (p) => {
      const q = p - 1;
      return q * q * ((overshoot + 1) * q + overshoot) + 1;
    },
    inOut: (p) => {
      const o = overshoot * 1.525;
      const q = p * 2;
      return q < 1 ? (q * q * ((o + 1) * q - o)) / 2 : ((q - 2) ** 2 * ((o + 1) * (q - 2) + o) + 2) / 2;
    },
  };
}

const sine = {
  in: (p) => 1 - Math.cos((p * Math.PI) / 2),
  out: (p) => Math.sin((p * Math.PI) / 2),
  inOut: (p) => -(Math.cos(Math.PI * p) - 1) / 2,
};

/**
 * Ease function by GSAP name: `none`/`linear`, `power0`–`power4` (`.in`, `.out`, `.inOut`; bare = `.out`),
 * `sine.*`, `back.*` with an optional overshoot (`back.out(1.8)`).
 *
 * @param {string|undefined} name
 * @returns {(p: number) => number}
 */
export function ease(name = 'power1.out') {
  if (name === 'none' || name === 'linear' || name === 'power0' || /^power0\./.test(name)) {
    return (p) => p;
  }
  const match = /^(power[1-4]|sine|back)(?:\.(in|out|inOut))?(?:\(([\d.]+)\))?$/.exec(name);
  if (!match) {
    throw new Error(`unsupported ease ${name}`);
  }
  const [, family, direction = 'out', parameter] = match;
  const curves = family === 'sine' ? sine
    : family === 'back' ? backEase(parameter === undefined ? 1.70158 : Number(parameter))
      : powerEase(Number(family.slice(-1)) + 1);

  return curves[direction];
}

const TWEEN_OPTIONS = ['duration', 'ease', 'immediateRender', 'transformOrigin'];
const TRANSFORM_PROPS = ['x', 'y', 'xPercent', 'yPercent', 'scale', 'scaleX', 'scaleY'];
const TRANSFORM_DEFAULTS = { x: 0, y: 0, xPercent: 0, yPercent: 0, scale: 1, scaleX: 1, scaleY: 1 };

export class Timeline {
  constructor() {
    /** @type {Map<string, {order: number, prop: string, start: number, duration: number, from: number|undefined, to: number, ease: (p: number) => number, immediate: boolean}[]>} */
    this.tracks = new Map();
    /** @type {Map<string, string>} */
    this.origins = new Map();
    this.created = 0;
  }

  add(target, from, to, position, immediate) {
    const list = this.tracks.get(target) ?? [];
    const duration = Math.max(0, Number(to.duration ?? 0.5));
    const curve = ease(to.ease);
    if (typeof (from?.transformOrigin ?? to.transformOrigin) === 'string') {
      this.origins.set(target, from?.transformOrigin ?? to.transformOrigin);
    }
    for (const [prop, value] of Object.entries(to)) {
      if (TWEEN_OPTIONS.includes(prop)) {
        continue;
      }
      list.push({
        order: this.created,
        prop,
        start: position,
        duration,
        from: from && typeof from[prop] === 'number' ? from[prop] : undefined,
        to: value,
        ease: curve,
        immediate,
      });
      this.created += 1;
    }
    this.tracks.set(target, list);

    return this;
  }

  /** GSAP `tl.fromTo(target, from, to, position)`; `immediateRender` defaults to true. */
  fromTo(target, from, to, position = 0) {
    return this.add(target, from, to, position, to.immediateRender !== false);
  }

  /** GSAP `tl.to(target, to, position)`: starts from the value the property has at `position`. */
  to(target, to, position = 0) {
    return this.add(target, null, to, position, false);
  }

  /**
   * Value of one property at time `t`, or `fallback` when no tween touches it.
   */
  value(target, prop, t, fallback) {
    const tweens = (this.tracks.get(target) ?? []).filter((tween) => tween.prop === prop);
    if (tweens.length === 0) {
      return fallback;
    }
    let initial = fallback;
    for (const tween of tweens) {
      if (tween.immediate && tween.from !== undefined) {
        initial = tween.from;
      }
    }
    const sorted = [...tweens].sort((a, b) => a.start - b.start || a.order - b.order);
    const at = (time, limit) => {
      let value = initial;
      for (let index = 0; index < limit; index += 1) {
        const tween = sorted[index];
        if (time < tween.start) {
          break;
        }
        const from = tween.from !== undefined ? tween.from : at(tween.start, index);
        const progress = tween.duration > 0 ? clamp01((time - tween.start) / tween.duration) : 1;
        value = from + (tween.to - from) * tween.ease(progress);
      }

      return value;
    };

    return at(t, sorted.length);
  }

  /**
   * Inline style of a target at time `t`: `opacity` when a tween touches it, `transform` when any transform
   * property is tweened, `transformOrigin` when a tween set one. `css` gives the stylesheet values the
   * element starts from (e.g. `{opacity: 0}`).
   *
   * @param {string} target
   * @param {number} t seconds
   * @param {{opacity?: number}} [css]
   * @returns {{opacity?: number, transform?: string, transformOrigin?: string}}
   */
  style(target, t, css = {}) {
    const tweens = this.tracks.get(target) ?? [];
    const style = {};
    if (tweens.some((tween) => tween.prop === 'opacity')) {
      style.opacity = this.value(target, 'opacity', t, css.opacity ?? 1);
    }
    if (tweens.some((tween) => TRANSFORM_PROPS.includes(tween.prop))) {
      const v = (prop) => this.value(target, prop, t, TRANSFORM_DEFAULTS[prop]);
      const scale = v('scale');
      const scaleX = tweens.some((tween) => tween.prop === 'scaleX') ? v('scaleX') : scale;
      const scaleY = tweens.some((tween) => tween.prop === 'scaleY') ? v('scaleY') : scale;
      style.transform = `translate(${round(v('xPercent'))}%, ${round(v('yPercent'))}%) translate(${round(v('x'))}px, ${round(v('y'))}px) scale(${round(scaleX)}, ${round(scaleY)})`;
    }
    if (this.origins.has(target)) {
      style.transformOrigin = this.origins.get(target);
    }

    return style;
  }
}

/** Numbers in CSS with at most 6 decimals (no exponent for tiny values). */
function round(value) {
  const fixed = Number(value.toFixed(6));

  return Object.is(fixed, -0) ? 0 : fixed;
}
