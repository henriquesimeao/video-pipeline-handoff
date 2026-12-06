/**
 * T21 spike: the three.js part of elevator_3d (not a catalog template).
 *
 * HyperFrames contract (runtimes.md, path-tracing.md): setup runs behind window.__hf.buildReady['elevator_3d']
 * (registered synchronously by index.html); it builds the scene with Math.random seeded, awaits
 * renderer.compileAsync, draws one throwaway frame and reads one pixel back, then resolves. After that every frame
 * is drawn inside the `hf-seek` listener from the seek time alone: no animation loop, no clock, no timers.
 *
 * Units are metres, y up. The car rests with its floor at y = 0; at SNAP_AT a hoist cable breaks, the car falls
 * DROP_TOTAL metres and the safety-brake wedges clamp the guide rails.
 */
import * as THREE from './lib/three/three.module.js';

const W = 1920;
const H = 1080;
const SNAP_AT = 5.0;
/** Free fall after the snap, then braking on the rails (s, m). */
const FALL_S = 0.3;
const FALL_DROP = 0.28;
const DROP_TOTAL = 0.4;
const CLAMP_START = SNAP_AT + 0.22;
const CLAMP_S = 0.1;

const state = window.__elevator;
const variables = window.__hyperframes.getVariables();
const FULL = variables.variant !== 'lite';

/** mulberry32: a small seeded PRNG (runtimes.md). */
function mulberry32(seed) {
  let a = seed >>> 0;

  return function () {
    a = (a + 0x6d2b79f5) >>> 0;
    let t = a;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);

    return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
  };
}

const clamp01 = (x) => Math.min(1, Math.max(0, x));
const easeInOut = (x) => { const c = clamp01(x); return c * c * (3 - 2 * c); };
const easeOut = (x) => 1 - Math.pow(1 - clamp01(x), 3);

// ---------------------------------------------------------------------------------------------------------------
// Motion: pure functions of t.

/** Car floor height (m): still, free fall, braking on the wedges, then a small damped settle. */
function carY(t) {
  const tau = t - SNAP_AT;
  if (tau <= 0) {
    return 0;
  }
  const accel = (2 * FALL_DROP) / (FALL_S * FALL_S);
  if (tau <= FALL_S) {
    return -0.5 * accel * tau * tau;
  }
  const v = accel * FALL_S;
  const brakeDist = DROP_TOTAL - FALL_DROP;
  const decel = (v * v) / (2 * brakeDist);
  const brakeS = v / decel;
  const tb = tau - FALL_S;
  if (tb <= brakeS) {
    return -FALL_DROP - (v * tb - 0.5 * decel * tb * tb);
  }
  const ts = tb - brakeS;

  return -DROP_TOTAL + 0.012 * Math.exp(-ts * 7) * Math.sin(ts * 38);
}

/** Wedge clamp progress 0..1 (wedges slide up and in against the rail blade). */
const clamp = (t) => easeOut((t - CLAMP_START) / CLAMP_S);

// ---------------------------------------------------------------------------------------------------------------
// Scene.

const nativeRandom = Math.random;
Math.random = mulberry32(0x7e1e);

const canvas = document.getElementById('gl');
const renderer = new THREE.WebGLRenderer({ canvas, antialias: FULL, preserveDrawingBuffer: true, powerPreference: 'high-performance' });
renderer.setPixelRatio(1);
renderer.setSize(W, H, false);
renderer.outputColorSpace = THREE.SRGBColorSpace;
renderer.toneMapping = THREE.ACESFilmicToneMapping;
renderer.toneMappingExposure = 1.05;
renderer.shadowMap.enabled = FULL;
renderer.shadowMap.type = THREE.PCFShadowMap;

const scene = new THREE.Scene();
scene.background = new THREE.Color(0x0b1120);
scene.fog = new THREE.Fog(0x0b1120, 12, 26);

const camera = new THREE.PerspectiveCamera(42, W / H, 0.1, 60);
// Shift the picture right so the left third stays free for the kicker and the lower third.
camera.setViewOffset(W, H, -330, 0, W, H);

