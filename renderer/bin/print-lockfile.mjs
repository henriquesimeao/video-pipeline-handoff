/**
 * Prints a package-lock.json for renderer/package.json (generated inside the renderer image, so the resolution
 * matches its Node and npm). Used to bump or add a pinned package:
 *
 *   docker compose run --rm --no-deps -T renderer node bin/print-lockfile.mjs > renderer/package-lock.json
 *
 * The current package-lock.json is the starting point, so npm keeps every resolution that still satisfies
 * package.json and resolves only what changed (adding a package does not move the transitive dependencies of the
 * others). `--fresh` ignores it and resolves everything again.
 *
 * Nothing is installed: `npm install --package-lock-only --ignore-scripts` runs in a temporary folder that is
 * removed afterwards. Progress and errors go to stderr; only the lockfile goes to stdout.
 */
import { spawnSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const work = mkdtempSync(path.join(tmpdir(), 'renderer-lock-'));
const fresh = process.argv.includes('--fresh');

try {
  copyFileSync(path.join(root, 'package.json'), path.join(work, 'package.json'));
  if (!fresh && existsSync(path.join(root, 'package-lock.json'))) {
    copyFileSync(path.join(root, 'package-lock.json'), path.join(work, 'package-lock.json'));
  }
  const result = spawnSync('npm', ['install', '--package-lock-only', '--ignore-scripts', '--no-audit', '--no-fund'], {
    cwd: work,
    // npm's own messages go to stderr: stdout carries only the lockfile.
    stdio: ['ignore', 2, 2],
    env: { ...process.env, npm_config_update_notifier: 'false' },
  });
  if (result.status !== 0) {
    process.stderr.write(`npm install --package-lock-only failed (exit ${result.status ?? result.signal})\n`);
    process.exitCode = 1;
  } else {
    process.stdout.write(readFileSync(path.join(work, 'package-lock.json'), 'utf8'));
  }
} finally {
  rmSync(work, { recursive: true, force: true });
}
