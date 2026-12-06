import React from 'react';
import { OffthreadVideo } from 'remotion';
import { CornerLogo, Fade, LowerThird, SceneRoot, useScene } from '../components.jsx';
import { FITTED_CLIP } from '../clip-fit.js';
import { mediaUrl } from '../kit.js';
import { SCENES } from '../scenes.js';

/**
 * character_clip (T18b; decision 104): a clip of the character bank, muted, cover-fit, with the common fades and
 * lower third (React version of templates/hyperframes/character_clip/landscape/index.html; timeline in scenes.js).
 * The service renders from a copy of the scene folder where FITTED_CLIP is the clip already fitted to the scene
 * (lib/clip.mjs: exactly the scene's frames at its fps, 1920×1080, no audio), so frame k of the scene is frame k of
 * that file: `<OffthreadVideo>` extracts it exactly with Remotion's compositor.
 */
export function CharacterClip({ variables, mediaBaseUrl }) {
  const { t, scene, tl, extra } = useScene(variables, SCENES.character_clip);
  const clipUrl = extra.clip ? mediaUrl(mediaBaseUrl, FITTED_CLIP) : '';

  return (
    <SceneRoot id="character_clip" scene={scene}>
      <div id="clip-frame" className="layer full" style={tl.style('clip-frame', t)}>
        {clipUrl ? <OffthreadVideo id="clip" src={clipUrl} muted /> : null}
      </div>
      <CornerLogo url={mediaUrl(mediaBaseUrl, scene.logo)} />
      <LowerThird tl={tl} t={t} scene={scene} info={extra.lower} />
      <Fade tl={tl} t={t} />
    </SceneRoot>
  );
}
