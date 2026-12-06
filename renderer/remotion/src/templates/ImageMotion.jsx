import React from 'react';
import { Img } from 'remotion';
import { CornerLogo, Fade, LowerThird, SceneRoot, useScene } from '../components.jsx';
import { mediaUrl } from '../kit.js';
import { SCENES } from '../scenes.js';

/**
 * image_motion (decisions 76, 77): one image with a slow Ken Burns move over the whole scene, cover-fit
 * (React version of templates/hyperframes/image_motion/landscape/index.html; timeline in scenes.js).
 */
export function ImageMotion({ variables, mediaBaseUrl }) {
  const { t, scene, tl, extra } = useScene(variables, SCENES.image_motion);
  const imageUrl = mediaUrl(mediaBaseUrl, extra.image);

  return (
    <SceneRoot id="image_motion" scene={scene}>
      {imageUrl
        ? <Img id="image" className="layer full" alt="" src={imageUrl} style={{ opacity: 1, ...tl.style('image', t) }} />
        : <img id="image" className="layer full" alt="" />}
      <CornerLogo url={mediaUrl(mediaBaseUrl, scene.logo)} />
      <LowerThird tl={tl} t={t} scene={scene} info={extra.lower} />
      <Fade tl={tl} t={t} />
    </SceneRoot>
  );
}
