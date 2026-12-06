import React, { useMemo } from 'react';
import { Img, useCurrentFrame, useVideoConfig } from 'remotion';
import { brandStyle, common } from './kit.js';
import { Timeline } from './motion.js';

/** 1×1 transparent GIF: the HyperFrames corner logo's placeholder `src`, kept so the DOM matches. */
const BLANK = 'data:image/gif;base64,R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

/**
 * Time and cleaned common variables of the current frame, plus the template's timeline (built once per set of
 * variables; a frame only evaluates it). `build(variables)(tl, scene)` adds the template's tweens (scenes.js) and
 * returns any extra values the template needs.
 *
 * @template T
 * @param {Record<string, unknown>} variables
 * @param {(variables: Record<string, unknown>) => (tl: Timeline, scene: ReturnType<typeof common>) => T} build
 * @returns {{t: number, scene: ReturnType<typeof common>, tl: Timeline, extra: T}}
 */
export function useScene(variables, build) {
  const frame = useCurrentFrame();
  const { fps, durationInFrames } = useVideoConfig();
  const built = useMemo(() => {
    const scene = common(variables, durationInFrames, fps);
    const tl = new Timeline();
    const extra = build(variables)(tl, scene);
    return { scene, tl, extra };
  }, [variables, durationInFrames, fps, build]);

  return { t: frame / fps, ...built };
}

/** The composition root: `#root` with the template key and the brand custom properties (`SceneKit.brand`). */
export function SceneRoot({ id, scene, children }) {
  return (
    <div id="root" data-composition-id={id} style={brandStyle(scene)}>
      {children}
    </div>
  );
}

/** Corner logo (top right); the placeholder when the channel has none, like the HTML templates. */
export function CornerLogo({ url }) {
  return url
    ? <Img id="logo" className="layer corner-logo" alt="" src={url} style={{ opacity: 0.92 }} />
    : <img id="logo" className="layer corner-logo" alt="" src={BLANK} />;
}

/** Lower third with `on_screen_text` (always in the DOM, empty and hidden when there is no text). */
export function LowerThird({ tl, t, scene, info }) {
  return (
    <div id="lower-third" className={`layer lower-third${info.long ? ' is-long' : ''}`} style={tl.style('lower-third', t, { opacity: 0 })}>
      {info.shown ? scene.onScreenText : null}
    </div>
  );
}

/** Fade from / to `fade_color` at the scene edges (always on top). */
export function Fade({ tl, t }) {
  return <div id="fade" className="layer fade" style={tl.style('fade', t, { opacity: 0 })} />;
}
