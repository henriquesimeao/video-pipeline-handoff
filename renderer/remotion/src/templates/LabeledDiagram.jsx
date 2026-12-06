import React from 'react';
import { Img } from 'remotion';
import { CornerLogo, Fade, LowerThird, SceneRoot, useScene } from '../components.jsx';
import { mediaUrl } from '../kit.js';
import { SCENES } from '../scenes.js';

/**
 * labeled_diagram (decision 89): an AI technical illustration on the left with a gentle zoom; on the right the
 * section, the title and a highlight chip (React version of templates/hyperframes/labeled_diagram/landscape/index.html;
 * timeline in scenes.js).
 */
export function LabeledDiagram({ variables, mediaBaseUrl }) {
  const { t, scene, tl, extra } = useScene(variables, SCENES.labeled_diagram);
  const imageUrl = mediaUrl(mediaBaseUrl, extra.image);

  return (
    <SceneRoot id="labeled_diagram" scene={scene}>
      <picture id="panel" className="layer" style={tl.style('panel', t, { opacity: 0 })}>
        {imageUrl ? <Img id="image" alt="" src={imageUrl} style={tl.style('image', t)} /> : <img id="image" alt="" />}
      </picture>
      <div id="column" className="layer">
        <div id="kicker" className="kicker" style={tl.style('kicker', t, { opacity: 0 })}>{extra.hasKicker ? scene.section : null}</div>
        <div id="accent" style={tl.style('accent', t)} />
        <div id="title" className={`heading${extra.titleLong ? ' is-long' : ''}`} style={tl.style('title', t, { opacity: 0 })}>{extra.title || null}</div>
        <div id="chip" style={tl.style('chip', t, { opacity: 0 })}>{extra.highlight || null}</div>
      </div>
      <CornerLogo url={mediaUrl(mediaBaseUrl, scene.logo)} />
      <LowerThird tl={tl} t={t} scene={scene} info={extra.lower} />
      <Fade tl={tl} t={t} />
    </SceneRoot>
  );
}
