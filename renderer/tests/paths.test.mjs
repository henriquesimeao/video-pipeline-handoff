import assert from 'node:assert/strict';
import { mkdir, stat, symlink, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { after, before, describe, it } from 'node:test';
import { MediaPaths, SERVICE_DIR, STAGING_DIR, assertNoSymlinks, isInside, normaliseRelative } from '../lib/paths.mjs';
import { makeMediaRoot } from './support/helpers.mjs';

describe('normaliseRelative', () => {
  for (const [value, code] of [
    ['../etc/passwd', 'path_escape'],
    ['renders/../../etc', 'path_escape'],
    ['a/..', 'path_escape'],
    ['/etc/passwd', 'path_escape'],
    ['C:/Windows', 'path_escape'],
    ['a\\..\\b', 'invalid_path'],
    ['a\0b', 'invalid_path'],
    ['', 'invalid_path'],
    ['   ', 'invalid_path'],
    ['.', 'invalid_path'],
    ['./', 'invalid_path'],
    [42, 'invalid_path'],
    [null, 'invalid_path'],
    ['x'.repeat(1025), 'invalid_path'],
    ['-rf', 'invalid_path'],
    ['renders/--output=x.mp4', 'invalid_path'],
    ['renders/.service', 'path_escape'],
    ['renders/.service/r1/status.json', 'path_escape'],
    ['./renders/.staging/x', 'path_escape'],
    ['renders//.staging', 'path_escape'],
  ]) {
    it(`refuses ${JSON.stringify(value)?.slice(0, 40)}`, () => {
      assert.throws(() => normaliseRelative(value, 'field'), (error) => error.status === 422 && error.code === code);
    });
  }

  it('normalises harmless forms', () => {
    assert.equal(normaliseRelative('renders//a/./b/', 'f'), 'renders/a/b');
    assert.equal(normaliseRelative('./renders/x.mp4', 'f'), 'renders/x.mp4');
    assert.equal(normaliseRelative('renders/a-b/x-1.mp4', 'f'), 'renders/a-b/x-1.mp4');
    assert.equal(normaliseRelative('renders/.services/x', 'f'), 'renders/.services/x');
  });
});

describe('isInside', () => {
  it('compares whole segments', () => {
    assert.equal(isInside('/media', '/media'), true);
    assert.equal(isInside('/media', '/media/a'), true);
    assert.equal(isInside('/media', '/media-other/a'), false);
    assert.equal(isInside('/media', '/'), false);
  });
});

describe('MediaPaths', () => {
  let media;
  let paths;
  let outside;

  before(async () => {
    media = await makeMediaRoot();
    paths = await MediaPaths.create(media.mediaRoot);
    outside = path.join(media.base, 'outside');
    await mkdir(outside, { recursive: true });
    await writeFile(path.join(outside, 'secret.html'), 'secret');
    await symlink(outside, path.join(media.mediaRoot, 'link-out'));
    await symlink(path.join(media.mediaRoot, 'compositions'), path.join(media.mediaRoot, 'link-in'));
  });

  after(() => media.cleanup());

  it('resolves existing folders and files inside the root', async () => {
    assert.equal(await paths.existing('compositions/smoke', 'd', 'directory'), path.join(paths.root, 'compositions', 'smoke'));
    assert.equal(await paths.existing('compositions/smoke/index.html', 'f', 'file'), path.join(paths.root, 'compositions', 'smoke', 'index.html'));
  });

  it('follows symlinks that stay inside the root', async () => {
    assert.equal(await paths.existing('link-in/smoke', 'd', 'directory'), path.join(paths.root, 'compositions', 'smoke'));
  });

  it('refuses existing paths through a symlink to outside', async () => {
    await assert.rejects(paths.existing('link-out', 'd', 'directory'), { code: 'path_escape' });
    await assert.rejects(paths.existing('link-out/secret.html', 'f', 'file'), { code: 'path_escape' });
  });

  it('reports missing paths and wrong types', async () => {
    await assert.rejects(paths.existing('nope', 'd', 'directory'), { code: 'not_found' });
    await assert.rejects(paths.existing('compositions/smoke/index.html', 'd', 'directory'), { code: 'not_found' });
  });

  it('creates parents of writable paths inside the root', async () => {
    const target = await paths.writable('renders/r1/out/video.mp4', 'output');
    assert.equal(target, path.join(paths.root, 'renders', 'r1', 'out', 'video.mp4'));
    assert.equal(paths.relative(target), 'renders/r1/out/video.mp4');
  });

  it('refuses writable paths through a symlink to outside', async () => {
    await assert.rejects(paths.writable('link-out/new/video.mp4', 'output'), { code: 'path_escape' });
    await assert.rejects(paths.writable('link-out/frames', 'output_dir', { directory: true }), { code: 'path_escape' });
  });

  it('refuses a writable target that is itself a symlink', async () => {
    await mkdir(path.join(media.mediaRoot, 'renders'), { recursive: true });
    await symlink(path.join(outside, 'secret.html'), path.join(media.mediaRoot, 'renders', 'evil.mp4'));
    await assert.rejects(paths.writable('renders/evil.mp4', 'output'), { code: 'path_escape' });
  });

  it('creates the reserved folders and refuses paths that resolve into them', async () => {
    assert.ok((await stat(paths.reservedPath(SERVICE_DIR))).isDirectory());
    assert.ok((await stat(paths.reservedPath(STAGING_DIR))).isDirectory());
    await symlink(path.join(media.mediaRoot, 'renders'), path.join(media.mediaRoot, 'renders-link'));
    await assert.rejects(paths.writable('renders-link/.service/x/video.mp4', 'output'), { code: 'path_escape' });
    await assert.rejects(paths.existing('renders-link/.staging', 'd', 'directory'), { code: 'path_escape' });
  });
});

describe('assertNoSymlinks', () => {
  let media;

  before(async () => {
    media = await makeMediaRoot();
  });

  after(() => media.cleanup());

  it('accepts a folder of plain files and folders', async () => {
    const dir = path.join(media.mediaRoot, 'compositions', 'smoke');
    await mkdir(path.join(dir, 'assets', 'img'), { recursive: true });
    await writeFile(path.join(dir, 'assets', 'img', 'a.png'), 'x');
    await assertNoSymlinks(dir, 'composition_dir');
  });

  it('finds a symlink at any depth, even one pointing inside the folder', async () => {
    const dir = path.join(media.mediaRoot, 'compositions', 'deep');
    await mkdir(path.join(dir, 'a', 'b'), { recursive: true });
    await writeFile(path.join(dir, 'index.html'), 'x');
    await symlink(path.join(dir, 'index.html'), path.join(dir, 'a', 'b', 'copy.html'));
    await assert.rejects(assertNoSymlinks(dir, 'composition_dir'), (error) => error.code === 'path_escape' && /found a\/b\/copy\.html/.test(error.message));
  });
});
