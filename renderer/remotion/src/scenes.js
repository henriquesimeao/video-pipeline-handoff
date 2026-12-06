/**
 * Timelines of the Remotion scene templates: for each key, `build(variables)(tl, scene)` adds the tweens the
 * HyperFrames template (`templates/hyperframes/<key>/landscape/index.html`) adds to its GSAP timeline, in the
 * same order, at the same times, and returns the values the React component needs. Plain JS (no JSX), so the
 * tests can run it both on {@link import('./motion.js').Timeline} and on the real GSAP and compare every frame.
 *
 * Tween targets are element ids (`'year'` for `#year`).
 */
import { HOLD_ZOOM, MAX_CLIP_FRAMES, clipFit } from './clip-fit.js';
import { choice, fades, graphemes, kicker, lowerThird, media, number, span, text } from './kit.js';

export const IMAGE_MOVES = {
  // Scale >= 1 keeps the cover fit; pans move 4 % of the width inside the 6 % margin that scale 1.12 gives.
  zoom_in: [{ scale: 1, xPercent: 0 }, { scale: 1.12, xPercent: 0 }],
  zoom_out: [{ scale: 1.12, xPercent: 0 }, { scale: 1, xPercent: 0 }],
  pan_left: [{ scale: 1.12, xPercent: 4 }, { scale: 1.12, xPercent: -4 }],
  pan_right: [{ scale: 1.12, xPercent: -4 }, { scale: 1.12, xPercent: 4 }],
};

function imageMotion(variables) {
  return (tl, scene) => {
    fades(tl, scene);
    const image = media(variables.image);
    if (image) {
      const [from, to] = IMAGE_MOVES[choice(variables.motion, Object.keys(IMAGE_MOVES), 'zoom_in')];
      tl.fromTo('image', { ...from }, { ...to, duration: scene.duration, ease: 'none' }, 0);
    }

    return { image, lower: lowerThird(tl, scene) };
  };
}

function timeline(variables) {
  return (tl, scene) => {
    fades(tl, scene);
    const year = text(variables.year, 20);
    const label = text(variables.label, 120);
    const window = span(scene, 0.1);
    const start = window.start;
    const rest = Math.max(0.01, window.end - start);
    // Entrance beats, compressed for short scenes (never past 40 % of the time left).
    const beat = Math.min(0.35, rest * 0.1);

    tl.fromTo('glow', { opacity: 0, x: 0 }, { opacity: 0.35, x: 160, duration: scene.duration, ease: 'none' }, 0);
    tl.fromTo('track', { opacity: 0 }, { opacity: 0.22, duration: beat * 1.2, ease: 'power1.out' }, start);
    // The bar fills to the marker in the middle, then keeps creeping right until the end of the scene.
    tl.fromTo('progress', { scaleX: 0 }, { scaleX: 0.5, duration: beat * 3, ease: 'power2.out' }, start);
    tl.to('progress', { scaleX: 0.62, duration: Math.max(0.01, scene.duration - start - beat * 3), ease: 'none' }, start + beat * 3);
    tl.fromTo('marker', { opacity: 0, scale: 0.3 }, { opacity: 1, scale: 1, duration: beat * 1.4, ease: 'back.out(2)' }, start + beat * 2.4);

    let yearSize = '';
    if (year !== '') {
      const length = graphemes(year).length;
      yearSize = length <= 6 ? 'size-l' : length <= 10 ? 'size-m' : length <= 14 ? 'size-s' : 'size-xs';
      tl.fromTo('year', { opacity: 0, y: 50 }, { opacity: 1, y: 0, duration: beat * 2, ease: 'power3.out' }, start + beat);
      tl.fromTo('year', { scale: 1 }, { scale: 1.04, duration: Math.max(0.01, scene.duration - start - beat * 3), ease: 'none' }, start + beat * 3);
    }
    if (label !== '') {
      tl.fromTo('label', { opacity: 0, y: 30 }, { opacity: 1, y: 0, duration: beat * 2, ease: 'power2.out' }, start + beat * 3);
    }
    const hasKicker = kicker(tl, scene, 0.1);

    return { year, yearSize, label, labelLong: graphemes(label).length > 60, hasKicker, lower: lowerThird(tl, scene) };
  };
}

