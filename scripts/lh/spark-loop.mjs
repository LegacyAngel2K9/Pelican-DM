// Replaces a crontab line for PM2: runs `php spark <command>` every N seconds
// with the embedded PHP of FrankenPHP. Usage: node scripts/lh/spark-loop.mjs <command> [intervalSeconds]
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const frankenphp = join(root, '.lh', 'bin', 'frankenphp');
const [command, intervalArg] = process.argv.slice(2);
const intervalMs = Math.max(5, Number(intervalArg || 60)) * 1000;
if (!command) {
  console.error('usage: spark-loop.mjs <spark command> [intervalSeconds]');
  process.exit(2);
}
if (!existsSync(frankenphp)) {
  console.error('[spark-loop] FrankenPHP missing: run `npm run build` first');
  process.exit(1);
}

let running = null;
let stopping = false;

function tick() {
  if (running) {
    console.warn(`[spark-loop] ${command} still running, skipping this tick`);
    return;
  }
  const started = Date.now();
  running = spawn(frankenphp, ['php-cli', 'spark', ...command.split(' ')], {
    cwd: root,
    env: { CI_ENVIRONMENT: 'production', ...process.env },
    stdio: 'inherit',
  });
  running.on('exit', (code) => {
    running = null;
    if (code !== 0) console.error(`[spark-loop] ${command} exited ${code} after ${Date.now() - started} ms`);
    if (stopping) process.exit(0);
  });
}

// Align to the start of each interval, like cron does for one minute.
const timer = setTimeout(function first() {
  tick();
  setInterval(tick, intervalMs);
}, intervalMs - (Date.now() % intervalMs));

for (const sig of ['SIGINT', 'SIGTERM']) {
  process.on(sig, () => {
    stopping = true;
    clearTimeout(timer);
    if (!running) process.exit(0);
  });
}
