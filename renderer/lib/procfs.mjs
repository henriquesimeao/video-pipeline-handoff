import { readdir, readFile } from 'node:fs/promises';

/**
 * Small readers of Linux `/proc`, used to find and kill processes that left the Remotion child's process group
 * (Remotion starts Chrome with `detached: true`, so Chrome leads its own group; T16d M1/M4). Every function
 * answers "nothing" where `/proc` does not exist (e.g. macOS), so callers never kill on a guess.
 */

const PROC = '/proc';

/** Pids of every process visible in `/proc` (empty without `/proc`). */
export async function listPids(procRoot = PROC) {
  const names = await readdir(procRoot).catch(() => []);

  return names.filter((name) => /^\d+$/.test(name)).map(Number);
}

/**
 * `/proc/<pid>/stat` fields we need, or null when the process is gone (or there is no `/proc`).
 * `state` is the one-letter state (`Z` = zombie), `pgrp` the process group id.
 *
 * @returns {Promise<{pid: number, state: string, ppid: number, pgrp: number}|null>}
 */
export async function readStat(pid, procRoot = PROC) {
  try {
    const stat = await readFile(`${procRoot}/${pid}/stat`, 'utf8');
    // The command name (field 2) is in parentheses and may contain spaces or ')': read after the last ')'.
    const rest = stat.slice(stat.lastIndexOf(')') + 2).split(' ');

    return { pid, state: rest[0], ppid: Number(rest[1]), pgrp: Number(rest[2]) };
  } catch {
    return null;
  }
}

/** Command line of a process (arguments joined with spaces), or null when it is gone. */
export async function readCmdline(pid, procRoot = PROC) {
  try {
    return (await readFile(`${procRoot}/${pid}/cmdline`)).toString('utf8').split('\0').filter(Boolean).join(' ');
  } catch {
    return null;
  }
}

/** Whether a process runs (a zombie counts as gone: it only waits to be reaped). */
export async function isRunning(pid, procRoot = PROC) {
  const stat = await readStat(pid, procRoot);

  return stat !== null && stat.state !== 'Z' && stat.state !== 'X';
}

/**
 * Children of `parentPid` that lead their own process group (spawned with `detached: true`), e.g. the Chrome that
 * Remotion's `openBrowser()` starts.
 *
 * @returns {Promise<number[]>}
 */
export async function detachedChildren(parentPid = process.pid, procRoot = PROC) {
  const found = [];
  for (const pid of await listPids(procRoot)) {
    const stat = await readStat(pid, procRoot);
    if (stat && stat.ppid === parentPid && stat.pgrp === pid && stat.state !== 'Z') {
      found.push(pid);
    }
  }

  return found;
}

function kill(target, signal) {
  try {
    process.kill(target, signal);
    return true;
  } catch {
    // ESRCH (already gone) or EPERM (not ours): nothing to do either way.
    return false;
  }
}

/**
 * Kills (SIGKILL) every process that still belongs to one job: the processes in `reportedPids` (and their process
 * groups) whose command line names `marker`, and, as a fallback, any other process whose command line names
 * `marker`. The marker is the job's work folder: the Remotion child runs with TMPDIR set to it, so Chrome's
 * `--user-data-dir` and every FFmpeg output of the job are below it. A pid whose command line does not name the
 * marker is never touched (the pid may have been reused). This process and `exclude` are never killed.
 *
 * Waits up to `waitMs` for the killed processes to be gone and returns their pids.
 *
 * @param {string} marker absolute path of the job's work folder
 * @param {{reportedPids?: Iterable<number>, exclude?: number[], waitMs?: number, procRoot?: string}} [options]
 * @returns {Promise<number[]>}
 */
export async function killJobProcesses(marker, { reportedPids = [], exclude = [], waitMs = 2000, procRoot = PROC } = {}) {
  if (typeof marker !== 'string' || marker.length < 2) {
    return [];
  }
  const spared = new Set([process.pid, process.ppid, 1, ...exclude]);
  const killed = new Set();
  // Below the folder only (`<work>/…`), so the work folder of job `a` never matches job `ab`'s processes.
  const below = marker.endsWith('/') ? marker : `${marker}/`;
  const mentions = async (pid) => (await readCmdline(pid, procRoot))?.includes(below) === true;

  const killOne = async (pid) => {
    if (!Number.isInteger(pid) || pid <= 1 || spared.has(pid) || killed.has(pid) || !(await mentions(pid))) {
      return;
    }
    const stat = await readStat(pid, procRoot);
    if (stat && stat.pgrp === pid && !spared.has(stat.pgrp)) {
      // A group leader (the detached Chrome): its whole group goes, renderer and GPU processes included.
      kill(-pid, 'SIGKILL');
    }
    kill(pid, 'SIGKILL');
    killed.add(pid);
  };

  for (const pid of reportedPids) {
    await killOne(Number(pid));
  }
  for (const pid of await listPids(procRoot)) {
    await killOne(pid);
  }

  const deadline = Date.now() + waitMs;
  for (;;) {
    const alive = [];
    for (const pid of killed) {
      if (await isRunning(pid, procRoot)) {
        alive.push(pid);
      }
    }
    if (alive.length === 0 || Date.now() >= deadline) {
      break;
    }
    await new Promise((resolve) => setTimeout(resolve, 50));
  }

  return [...killed];
}
