// Start step for Legacy Hosting Panel (PM2): run FrankenPHP in worker mode
// on 127.0.0.1:$PORT. nginx in front terminates TLS.
import { spawn } from 'node:child_process';
import { existsSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const frankenphp = join(root, '.lh', 'bin', 'frankenphp');
if (!existsSync(frankenphp)) {
  console.error('[lh-start] FrankenPHP missing: run `npm run build` first');
  process.exit(1);
}

const env = {
  CI_ENVIRONMENT: 'production',
  FRANKENPHP_WORKERS: '4',
  ...process.env,
  PORT: process.env.PORT || '8080',
};

const child = spawn(frankenphp, ['run', '--config', join(root, 'Caddyfile'), '--adapter', 'caddyfile'], {
  cwd: root,
  env,
  stdio: 'inherit',
});

for (const sig of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
  process.on(sig, () => child.kill(sig));
}
child.on('exit', (code, signal) => process.exit(signal ? 1 : (code ?? 1)));