/** Concrete texture drawn on a 2D canvas with the seeded PRNG (deterministic). */
function concreteTexture() {
  const random = mulberry32(0xc0c0);
  const c = document.createElement('canvas');
  c.width = 512;
  c.height = 1024;
  const g = c.getContext('2d');
  g.fillStyle = '#7b8494';
  g.fillRect(0, 0, c.width, c.height);
  for (let i = 0; i < 9000; i += 1) {
    const shade = Math.floor(95 + random() * 60);
    g.fillStyle = `rgba(${shade}, ${shade + 4}, ${shade + 12}, ${0.08 + random() * 0.18})`;
    g.fillRect(random() * c.width, random() * c.height, 1 + random() * 3, 1 + random() * 3);
  }
  // Formwork joints every 1.2 m (the wall texture repeats over 9 m).
  g.fillStyle = 'rgba(30, 35, 45, 0.35)';
  for (let y = 0; y < c.height; y += 136) {
    g.fillRect(0, y, c.width, 3);
  }
  const texture = new THREE.CanvasTexture(c);
  texture.colorSpace = THREE.SRGBColorSpace;
  texture.wrapS = THREE.RepeatWrapping;
  texture.wrapT = THREE.RepeatWrapping;

  return texture;
}

const concrete = concreteTexture();
const materials = {
  wall: new THREE.MeshStandardMaterial({ map: concrete, roughness: 0.95, metalness: 0, side: THREE.FrontSide }),
  rail: new THREE.MeshStandardMaterial({ color: 0xa7b0bd, roughness: 0.32, metalness: 0.55 }),
  bracket: new THREE.MeshStandardMaterial({ color: 0x3f4a5a, roughness: 0.6, metalness: 0.4 }),
  frame: new THREE.MeshStandardMaterial({ color: 0x1d4ed8, roughness: 0.55, metalness: 0.3 }),
  cab: new THREE.MeshStandardMaterial({ color: 0xe2e8f0, roughness: 0.45, metalness: 0.15 }),
  door: new THREE.MeshStandardMaterial({ color: 0xb8c2cf, roughness: 0.3, metalness: 0.5 }),
  seam: new THREE.MeshStandardMaterial({ color: 0x1e293b, roughness: 0.8 }),
  cable: new THREE.MeshStandardMaterial({ color: 0x2b3442, roughness: 0.35, metalness: 0.7 }),
  weight: new THREE.MeshStandardMaterial({ color: 0x4b5563, roughness: 0.7, metalness: 0.35 }),
  wedge: new THREE.MeshStandardMaterial({ color: 0xf59e0b, roughness: 0.4, metalness: 0.4, emissive: 0xff5a00, emissiveIntensity: 0 }),
  sheave: new THREE.MeshStandardMaterial({ color: 0x64748b, roughness: 0.4, metalness: 0.6 }),
};

function box(w, h, d, material, x, y, z, parent = scene) {
  const mesh = new THREE.Mesh(new THREE.BoxGeometry(w, h, d), material);
  mesh.position.set(x, y, z);
  mesh.castShadow = FULL;
  mesh.receiveShadow = FULL;
  parent.add(mesh);

  return mesh;
}

// Shaft: walls are single-sided and face inward, so the camera sees through them from outside.
const SHAFT = { x: 1.45, back: -1.3, bottom: -2.0, top: 8.0 };
{
  const height = SHAFT.top - SHAFT.bottom;
  const wallY = (SHAFT.top + SHAFT.bottom) / 2;
  const back = new THREE.Mesh(new THREE.PlaneGeometry(SHAFT.x * 2, height), materials.wall);
  back.position.set(0, wallY, SHAFT.back);
  back.receiveShadow = FULL;
  scene.add(back);
  for (const side of [-1, 1]) {
    const wall = new THREE.Mesh(new THREE.PlaneGeometry(2.6, height), materials.wall);
    wall.rotation.y = -side * Math.PI / 2;
    wall.position.set(side * SHAFT.x, wallY, 0);
    wall.receiveShadow = FULL;
    scene.add(wall);
  }
  const pit = new THREE.Mesh(new THREE.PlaneGeometry(SHAFT.x * 2, 2.6), materials.wall);
  pit.rotation.x = -Math.PI / 2;
  pit.position.set(0, SHAFT.bottom, 0);
  pit.receiveShadow = FULL;
  scene.add(pit);
}

