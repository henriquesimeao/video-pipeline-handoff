/**
 * Length and frame rate of a scene composition come from the request (input props `frames`, `fps` sent by the
 * service): no rounding, no default at render time. A value out of range fails the render.
 */
function positiveInteger(value, name, max) {
  if (!Number.isInteger(value) || value < 1 || value > max) {
    throw new Error(`${name} must be an integer between 1 and ${max} (got ${JSON.stringify(value)})`);
  }

  return value;
}

export function calculateMetadata({ props }) {
  const fps = positiveInteger(props.fps, 'fps', 240);

  return { durationInFrames: positiveInteger(props.frames, 'frames', 86_400 * fps), fps };
}
