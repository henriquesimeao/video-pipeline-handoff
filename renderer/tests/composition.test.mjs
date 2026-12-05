import assert from 'node:assert/strict';
import { readdir, readFile, symlink } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { injectVariables, installVendor, stageWithVariables, variablesScript } from '../lib/composition.mjs';
import { makeMediaRoot } from './support/helpers.mjs';

describe('variables script', () => {
  it('cannot close the script element', () => {
    const script = variablesScript({ title: '</script><script>alert(1)</script>', line: '\u2028' });
    assert.equal(script.match(/<\/script>/g).length, 1);
    assert.ok(script.includes('\\u003c/script>'));
    assert.ok(script.includes('\\u2028'));
  });

  it('is injected first in <head>, else after <html>, else at the start', () => {
    assert.match(injectVariables('<html lang="en"><head><meta charset="utf-8"></head>', { a: 1 }), /^<html lang="en"><head><script>window\.__hfVariables/);
    assert.match(injectVariables('<html data-x="1"><body></body></html>', { a: 1 }), /^<html data-x="1"><script>/);
    assert.match(injectVariables('<header>not a head</header>', { a: 1 }), /^<script>/);
  });
});

describe('composition folder', () => {
  let media;
  let dir;

  before(async () => {
    media = await makeMediaRoot();
    dir = path.join(media.mediaRoot, 'compositions', 'smoke');
  });

  after(() => media.cleanup());

  it('installs the image GSAP as _vendor/gsap.min.js (overwriting)', async () => {
    await installVendor(dir, media.gsapFile);
    await installVendor(dir, media.gsapFile);
    assert.equal(await readFile(path.join(dir, '_vendor', 'gsap.min.js'), 'utf8'), '/* fake gsap */');
  });

  it('refuses a _vendor symlink', async () => {
    const other = path.join(media.mediaRoot, 'compositions', 'other');
    await installVendor(path.join(media.mediaRoot, 'compositions', 'smoke'), media.gsapFile);
    const { cp } = await import('node:fs/promises');
    await cp(path.join(media.mediaRoot, 'compositions', 'smoke', 'index.html'), path.join(other, 'index.html'), { recursive: true });
    await symlink(media.base, path.join(other, '_vendor'));
    await assert.rejects(installVendor(other, media.gsapFile), { code: 'path_escape' });
  });

  it('stages a copy with the variables injected and leaves the original untouched', async () => {
    const original = await readFile(path.join(dir, 'index.html'), 'utf8');
    const stagingRoot = path.join(media.mediaRoot, 'renders', '.staging');
    const staged = await stageWithVariables(dir, stagingRoot, { title: 'Thumbnail' });

    const html = await readFile(path.join(staged.dir, 'index.html'), 'utf8');
    assert.ok(html.includes('window.__hfVariables = Object.assign({}, window.__hfVariables, {"title":"Thumbnail"})'));
    assert.equal(await readFile(path.join(staged.dir, '_vendor', 'gsap.min.js'), 'utf8'), '/* fake gsap */');
    assert.equal(await readFile(path.join(dir, 'index.html'), 'utf8'), original);

    await staged.cleanup();
    assert.deepEqual(await readdir(stagingRoot), []);
  });
});
