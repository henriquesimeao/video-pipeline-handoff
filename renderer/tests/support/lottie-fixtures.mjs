import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { crc32 } from 'node:zlib';

/**
 * Test Lottie animations, generated (no binary or third-party file in the repository). Derived from the T21 hand-made
 * file (Bodymovin 5.7 shape layers), reduced to what makes the shown frame measurable:
 *
 * - a full-canvas rectangle whose grey level goes linearly from black (frame 0) to white (the last frame), so the
 *   luma at the centre of the animation tells which animation frame is on screen ({@link frameFromLuma});
 * - a small orange dot moving along the bottom edge, so whole frames differ too.
 */

const LINEAR_IN = { x: [1], y: [1] };
const LINEAR_OUT = { x: [0], y: [0] };

const staticValue = (k) => ({ a: 0, k });

function transform() {
  return { ty: 'tr', p: staticValue([0, 0]), a: staticValue([0, 0]), s: staticValue([100, 100]), r: staticValue(0), o: staticValue(100) };
}

function layer(index, name, position, shapes, ip, op) {
  return {
    ddd: 0, ind: index, ty: 4, nm: name, sr: 1, ao: 0, ip, op, st: 0, bm: 0,
    ks: { o: staticValue(100), r: staticValue(0), p: position, a: staticValue([0, 0, 0]), s: staticValue([100, 100, 100]) },
    shapes: [{ ty: 'gr', nm: name, it: [...shapes, transform()] }],
  };
}

/**
 * Lottie JSON object: `frames` frames (`ip` .. `op = ip + frames`) at `fps`, `size` × `size` px. With `ip` ≠ 0 the
 * keyframes are at absolute frames `ip` .. `ip + frames − 1`, so the shown frame still counts from the first
 * visible one (what `animation_frames = op − ip` means).
 *
 * @param {{frames?: number, fps?: number, size?: number, ip?: number}} [options]
 */
export function makeLottieAnimation({ frames = 60, fps = 30, size = 800, ip = 0 } = {}) {
  const first = ip;
  const last = ip + frames - 1;
  const op = ip + frames;
  const ramp = layer(2, 'grey ramp', staticValue([size / 2, size / 2, 0]), [
    { ty: 'rc', d: 1, p: staticValue([0, 0]), s: staticValue([size, size]), r: staticValue(0) },
    {
      ty: 'fl', r: 1, o: staticValue(100),
      c: { a: 1, k: [{ t: first, s: [0, 0, 0, 1], i: LINEAR_IN, o: LINEAR_OUT }, { t: last, s: [1, 1, 1, 1] }] },
    },
  ], ip, op);
  const dot = layer(1, 'dot', {
    a: 1,
    k: [{ t: first, s: [size * 0.1, size * 0.9, 0], i: LINEAR_IN, o: LINEAR_OUT }, { t: last, s: [size * 0.9, size * 0.9, 0] }],
  }, [
    { ty: 'el', d: 1, p: staticValue([0, 0]), s: staticValue([size * 0.08, size * 0.08]) },
    { ty: 'fl', r: 1, o: staticValue(100), c: staticValue([0.96, 0.62, 0.04, 1]) },
  ], ip, op);

  return { v: '5.7.0', fr: fps, ip, op, w: size, h: size, nm: 't22b grey ramp', ddd: 0, assets: [], layers: [dot, ramp] };
}

/** Animation frame shown, from the mean luma (BT.709 limited range) of the grey ramp. */
export function frameFromLuma(luma, frames = 60) {
  return ((luma - 16) / 219) * (frames - 1);
}

/**
 * A ZIP archive with the entries stored (no compression), as dotLottie files are read by any ZIP reader.
 *
 * @param {Array<[string, Buffer|string]>} entries
 */
export function storedZip(entries) {
  const local = [];
  const central = [];
  let offset = 0;
  for (const [name, content] of entries) {
    const data = Buffer.isBuffer(content) ? content : Buffer.from(content, 'utf8');
    const nameBytes = Buffer.from(name, 'utf8');
    const crc = crc32(data);
    const header = Buffer.alloc(30);
    header.writeUInt32LE(0x04034b50, 0);
    header.writeUInt16LE(20, 4);
    header.writeUInt16LE(0, 6);
    header.writeUInt16LE(0, 8);
    header.writeUInt32LE(0, 10);
    header.writeUInt32LE(crc, 14);
    header.writeUInt32LE(data.length, 18);
    header.writeUInt32LE(data.length, 22);
    header.writeUInt16LE(nameBytes.length, 26);
    header.writeUInt16LE(0, 28);
    local.push(header, nameBytes, data);

    const entry = Buffer.alloc(46);
    entry.writeUInt32LE(0x02014b50, 0);
    entry.writeUInt16LE(20, 4);
    entry.writeUInt16LE(20, 6);
    entry.writeUInt16LE(0, 8);
    entry.writeUInt16LE(0, 10);
    entry.writeUInt32LE(0, 12);
    entry.writeUInt32LE(crc, 16);
    entry.writeUInt32LE(data.length, 20);
    entry.writeUInt32LE(data.length, 24);
    entry.writeUInt16LE(nameBytes.length, 28);
    entry.writeUInt32LE(offset, 42);
    central.push(entry, nameBytes);
    offset += header.length + nameBytes.length + data.length;
  }
  const centralBytes = Buffer.concat(central);
  const end = Buffer.alloc(22);
  end.writeUInt32LE(0x06054b50, 0);
  end.writeUInt16LE(entries.length, 8);
  end.writeUInt16LE(entries.length, 10);
  end.writeUInt32LE(centralBytes.length, 12);
  end.writeUInt32LE(offset, 16);

  return Buffer.concat([...local, centralBytes, end]);
}

/** A dotLottie (v1 layout: `manifest.json` + `animations/<id>.json`, what T22a reads) holding one animation. */
export function makeDotLottie(animation, id = 'ramp') {
  const manifest = { version: '1', generator: 't22b tests', author: 'video-pipeline', animations: [{ id }] };

  return storedZip([['manifest.json', JSON.stringify(manifest)], [`animations/${id}.json`, JSON.stringify(animation)]]);
}

/**
 * Writes `animation.json` and `animation.lottie` (same animation) into `dir`.
 *
 * @returns {Promise<{json: string, lottie: string, animation: object}>} absolute paths
 */
export async function writeLottieFixtures(dir, options = {}) {
  await mkdir(dir, { recursive: true });
  const animation = makeLottieAnimation(options);
  const json = path.join(dir, 'animation.json');
  const lottie = path.join(dir, 'animation.lottie');
  await writeFile(json, JSON.stringify(animation));
  await writeFile(lottie, makeDotLottie(animation));

  return { json, lottie, animation };
}
