// Build step for Legacy Hosting Panel (PM2): fetch a pinned FrankenPHP binary
// (PHP is embedded in it), fetch a pinned Composer, install PHP dependencies.
// No system PHP or PHP-FPM is needed on the server.
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { chmodSync, copyFileSync, existsSync, mkdirSync, readFileSync, renameSync, writeFileSync } from 'node:fs';
import { arch } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const binDir = join(root, '.lh', 'bin');

// v1.13.6 embeds PHP 8.5.13. v1.14 embeds PHP 8.6, where CodeIgniter 4.7's session
// handlers trigger a create_sid() warning (HTTP 500) and some extensions are pre-release.
const FRANKENPHP_VERSION = 'v1.13.6';
const FRANKENPHP = {
  x64: { asset: 'frankenphp-linux-x86_64', sha256: 'f0639ab1cdb0dd8c311c1d37b3278952b3c2b328106e09672b23f344f01d110a' },
  arm64: { asset: 'frankenphp-linux-aarch64', sha256: '6c73e46cd3475098f93d9f1565e1867fe8d034e688c463d0f6d869401521fd1c' },
};
const COMPOSER_VERSION = '2.11.3';
const COMPOSER_SHA256 = '04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec';

const sha256 = (buf) => createHash('sha256').update(buf).digest('hex');

async function fetchPinned(url, dest, expected) {
  if (existsSync(dest) && sha256(readFileSync(dest)) === expected) {
    console.log(`[lh-build] cached ${dest}`);
    return;
  }
  console.log(`[lh-build] downloading ${url}`);
  const res = await fetch(url, { redirect: 'follow' });
  if (!res.ok) throw new Error(`download failed ${res.status} ${url}`);
  const buf = Buffer.from(await res.arrayBuffer());
  const got = sha256(buf);
  if (got !== expected) throw new Error(`checksum mismatch for ${url}: ${got}`);
  writeFileSync(`${dest}.tmp`, buf);
  renameSync(`${dest}.tmp`, dest);
}

const target = FRANKENPHP[arch()];
if (!target) throw new Error(`unsupported architecture ${arch()}`);
mkdirSync(binDir, { recursive: true });

const frankenphp = join(binDir, 'frankenphp');
await fetchPinned(
  `https://github.com/php/frankenphp/releases/download/${FRANKENPHP_VERSION}/${target.asset}`,
  frankenphp,
  target.sha256,
);
chmodSync(frankenphp, 0o755);

const composer = join(binDir, 'composer.phar');
await fetchPinned(
  `https://github.com/composer/composer/releases/download/${COMPOSER_VERSION}/composer.phar`,
  composer,
  COMPOSER_SHA256,
);

execFileSync(
  frankenphp,
  ['php-cli', composer, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--no-progress'],
  { cwd: root, stdio: 'inherit', env: { ...process.env, COMPOSER_ALLOW_SUPERUSER: '1', COMPOSER_HOME: join(root, '.lh', 'composer') } },
);

// The worker entry point must match the installed CodeIgniter version, so it is
// generated from the framework's own template on every build (not committed).
const workerTpl = join(root, 'vendor', 'codeigniter4', 'framework', 'system', 'Commands', 'Worker', 'Views', 'frankenphp-worker.php.tpl');
if (!existsSync(workerTpl)) throw new Error('CodeIgniter worker template not found: needs codeigniter4/framework >= 4.7');
copyFileSync(workerTpl, join(root, 'public', 'frankenphp-worker.php'));

for (const dir of ['writable/cache', 'writable/logs', 'writable/session', 'writable/uploads', 'writable/debugbar']) {
  mkdirSync(join(root, dir), { recursive: true });
}
console.log('[lh-build] done');
