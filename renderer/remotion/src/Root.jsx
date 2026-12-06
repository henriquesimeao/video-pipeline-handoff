import React from 'react';
import { Composition } from 'remotion';
import { calculateMetadata } from './metadata.js';
import { CharacterClip } from './templates/CharacterClip.jsx';
import { ImageMotion } from './templates/ImageMotion.jsx';
import { LabeledDiagram } from './templates/LabeledDiagram.jsx';
import { NarratorCard } from './templates/NarratorCard.jsx';
import { TimelineScene } from './templates/TimelineScene.jsx';

/**
 * One composition per scene template key. Remotion ids allow only letters, digits and `-`, so the id is the key
 * with `_` → `-` (`remotionCompositionId()` in lib/args.mjs). All are 1920×1080 (decision 67); length and frame
 * rate come from the input props (`frames`, `fps`) sent by the service.
 */
export const TEMPLATES = {
  image_motion: ImageMotion,
  timeline: TimelineScene,
  labeled_diagram: LabeledDiagram,
  narrator_card: NarratorCard,
  character_clip: CharacterClip,
};

const DEFAULT_PROPS = { frames: 150, fps: 30, mediaBaseUrl: '', variables: {} };

export function RemotionRoot() {
  return (
    <>
      {Object.entries(TEMPLATES).map(([key, component]) => (
        <Composition
          key={key}
          id={key.replace(/_/g, '-')}
          component={component}
          width={1920}
          height={1080}
          fps={30}
          durationInFrames={DEFAULT_PROPS.frames}
          defaultProps={DEFAULT_PROPS}
          calculateMetadata={calculateMetadata}
        />
      ))}
    </>
  );
}
