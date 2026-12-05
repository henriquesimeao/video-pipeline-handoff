import assert from 'node:assert/strict';
import { readdir, readFile, symlink } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { compositionDurationSeconds, injectVariables, installVendor, stageWithVariables, variablesScript } from '../lib/composition.mjs';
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

  it('skips a <head> or <html> inside a comment', () => {
    const html = '<!doctype html>\n<!-- old layout: <html><head><title>x</title></head> -->\n<html lang="en">\n<head><meta charset="utf-8">';
    const result = injectVariables(html, { a: 1 });
    assert.ok(result.includes('<!-- old layout: <html><head><title>x</title></head> -->'), 'the comment is unchanged');
    assert.ok(result.endsWith('<head><script>window.__hfVariables = Object.assign({}, window.__hfVariables, {"a":1});</script><meta charset="utf-8">'));

    const onlyHtml = injectVariables('<!-- <head> --><html lang="en"><body></body></html>', { a: 1 });
    assert.match(onlyHtml, /^<!-- <head> --><html lang="en"><script>/);
    assert.match(injectVariables('<!-- <head> unterminated', { a: 1 }), /^<script>/);
  });

  it('places the script after the whole tag when a quoted attribute contains >', () => {
    const html = `<html data-composition-variables='[{"id":"t","default":"a > b"}]'><body>`;
    assert.equal(injectVariables(html, { a: 1 }), `${html.slice(0, -'<body>'.length)}<script>window.__hfVariables = Object.assign({}, window.__hfVariables, {"a":1});</script><body>`);
  });
});

describe('composition root duration', () => {
  for (const [html, expected] of [
    ['<div id="root" data-composition-id="smoke" data-width="1920" data-duration="3"></div>', 3],
    [`<div data-title='x > y' data-composition-id=smoke data-duration=120.5>`, 120.5],
    ['<DIV DATA-COMPOSITION-ID="a" DATA-DURATION="7">', 7],
    ['<!-- <div data-composition-id="old" data-duration="5"> --><div data-composition-id="a" data-duration="900">', 900],
    ['<script>const t = \'<div data-composition-id="x" data-duration="1">\';</script><div data-composition-id="a">', null],
    ['<div data-composition-id="a" data-duration="">', null],
    ['<div data-composition-id="a" data-duration="abc">', null],
    ['<div data-composition-id="a" data-duration="0">', null],
    ['<div data-composition-id="a" data-duration="Infinity">', null],
    ['<div data-composition-id="a" data-label="data-duration=3">', null],
    ['<div class="clip" data-duration="3"></div>', null],
  ]) {
    it(`reads ${JSON.stringify(expected)} from ${html.slice(0, 60)}`, () => {
      assert.equal(compositionDurationSeconds(html), expected);
    });
  }

  it('reads the smoke fixture', async () => {
    const html = await readFile(new URL('../fixtures/smoke/index.html', import.meta.url), 'utf8');
    assert.equal(compositionDurationSeconds(html), 3);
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