// Car guide rails (T profile: the blade points at the car, thin in z, and the safety-brake wedges grip its two
// faces; the flange is bolted to brackets on the side wall).
const RAIL_X = 1.08;
const RAIL_Z = 0.15;
const BLADE_HALF = 0.008;
for (const side of [-1, 1]) {
  const height = SHAFT.top - SHAFT.bottom;
  const midY = (SHAFT.top + SHAFT.bottom) / 2;
  box(0.1, height, BLADE_HALF * 2, materials.rail, side * RAIL_X, midY, RAIL_Z, scene);
  box(0.02, height, 0.12, materials.rail, side * (RAIL_X + 0.06), midY, RAIL_Z, scene);
  const bracketW = SHAFT.x - (RAIL_X + 0.07);
  for (let y = -1.4; y < SHAFT.top; y += 1.8) {
    box(bracketW, 0.08, 0.16, materials.bracket, side * (RAIL_X + 0.07 + bracketW / 2), y, RAIL_Z, scene);
  }
}

// Counterweight on its own rails, behind and above the car.
const CW = { x: -0.15, z: -0.98, y: 3.55, w: 1.0, h: 1.3 };
for (const side of [-1, 1]) {
  box(0.06, SHAFT.top - SHAFT.bottom, 0.05, materials.rail, CW.x + side * (CW.w / 2 + 0.07), (SHAFT.top + SHAFT.bottom) / 2, CW.z, scene);
}
const counterweight = new THREE.Group();
counterweight.position.set(CW.x, CW.y, CW.z);
scene.add(counterweight);
box(CW.w, 0.08, 0.22, materials.frame, 0, CW.h / 2, 0, counterweight);
box(CW.w, 0.08, 0.22, materials.frame, 0, -CW.h / 2, 0, counterweight);
for (const side of [-1, 1]) {
  box(0.07, CW.h, 0.22, materials.frame, side * (CW.w / 2 - 0.035), 0, 0, counterweight);
}
for (let i = 0; i < 7; i += 1) {
  box(CW.w - 0.16, 0.15, 0.18, materials.weight, 0, -CW.h / 2 + 0.13 + i * 0.165, 0, counterweight);
}

// Machine sheave at the top: the car ropes leave its front tangent, the counterweight ropes its back tangent.
const SHEAVE = { y: 6.6, z: (RAIL_Z + CW.z) / 2 };
const SHEAVE_R = (RAIL_Z - CW.z) / 2;
{
  const sheave = new THREE.Mesh(new THREE.CylinderGeometry(SHEAVE_R, SHEAVE_R, 0.5, 40), materials.sheave);
  sheave.rotation.z = Math.PI / 2;
  sheave.position.set(CW.x / 2, SHEAVE.y, SHEAVE.z);
  sheave.castShadow = FULL;
  scene.add(sheave);
}

// Car: cab, door, frame (stiles, crosshead, safety plank), and the safety gear on both sides.
const car = new THREE.Group();
scene.add(car);
const CAB = { w: 1.6, h: 2.25, d: 1.5, z: RAIL_Z };
box(CAB.w, CAB.h, CAB.d, materials.cab, 0, 0.2 + CAB.h / 2, CAB.z, car);
box(1.0, 2.0, 0.03, materials.door, 0, 0.2 + 1.02, CAB.z + CAB.d / 2 + 0.016, car);
box(0.012, 2.0, 0.035, materials.seam, 0, 0.2 + 1.02, CAB.z + CAB.d / 2 + 0.02, car);
const CROSSHEAD_Y = 0.2 + CAB.h + 0.16;
box(2.0, 0.16, 0.22, materials.frame, 0, CROSSHEAD_Y, RAIL_Z, car);
box(2.0, 0.16, 0.22, materials.frame, 0, 0.1, RAIL_Z, car);
for (const side of [-1, 1]) {
  box(0.1, CROSSHEAD_Y - 0.1, 0.18, materials.frame, side * 0.93, (CROSSHEAD_Y + 0.1) / 2, RAIL_Z, car);
}
/** Wedge meshes (one pair per rail, one on each face of the blade) with their open position; clamp() slides them
 * up and onto the blade. Gap when open: 30 mm; clamped they touch the blade. */
