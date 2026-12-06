import { copyFile, cp, mkdir, readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { CSP_META, GUARD_NAME, GUARD_SCRIPT, GUARD_SOURCE } from '../../lib/generated.mjs';
import { SHARED_DIR, TEMPLATES_ROOT, setCompositionDuration } from '../../lib/templates.mjs';
import { RENDERER_ROOT } from './helpers.mjs';

/** Hand-written sample generated_animation pages (`svg`: GSAP + SVG; `three`: three.js). */
export const GENERATED_FIXTURES = path.join(RENDERER_ROOT, 'tests', 'fixtures', 'generated');

export function samplePage(name) {
  return readFile(path.join(GENERATED_FIXTURES, name, 'index.html'), 'utf8');
}

/**
 * A small valid generated page: the required head, a root with `data-duration`, GSAP + `_shared/`, the timeline
 * registered; `script` runs inside the inline classic script after the timeline exists (`tl`, `kit`, `scene` in
 * scope), `module` is the body of an inline module script, `head`/`body` are added to those elements.
 */
export function minimalPage({ head = '', body = '', script = '', module = '', duration = 1 } = {}) {
  return `<!DOCTYPE html>
<html lang="en" data-composition-variables='[{"id":"duration_s","type":"number","label":"Scene length (s)","default":${duration}}]'>
<head>
  ${CSP_META}
  ${GUARD_SCRIPT}
  <meta charset="utf-8">
  <style>
    @import url("_shared/scene.css");
    html, body, #root { width: 1920px; height: 1080px; } #box { left: 200px; top: 300px; width: 300px; height: 300px; background: var(--color-primary); }
  </style>
  ${head}
</head>
<body>
  <div id="root" data-composition-id="generated_animation" data-width="1920" data-height="1080" data-duration="${duration}">
    <div id="box" class="layer"></div>
    <div id="fade" class="layer fade"></div>
    ${body}
  </div>
  <script src="_vendor/gsap.min.js"></script>
  <script src="_shared/scene.js"></script>
  <script>
    (function () {
      var kit = window.SceneKit;
      var scene = kit.common(window.__hyperframes.getVariables());
      kit.brand(kit.byId('root'), scene);
      var tl = kit.timeline(scene);
      tl.fromTo('#box', { x: 0 }, { x: 1200, duration: scene.duration, ease: 'none' }, 0);
      ${script}
      kit.finish(tl, scene);
      window.__timelines = window.__timelines || {};
      window.__timelines['generated_animation'] = tl;
    })();
  </script>
  ${module ? `<script type="module">\n${module}\n  </script>` : ''}
</body>
</html>
`;
}

/**
 * Writes a generated scene folder the way Laravel does (T24a): `index.html` (with the root `data-duration` set when
 * `durationS` is given), `guard.js` copied from the template folder, `_shared/`, and `media/` files.
 *
 * @param {string} targetDir
 * @param {string} html
 * @param {{durationS?: number|null, media?: Record<string, string|Buffer>}} [options]
 */
export async function stageGenerated(targetDir, html, { durationS = null, media = {} } = {}) {
  await mkdir(targetDir, { recursive: true });
  await writeFile(path.join(targetDir, 'index.html'), durationS === null ? html : setCompositionDuration(html, durationS));
  await copyFile(GUARD_SOURCE, path.join(targetDir, GUARD_NAME));
  await cp(path.join(TEMPLATES_ROOT, SHARED_DIR), path.join(targetDir, SHARED_DIR), { recursive: true });
  for (const [name, content] of Object.entries(media)) {
    await mkdir(path.join(targetDir, 'media'), { recursive: true });
    await writeFile(path.join(targetDir, 'media', name), content);
  }

  return targetDir;
}
