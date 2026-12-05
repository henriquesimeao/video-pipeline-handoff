import { spawn } from 'node:child_process';

export const TAIL_LINES = 50;
const MAX_LINE_LENGTH = 500;
const KILL_GRACE_MS = 10_000;

/**
 * Keeps the last `limit` lines of a process output (stdout and stderr together, in arrival order).
 * Carriage returns split lines too, so progress bars do not pile up in one line.
 */
export class OutputTail {
  constructor(limit = TAIL_LINES) {
    this.limit = limit;
    this.lines = [];
    this.partial = '';
  }

  /**
   * @param {string} chunk
   * @returns {string[]} complete lines found in this chunk
   */
  push(chunk) {
    const parts = (this.partial + chunk).split(/\r\n|\n|\r/);
    this.partial = parts.pop() ?? '';
    const complete = parts.map((line) => line.slice(0, MAX_LINE_LENGTH)).filter((line) => line.trim() !== '');
    for (const line of complete) {
      this.lines.push(line);
    }
    if (this.lines.length > this.limit) {
      this.lines.splice(0, this.lines.length - this.limit);
    }
    if (this.partial.length > MAX_LINE_LENGTH * 4) {
      this.partial = this.partial.slice(-MAX_LINE_LENGTH);
    }

    return complete;
  }

  /** @returns {string[]} */
  snapshot() {
    const lines = this.partial.trim() !== '' ? [...this.lines, this.partial.slice(0, MAX_LINE_LENGTH)] : [...this.lines];

    return lines.slice(-this.limit);
  }
}

function killTree(child, signal) {
  try {
    // Negative pid: the whole process group (hyperframes starts Chrome and FFmpeg children).
    process.kill(-child.pid, signal);
  } catch {
    try {
      child.kill(signal);
    } catch {
      // already gone
    }
  }
}

/**
 * Runs `command` with `args` as an argument array: never through a shell, so no value of a request can be
 * interpreted as shell syntax. The child gets its own process group; on timeout or abort the whole group
 * receives SIGTERM, then SIGKILL after a grace period.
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
    let killTimer = null;

    const child = spawn(executable, [...leading, ...args], {
      shell: false,
      detached: true,
      cwd,
      env: env ?? process.env,
      stdio: ['ignore', 'pipe', 'pipe'],
    });

    const stop = () => {
      killTree(child, 'SIGTERM');
      killTimer = setTimeout(() => killTree(child, 'SIGKILL'), KILL_GRACE_MS);
      killTimer.unref();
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
      for (const line of tail.push(text)) {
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
      if (timer) {
        clearTimeout(timer);
      }
      if (killTimer) {
        clearTimeout(killTimer);
      }
      signal?.removeEventListener('abort', onAbort);
      resolve({ timedOut, aborted, tail: tail.snapshot(), stdout, ...result });
    };

    child.on('error', (error) => finish({ code: null, signal: null, error }));
    child.on('close', (code, exitSignal) => finish({ code, signal: exitSignal }));
  });
}
