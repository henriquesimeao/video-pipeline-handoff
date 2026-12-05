import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { mkdtemp, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { describe, it } from 'node:test';
import { parseRenderRequest, parseSnapshotRequest, renderArgs, snapshotArgs, snapshotFileName } from '../lib/args.mjs';
import { progressFromLine } from '../lib/hyperframes.mjs';
import { OutputTail, runProcess } from '../lib/process.mjs';

const base = { id: 'video-1', composition_dir: 'renders/video-1/composition', output: 'renders/video-1/video.mp4' };

describe('render requests', () => {
  it('applies defaults', () => {
    assert.deepEqual(parseRenderRequest(base, { workers: 2 }), {
      id: 'video-1',
      compositionDir: 'renders/video-1/composition',
      composition: 'index.html',
      output: 'renders/video-1/video.mp4',
      fps: 30,
      quality: null,
      workers: 2,
      videoBitrate: null,
      variables: null,
    });
  });

  it('builds an argument array with every value as its own argument', () => {
    const request = parseRenderRequest({ ...base, fps: 30, quality: 'delivery', workers: 1, video_bitrate: '8M', variables: { title: '$(rm -rf /); `x`' } }, { workers: 2 });
    assert.deepEqual(renderArgs(request, { compositionDir: '/media/c', output: '/media/o.mp4', variablesFile: '/media/v.json' }), [
      'render', '/media/c',
      '--composition', 'index.html',
      '--output', '/media/o.mp4',
      '--format', 'mp4',
      '--fps', '30',
      '--workers', '1',
      '--no-browser-gpu',
      '--quality', 'delivery',
      '--video-bitrate', '8M',
      '--variables-file', '/media/v.json',
    ]);
  });

  for (const [field, value] of [
    ['id', '../x'], ['id', '.hidden'], ['id', ''], ['id', 'a b'], ['id', 'x'.repeat(129)],
    ['fps', 0], ['fps', 241], ['fps', 29.97], ['fps', '30'],
    ['quality', 'ultra'], ['workers', 0], ['workers', 25],
    ['video_bitrate', '8M; ls'], ['video_bitrate', '-8M'], ['video_bitrate', 8],
    ['variables', []], ['variables', 'title'],
    ['output', 'renders/x.mov'], ['output', '../x.mp4'],
    ['composition', '../other/index.html'], ['composition', 'index.js'],
    ['unexpected', 1],
  ]) {
    it(`refuses ${field}=${JSON.stringify(value)?.slice(0, 30)}`, () => {
      assert.throws(() => parseRenderRequest({ ...base, [field]: value }, { workers: 2 }), (error) => error.status === 422);
    });
  }
});

describe('snapshot requests', () => {
  const snapshot = { composition_dir: 'thumbs/c', at: [0, 1.5, 2.25], output_dir: 'thumbs/out' };

  it('builds arguments that keep the output folder (--keep) and capture only the given times', () => {
    const request = parseSnapshotRequest(snapshot);
    assert.deepEqual(snapshotArgs(request, { compositionDir: '/m/c', outputDir: '/m/out' }), [
      'snapshot', '/m/c', '--at', '0,1.5,2.25', '--output', '/m/out', '--keep', '--no-end', '--no-browser-gpu',
    ]);
  });

  it('names stills like HyperFrames does', () => {
    assert.equal(snapshotFileName(0), 'at-0s.png');
    assert.equal(snapshotFileName(1.5), 'at-1.5s.png');
    assert.equal(snapshotFileName(12.25), 'at-12.25s.png');
    assert.equal(snapshotFileName(1.23456), 'at-1.235s.png');
  });

  for (const [field, value] of [
    ['at', []], ['at', [1, 1.0001]], ['at', [-1]], ['at', [Number.NaN]], ['at', ['1']], ['at', Array(51).fill(0).map((_, i) => i)],
    ['composition', 'other.html'], ['output_dir', '/abs'], ['variables', [1]],
  ]) {
    it(`refuses ${field}=${JSON.stringify(value)?.slice(0, 30)}`, () => {
      assert.throws(() => parseSnapshotRequest({ ...snapshot, [field]: value }), (error) => error.status === 422);
    });
  }
});

describe('progress', () => {
  it('reads @hf-progress lines and plain percentages', () => {
    assert.equal(progressFromLine('@hf-progress {"code":"capture","done":8,"total":90,"pct":29}'), 0.29);
    assert.equal(progressFromLine('  █████  42%  Capturing frame'), 0.42);
    assert.equal(progressFromLine('no progress here'), null);
    assert.equal(progressFromLine('@hf-progress {broken'), null);
  });
});

describe('runProcess', () => {
  it('passes arguments without a shell', async () => {
    const dir = await mkdtemp(path.join(tmpdir(), 'no-shell-'));
    const marker = path.join(dir, 'pwned');
    try {
      const hostile = `; touch ${marker} && echo $(id) \`id\` | cat > ${marker}`;
      const result = await runProcess([process.execPath], ['-e', 'process.stdout.write(process.argv[1])', hostile]);
      assert.equal(result.code, 0);
      assert.equal(result.stdout, hostile);
      assert.equal(existsSync(marker), false);
    } finally {
      await rm(dir, { recursive: true, force: true });
    }
  });

  it('keeps the last 50 lines of stdout and stderr', async () => {
    const result = await runProcess([process.execPath], ['-e', 'for (let i = 1; i <= 80; i++) { console.log("line " + i) } setTimeout(() => console.error("from stderr"), 100)']);
    assert.equal(result.tail.length, 50);
    // The two pipes are read independently, so only the content is fixed, not the interleaving.
    assert.ok(result.tail.includes('from stderr'));
    assert.ok(result.tail.includes('line 80'));
    assert.ok(!result.tail.includes('line 30'));
  });

  it('kills the process on timeout', async () => {
    const started = Date.now();
    const result = await runProcess([process.execPath], ['-e', 'setTimeout(() => {}, 60000)'], { timeoutMs: 200 });
    assert.equal(result.timedOut, true);
    assert.notEqual(result.code, 0);
    assert.ok(Date.now() - started < 5000);
  });

  it('kills the process when aborted', async () => {
    const controller = new AbortController();
    setTimeout(() => controller.abort(), 100);
    const result = await runProcess([process.execPath], ['-e', 'setTimeout(() => {}, 60000)'], { signal: controller.signal });
    assert.equal(result.aborted, true);
  });

  it('reports a missing executable', async () => {
    const result = await runProcess(['/nonexistent/tool'], []);
    assert.equal(result.code, null);
    assert.equal(result.error.code, 'ENOENT');
  });
});

describe('OutputTail', () => {
  it('splits carriage-return progress updates into lines', () => {
    const tail = new OutputTail(3);
    tail.push('a\r');
    tail.push('b\rc\n');
    tail.push('d');
    assert.deepEqual(tail.snapshot(), ['b', 'c', 'd']);
  });
});