const WEDGE_HALF_Z = 0.025;
const WEDGE_GAP = 0.03;
const wedges = [];
for (const side of [-1, 1]) {
  // Safety-gear housing on the frame, just inside the blade tip.
  box(0.12, 0.3, 0.26, materials.bracket, side * (RAIL_X - 0.11), 0.12, RAIL_Z, car);
  for (const face of [-1, 1]) {
    const wedge = new THREE.Mesh(new THREE.BoxGeometry(0.07, 0.22, WEDGE_HALF_Z * 2), materials.wedge);
    wedge.castShadow = FULL;
    const open = new THREE.Vector3(side * (RAIL_X - 0.02), 0.05, RAIL_Z + face * (BLADE_HALF + WEDGE_GAP + WEDGE_HALF_Z));
    wedge.position.copy(open);
    wedge.rotation.x = face * 0.12;
    car.add(wedge);
    wedges.push({ mesh: wedge, open, face, side });
  }
}

// Hoist ropes: four per side of the sheave. The car ropes are rebuilt on every seek (they break at SNAP_AT).
const ROPE_X = [-0.18, -0.06, 0.06, 0.18];
const ROPE_R = 0.016;
const BREAK_Y = 3.9;
for (const x of ROPE_X) {
  const top = SHEAVE.y;
  const bottom = CW.y + CW.h / 2;
  const rope = new THREE.Mesh(new THREE.CylinderGeometry(ROPE_R, ROPE_R, top - bottom, 8), materials.cable);
  rope.position.set(CW.x / 2 + x, (top + bottom) / 2, CW.z);
  rope.castShadow = FULL;
  scene.add(rope);
}
const carRopes = ROPE_X.map(() => ({ lower: null, upper: null }));

function ropeMesh(points) {
  const curve = new THREE.CatmullRomCurve3(points);
  const mesh = new THREE.Mesh(new THREE.TubeGeometry(curve, 24, ROPE_R, 6, false), materials.cable);
  mesh.castShadow = FULL;
  mesh.userData.curve = curve;
  scene.add(mesh);

  return mesh;
}

function replace(slot, key, points) {
  if (slot[key]) {
    scene.remove(slot[key]);
    slot[key].geometry.dispose();
  }
  slot[key] = ropeMesh(points);
}

/** Car ropes at time t: whole before the snap; after it the cut ends recoil up and fall slack onto the car. */
function updateRopes(t, y) {
  const tau = Math.max(0, t - SNAP_AT);
  const hitchY = CROSSHEAD_Y + y;
  const sheaveFront = SHEAVE.z + SHEAVE_R;
  ROPE_X.forEach((x0, index) => {
    const x = CW.x / 2 + x0;
    const slot = carRopes[index];
    if (tau === 0) {
      replace(slot, 'lower', [new THREE.Vector3(x0, hitchY, RAIL_Z), new THREE.Vector3((x + x0) / 2, (hitchY + SHEAVE.y) / 2, RAIL_Z), new THREE.Vector3(x, SHEAVE.y, sheaveFront)]);
      if (slot.upper) {
        scene.remove(slot.upper);
        slot.upper.geometry.dispose();
        slot.upper = null;
      }

      return;
    }
    const spread = (index - 1.5) * 0.22;
    const fall = easeInOut(tau / 0.9);
    // Lower part: still hitched to the crosshead; its cut end drops and swings outward, draping over the car.
    const freeY = Math.max(hitchY + 0.15, BREAK_Y - 4.9 * tau * tau);
    const freeEnd = new THREE.Vector3(x0 + spread * 2.2 * fall, freeY, RAIL_Z + 0.55 * fall);
    const middle = new THREE.Vector3(x0 + spread * 1.1 * fall, (hitchY + freeY) / 2 + 0.15 * fall, RAIL_Z + 0.35 * fall);
    replace(slot, 'lower', [new THREE.Vector3(x0, hitchY, RAIL_Z), middle, freeEnd]);
    // Upper part: hangs from the sheave; its cut end recoils up with a decaying whip.
    const recoil = easeOut(tau / 0.55);
    const whip = 0.12 * Math.exp(-tau * 5) * Math.sin(tau * 26 + index);
    const cutY = BREAK_Y + (SHEAVE.y - 0.45 - BREAK_Y) * recoil;
    replace(slot, 'upper', [
      new THREE.Vector3(x + whip, cutY, sheaveFront - 0.05 * recoil),
      new THREE.Vector3(x + whip * 0.4, (cutY + SHEAVE.y) / 2, sheaveFront),
      new THREE.Vector3(x, SHEAVE.y, sheaveFront),
    ]);
  });
}

