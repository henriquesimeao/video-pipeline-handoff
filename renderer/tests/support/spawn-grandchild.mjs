/**
 * Test helper: `node spawn-grandchild.mjs <pidFile> <wait|exit>`.
 * Starts a grandchild in the same process group that ignores SIGTERM and holds the output pipes, writes its pid
 * to <pidFile>, then either waits (dies on SIGTERM) or exits at once.
 */
import { spawn } from 'node:child_process';
import { writeFileSync } from 'node:fs';

const [pidFile, mode] = process.argv.slice(2);
const grandchild = spawn(process.execPath, ['-e', "process.on('SIGTERM', () => {}); setInterval(() => {}, 1000);"], {
  stdio: mode === 'exit' ? 'ignore' : 'inherit',
});
writeFileSync(pidFile, String(grandchild.pid));
console.log('grandchild started');

if (mode === 'exit') {
  process.exit(0);
} else {
  setInterval(() => {}, 1000);
}
