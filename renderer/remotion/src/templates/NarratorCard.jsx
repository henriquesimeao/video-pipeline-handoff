import React from 'react';
import { Img } from 'remotion';
import { Fade, LowerThird, SceneRoot, useScene } from '../components.jsx';
import { mediaUrl } from '../kit.js';
import { SCENES } from '../scenes.js';

/**
 * narrator_card (decision 78): channel logo, channel name and the current section over two drifting glows
 * (React version of templates/hyperframes/narrator_card/landscape/index.html; timeline in scenes.js).
 */
export function NarratorCard({ variables, mediaBaseUrl }) {
  const { t, scene, tl, extra } = useScene(variables, SCENES.narrator_card);
  const logoUrl = mediaUrl(mediaBaseUrl, scene.logo);

  return (
    <SceneRoot id="narrator_card" scene={scene}>
      <div id="glow-a" className="layer" style={tl.style('glow-a', t, { opacity: 0 })} />
      <div id="glow-b" className="layer" style={tl.style('glow-b', t, { opacity: 0 })} />
      <div id="card" className="layer">
        {logoUrl
          ? <Img id="brand-logo" alt="" src={logoUrl} style={tl.style('brand-logo', t, { opacity: 0 })} />
          : <img id="brand-logo" className="is-empty" alt="" />}
        <div id="channel-name" className={`heading${extra.nameLong ? ' is-long' : ''}`} style={tl.style('channel-name', t, { opacity: 0 })}>{extra.channelName || null}</div>
        <div id="rule" style={tl.style('rule', t)} />
        <div id="section-label" style={tl.style('section-label', t, { opacity: 0 })}>{scene.section || null}</div>
      </div>
      <LowerThird tl={tl} t={t} scene={scene} info={extra.lower} />
      <Fade tl={tl} t={t} />
    </SceneRoot>
  );
}