// Sparks where the wedges bite: emission times, velocities and lifetimes from the seeded PRNG.
const SPARKS_PER_WEDGE = 36;
const sparkSeed = mulberry32(0x5ba4);
const sparks = [];
for (const wedge of wedges) {
  for (let i = 0; i < SPARKS_PER_WEDGE; i += 1) {
    sparks.push({
      wedge,
      emit: CLAMP_START + sparkSeed() * 0.22,
      life: 0.25 + sparkSeed() * 0.45,
      v: new THREE.Vector3(wedge.side * (0.3 + sparkSeed() * 1.4), -0.4 + sparkSeed() * 1.6, wedge.face * (0.2 + sparkSeed() * 1.0)),
    });
  }
}
const sparkPositions = new Float32Array(sparks.length * 3);
const sparkColors = new Float32Array(sparks.length * 3);
const sparkGeometry = new THREE.BufferGeometry();
sparkGeometry.setAttribute('position', new THREE.BufferAttribute(sparkPositions, 3));
sparkGeometry.setAttribute('color', new THREE.BufferAttribute(sparkColors, 3));
const sparkPoints = new THREE.Points(sparkGeometry, new THREE.PointsMaterial({
  size: 0.035, vertexColors: true, transparent: true, depthWrite: false, blending: THREE.AdditiveBlending,
}));
sparkPoints.frustumCulled = false;
scene.add(sparkPoints);

function updateSparks(t) {
  sparks.forEach((spark, i) => {
    const age = t - spark.emit;
    const alive = age >= 0 && age <= spark.life;
    if (!alive) {
      sparkPositions.set([0, -50, 0], i * 3);
      sparkColors.set([0, 0, 0], i * 3);

      return;
    }
    const base = spark.wedge.open;
    const y0 = carY(spark.emit) + base.y + 0.06;
    sparkPositions.set([
      base.x + spark.v.x * age,
      y0 + spark.v.y * age - 4.9 * age * age,
      base.z + spark.v.z * age,
    ], i * 3);
    const heat = 1 - age / spark.life;
    sparkColors.set([1.0 * heat, 0.62 * heat * heat, 0.18 * heat * heat * heat], i * 3);
  });
  sparkGeometry.attributes.position.needsUpdate = true;
  sparkGeometry.attributes.color.needsUpdate = true;
}

// Lights: sky/ground fill, one key light (the only shadow caster in `full`), a warm light from the shaft top.
scene.add(new THREE.HemisphereLight(0xdbeafe, 0x1e293b, 1.1));
const key = new THREE.DirectionalLight(0xffffff, 2.4);
key.position.set(5, 10, 7);
key.target.position.set(0, 2, 0);
scene.add(key, key.target);
if (FULL) {
  key.castShadow = true;
  key.shadow.mapSize.set(2048, 2048);
  Object.assign(key.shadow.camera, { left: -4, right: 4, top: 6, bottom: -4, near: 1, far: 30 });
  key.shadow.bias = -0.0005;
  key.shadow.normalBias = 0.02;
}
const warm = new THREE.PointLight(0xffd7a0, 18, 12, 2);
warm.position.set(0, 7.2, 1.0);
scene.add(warm);

Math.random = nativeRandom;

// ---------------------------------------------------------------------------------------------------------------
// Camera and labels.

