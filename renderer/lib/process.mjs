import { spawn } from 'node:child_process';

export const TAIL_LINES = 50;
const MAX_LINE_LENGTH = 500;
const KILL_GRACE_MS = 10_000;
/** After the leader exits, how long to wait for the output pipes to close before giving up on them. */
const PIPE_CLOSE_GRACE_MS = 5_000;
/** Never handed to a child process (HyperFrames, Chrome, FFmpeg have no use for it). */
export const HIDDEN_ENV = ['RENDERER_TOKEN'];

/**
 * Keeps the last `limit` lines of a process output (stdout and stderr together, in arrival order).
 * Each stream has its own partial-line buffer, so a line that arrives in pieces on one stream is never glued
 * to a piece of the other (FFmpeg writes `-progress` lines on stdout while logging on stderr).
 * Carriage returns split lines too, so progress bars do not pile up in one line.
 */
export class OutputTail {
  constructor(limit = TAIL_LINES) {
    this.limit = limit;
    this.lines = [];
    /** @type {Map<string, string>} incomplete last line of each stream */
    this.partials = new Map();
  }

  /**
   * @param {string} chunk
   * @param {string} [stream] name of the stream the chunk came from (`stdout`, `stderr`)
   * @returns {string[]} complete lines found in this chunk
   */
  push(chunk, stream = 'stdout') {
    const parts = ((this.partials.get(stream) ?? '') + chunk).split(/\r\n|\n|\r/);
    let partial = parts.pop() ?? '';
    const complete = parts.map((line) => line.slice(0, MAX_LINE_LENGTH)).filter((line) => line.trim() !== '');
    for (const line of complete) {
      this.lines.push(line);
    }
    if (this.lines.length > this.limit) {
      this.lines.splice(0, this.lines.length - this.limit);
    }
    if (partial.length > MAX_LINE_LENGTH * 4) {
      partial = partial.slice(-MAX_LINE_LENGTH);
    }
    this.partials.set(stream, partial);

    return complete;
  }

  /** @returns {string[]} */
  snapshot() {
    const partials = [...this.partials.values()].filter((partial) => partial.trim() !== '').map((partial) => partial.slice(0, MAX_LINE_LENGTH));

    return [...this.lines, ...partials].slice(-this.limit);
  }
}

/**
 * Signals the child's whole process group (negative pid: hyperframes starts Chrome and FFmpeg children).
 * ESRCH (group already gone) is ignored.
 */
export function killGroup(child, signal) {
  if (!child.pid) {
    return;
  }
  try {
    process.kill(-child.pid, signal);
  } catch (error) {
    if (error.code !== 'ESRCH') {
      try {
        child.kill(signal);
      } catch {
        // already gone
      }
    }
  }
}

/**
 * Environment for a child: the given one (default: this process's) without {@link HIDDEN_ENV}.
 */
export function childEnv(env = process.env) {
  const copy = { ...env };
  for (const name of HIDDEN_ENV) {
    delete copy[name];
  }

  return copy;
}

/**
 * Runs `command` with `args` as an argument array: never through a shell, so no value of a request can be
 * interpreted as shell syntax. The child gets its own process group and never sees RENDERER_TOKEN.
 *
 * - Timeout or abort: the group receives SIGTERM, then SIGKILL after a grace period.
 * - Whenever the leader exits (normally, on a signal, after a timeout), the whole group gets SIGKILL, so no
 *   grandchild (a Chrome that ignores SIGTERM, an FFmpeg) outlives the call.
 *
 * @param {string[]} command `[executable, ...leadingArgs]`
 * @param {string[]} args
 * @param {{timeoutMs?: number, signal?: AbortSignal, env?: NodeJS.ProcessEnv, cwd?: string, onLine?: (line: string) => void, stdoutLimit?: number}} options
 * @returns {Promise<{code: number|null, signal: string|null, timedOut: boolean, aborted: boolean, tail: string[], stdout: string, error?: Error}>}
 */
export function runProcess(command, args, options = {}) {
  const { timeoutMs, signal, env, cwd, onLine, stdoutLimit = 64 * 1024 } = options;
  const [executable, ...leading] = command;

  return new Promise((resolve) => {
    const tail = new OutputTail();
    let stdout = '';
    let timedOut = false;
    let aborted = false;
    let settled = false;
    let stopping = false;
    let killTimer = null;
    let pipeTimer = null;
    let exitInfo = null;

    const child = spawn(executable, [...leading, ...args], {
      shell: false,
      detached: true,
      cwd,
      env: childEnv(env ?? process.env),
      stdio: ['ignore', 'pipe', 'pipe'],
    });

    const stop = () => {
      if (stopping) {
        return;
      }
      stopping = true;
      killGroup(child, 'SIGTERM');
      killTimer = setTimeout(() => killGroup(child, 'SIGKILL'), KILL_GRACE_MS);
    };

    const timer = timeoutMs ? setTimeout(() => {
      timedOut = true;
      stop();
    }, timeoutMs) : null;

    const onAbort = () => {
      aborted = true;
      stop();
    };
    if (signal) {
      if (signal.aborted) {
        onAbort();
      } else {
        signal.addEventListener('abort', onAbort, { once: true });
      }
    }

    const collect = (isStdout) => (data) => {
      const text = data.toString('utf8');
      if (isStdout && stdout.length < stdoutLimit) {
        stdout += text.slice(0, stdoutLimit - stdout.length);
      }
      for (const line of tail.push(text, isStdout ? 'stdout' : 'stderr')) {
        onLine?.(line);
      }
    };
    child.stdout.on('data', collect(true));
    child.stderr.on('data', collect(false));

    const finish = (result) => {
      if (settled) {
        return;
      }
      settled = true;
      // Whatever happened, nothing of the group survives the call.
      killGroup(child, 'SIGKILL');
      for (const pending of [timer, killTimer, pipeTimer]) {
        if (pending) {
          clearTimeout(pending);
        }
      }
      signal?.removeEventListener('abort', onAbort);
      resolve({ timedOut, aborted, tail: tail.snapshot(), stdout, ...result });
    };

    child.on('error', (error) => finish({ code: null, signal: null, error }));
    child.on('exit', (code, exitSignal) => {
      exitInfo = { code, signal: exitSignal };
      // Grandchildren may still hold the pipes open: kill them so 'close' arrives.
      killGroup(child, 'SIGKILL');
      // A process that left the group (setsid) could keep a pipe open forever: do not wait for it.
      pipeTimer = setTimeout(() => {
        child.stdout.destroy();
        child.stderr.destroy();
        finish(exitInfo);
      }, PIPE_CLOSE_GRACE_MS);
    });
    child.on('close', (code, exitSignal) => finish(exitInfo ?? { code, signal: exitSignal }));
  });
}
