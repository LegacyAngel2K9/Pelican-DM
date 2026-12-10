// Run a long-running `php spark <command>` (e.g. a queue worker) under PM2 with the
// embedded PHP of FrankenPHP. Usage: node scripts/lh/spark.mjs <command> [args...]
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const frankenphp = join(root, '.lh', 'bin', 'frankenphp');
const args = process.argv.slice(2);
if (!args.length) {
  console.error('usage: spark.mjs <spark command> [args...]');
  process.exit(2);
}
if (!existsSync(frankenphp)) {
  console.error('[spark] FrankenPHP missing: run `npm run build` first');
  process.exit(1);
}
const child = spawn(frankenphp, ['php-cli', 'spark', ...args], {
  cwd: root,
  env: { CI_ENVIRONMENT: 'production', ...process.env },
  stdio: 'inherit',
});
for (const sig of ['SIGINT', 'SIGTERM', 'SIGHUP']) process.on(sig, () => child.kill(sig));
child.on('exit', (code, signal) => process.exit(signal ? 1 : (code ?? 1)));
