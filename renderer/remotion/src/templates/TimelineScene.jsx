import React from 'react';
import { CornerLogo, Fade, LowerThird, SceneRoot, useScene } from '../components.jsx';
import { mediaUrl } from '../kit.js';
import { SCENES } from '../scenes.js';

/**
 * timeline (params `year`, `label`): a big year and its label over a timeline bar that fills up to a marker
 * (React version of templates/hyperframes/timeline/landscape/index.html; timeline in scenes.js).
 */
export function TimelineScene({ variables, mediaBaseUrl }) {
  const { t, scene, tl, extra } = useScene(variables, SCENES.timeline);

  return (
    <SceneRoot id="timeline" scene={scene}>
      <div id="glow" className="layer" style={tl.style('glow', t, { opacity: 0 })} />
      <div id="kicker" className="layer kicker" style={tl.style('kicker', t, { opacity: 0 })}>{extra.hasKicker ? scene.section : null}</div>
      <div id="year" className={`layer heading${extra.yearSize ? ` ${extra.yearSize}` : ''}`} style={tl.style('year', t, { opacity: 0 })}>{extra.year || null}</div>
      <div id="track" className="layer" style={tl.style('track', t, { opacity: 0 })} />
      <div id="progress" className="layer" style={tl.style('progress', t)} />
      <div id="marker" className="layer" style={tl.style('marker', t, { opacity: 0 })} />
      <div id="label" className={`layer${extra.labelLong ? ' is-long' : ''}`} style={tl.style('label', t, { opacity: 0 })}>{extra.label || null}</div>
      <CornerLogo url={mediaUrl(mediaBaseUrl, scene.logo)} />
      <LowerThird tl={tl} t={t} scene={scene} info={extra.lower} />
      <Fade tl={tl} t={t} />
    </SceneRoot>
  );
}