const target = new THREE.Vector3(0, 1.35, 0);
function placeCamera(t) {
  const yaw = THREE.MathUtils.degToRad(-30 + 34 * easeInOut(t / 10));
  const radius = 8.6 - 0.6 * easeInOut(t / 10);
  const tau = t - (SNAP_AT + FALL_S);
  const shake = tau > 0 ? 0.035 * Math.exp(-tau * 6) * Math.sin(tau * 47) : 0;
  camera.position.set(Math.sin(yaw) * radius, target.y + 1.1 + shake, Math.cos(yaw) * radius);
  camera.lookAt(target.x, target.y + shake * 0.5, target.z);
  camera.updateMatrixWorld();
}

const anchors = ['car', 'cable', 'counterweight', 'rail', 'brake'].map((id) => ({ id, element: document.getElementById('anchor-' + id) }));
const projected = new THREE.Vector3();
function anchorPoint(id, t, y) {
  switch (id) {
    case 'car': return new THREE.Vector3(CAB.w / 2, y + 1.85, CAB.z + CAB.d / 2);
    case 'cable': return carRopes[3].lower.userData.curve.getPoint(0.62);
    case 'counterweight': return new THREE.Vector3(CW.x - CW.w / 2, CW.y + 0.2, CW.z);
    case 'rail': return new THREE.Vector3(-RAIL_X, 2.6, RAIL_Z);
    default: return new THREE.Vector3(RAIL_X - 0.02, y + 0.08, RAIL_Z + BLADE_HALF + WEDGE_GAP + WEDGE_HALF_Z * 2);
  }
}
function placeLabels(t, y) {
  for (const anchor of anchors) {
    if (!anchor.element) {
      continue;
    }
    projected.copy(anchorPoint(anchor.id, t, y)).project(camera);
    const x = ((projected.x + 1) / 2) * W;
    const sy = ((1 - projected.y) / 2) * H;
    anchor.element.style.transform = `translate(${x.toFixed(2)}px, ${sy.toFixed(2)}px)`;
  }
}

// ---------------------------------------------------------------------------------------------------------------
// Draw at t.

const gl = renderer.getContext();
const pixel = new Uint8Array(4);
let drawnAt = null;

function renderAt(t) {
  const time = Math.max(0, Number(t) || 0);
  if (drawnAt === time) {
    return;
  }
  const y = carY(time);
  car.position.y = y;
  const c = clamp(time);
  for (const wedge of wedges) {
    wedge.mesh.position.set(
      wedge.open.x,
      wedge.open.y + 0.07 * c,
      wedge.open.z - wedge.face * WEDGE_GAP * c,
    );
  }
  materials.wedge.emissiveIntensity = c * Math.max(0.25, Math.exp(-(time - CLAMP_START) * 1.2)) * 1.6;
  updateRopes(time, y);
  updateSparks(time);
  placeCamera(time);
  renderer.render(scene, camera);
  // One pixel read back: the frame is finished on the (software) GPU before HyperFrames captures the page.
  gl.readPixels(0, 0, 1, 1, gl.RGBA, gl.UNSIGNED_BYTE, pixel);
  placeLabels(time, y);
  drawnAt = time;
}

async function build() {
  const info = gl.getExtension('WEBGL_debug_renderer_info');
  console.log('[spike] webgl ' + JSON.stringify({
    variant: FULL ? 'full' : 'lite',
    version: gl.getParameter(gl.VERSION),
    vendor: info ? gl.getParameter(info.UNMASKED_VENDOR_WEBGL) : null,
    renderer: info ? gl.getParameter(info.UNMASKED_RENDERER_WEBGL) : null,
    antialias: gl.getContextAttributes().antialias,
    samples: gl.getParameter(gl.SAMPLES),
  }));
  updateRopes(0, 0);
  updateSparks(0);
  placeCamera(0);
  await renderer.compileAsync(scene, camera);
  // The sparks and the broken ropes exist only later: compile their programs now, not inside a seek.
  updateRopes(SNAP_AT + 0.5, carY(SNAP_AT + 0.5));
  updateSparks(CLAMP_START + 0.1);
  await renderer.compileAsync(scene, camera);
  renderAt(SNAP_AT + 0.5);
  drawnAt = null;
  renderAt(state.pendingTime);
  state.renderAt = renderAt;
}

build().then(() => state.resolve(), (error) => {
  console.error('[spike] elevator_3d setup failed: ' + (error && error.stack ? error.stack : error));
  state.reject(error);
});