function labeledDiagram(variables) {
  return (tl, scene) => {
    fades(tl, scene);
    const title = text(variables.title, 80);
    const highlight = text(variables.highlight_label, 40);
    const image = media(variables.image);
    const window = span(scene, 0.05);
    const start = window.start;
    const beat = Math.min(0.35, Math.max(0.01, window.end - start) * 0.1);

    tl.fromTo('panel', { opacity: 0, x: -40 }, { opacity: 1, x: 0, duration: beat * 2, ease: 'power2.out' }, start);
    if (image) {
      tl.fromTo('image', { scale: 1 }, { scale: 1.08, duration: scene.duration, ease: 'none' }, 0);
    }
    tl.fromTo('accent', { scaleX: 0 }, { scaleX: 1, duration: beat * 1.5, ease: 'power2.out' }, start + beat);
    if (title !== '') {
      tl.fromTo('title', { opacity: 0, y: 30 }, { opacity: 1, y: 0, duration: beat * 2, ease: 'power3.out' }, start + beat);
    }
    if (highlight !== '') {
      tl.fromTo('chip', { opacity: 0, scale: 0.85, transformOrigin: '0% 50%' }, { opacity: 1, scale: 1, duration: beat * 1.6, ease: 'back.out(1.8)' }, start + beat * 3);
    }
    const hasKicker = kicker(tl, scene, 0.05);

    return { title, titleLong: graphemes(title).length > 32, highlight, image, hasKicker, lower: lowerThird(tl, scene) };
  };
}

function narratorCard(variables) {
  return (tl, scene) => {
    fades(tl, scene);
    const channelName = text(variables.channel_name, 60);
    const window = span(scene, 0.05);
    const start = window.start;
    const beat = Math.min(0.35, Math.max(0.01, window.end - start) * 0.1);

    // Two soft glows drift slowly in opposite directions over the whole scene.
    tl.fromTo('glow-a', { opacity: 0.4, x: 0, y: 0 }, { opacity: 0.55, x: 220, y: 90, duration: scene.duration, ease: 'sine.inOut' }, 0);
    tl.fromTo('glow-b', { opacity: 0.25, x: 0, y: 0 }, { opacity: 0.4, x: -200, y: -70, duration: scene.duration, ease: 'sine.inOut' }, 0);
    if (scene.logo) {
      tl.fromTo('brand-logo', { opacity: 0, scale: 0.9 }, { opacity: 1, scale: 1, duration: beat * 2, ease: 'power2.out' }, start);
    }
    if (channelName !== '') {
      tl.fromTo('channel-name', { opacity: 0, y: 30 }, { opacity: 1, y: 0, duration: beat * 2, ease: 'power3.out' }, start + beat);
    }
    tl.fromTo('rule', { scaleX: 0 }, { scaleX: 1, duration: beat * 1.5, ease: 'power2.out' }, start + beat * 2);
    if (scene.section !== '') {
      tl.fromTo('section-label', { opacity: 0, y: 20 }, { opacity: 0.92, y: 0, duration: beat * 2, ease: 'power2.out' }, start + beat * 2.5);
    }

    return { channelName, nameLong: graphemes(channelName).length > 24, lower: lowerThird(tl, scene) };
  };
}

/**
 * character_clip (T18b; decision 104): the fitted clip (lib/clip.mjs writes it at FITTED_CLIP) plays 1:1; when its
 * last frame is held, the frame zooms from 1 to HOLD_ZOOM until the end of the scene.
 */
function characterClip(variables) {
  return (tl, scene) => {
    fades(tl, scene);
    const clip = media(variables.clip);
    const fit = clipFit({ clipFrames: number(variables.clip_frames, 0, 0, MAX_CLIP_FRAMES), clipFps: number(variables.clip_fps, 0, 0, 240), sceneS: scene.duration });
    if (clip !== '' && fit && fit.holdStartS !== null && fit.holdStartS < scene.duration) {
      tl.fromTo('clip-frame', { scale: 1 }, { scale: HOLD_ZOOM, duration: scene.duration - fit.holdStartS, ease: 'none' }, fit.holdStartS);
    }

    return { clip, fit, lower: lowerThird(tl, scene) };
  };
}

/** `build(variables)` per template key. */
export const SCENES = {
  image_motion: imageMotion,
  timeline,
  labeled_diagram: labeledDiagram,
  narrator_card: narratorCard,
  character_clip: characterClip,
};
