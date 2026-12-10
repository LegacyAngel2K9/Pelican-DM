# Running on Legacy Hosting Panel (PM2, no PHP-FPM)

This app runs CodeIgniter 4 in **FrankenPHP worker mode**: the framework boots once
per worker and stays in memory, so requests skip the per-request bootstrap.
FrankenPHP is a single binary with PHP embedded, so the server needs no PHP install.

| Step | Command | What it does |
|---|---|---|
| install | `npm ci` | no Node dependencies, just satisfies the panel |
| build | `npm run build` | downloads pinned FrankenPHP + Composer (SHA-256 checked) into `.lh/bin`, runs `composer install --no-dev -o` |
| start | `npm start` | `frankenphp run` on `127.0.0.1:$PORT` |

Environment (set in the panel): `PORT` (panel sets it), `CI_ENVIRONMENT=production`,
`app.baseURL`, `database.default.hostname`, `database.default.database`,
`database.default.username`, `database.default.password`, `database.default.port=25060`,
`database.default.encrypt.ssl_verify=false` or a CA bundle for the managed MySQL, plus the app's own keys.
CodeIgniter also accepts the same names with `_` instead of `.`.
Optional: `FRANKENPHP_WORKERS` (default 4).

Persistent path: `writable/` (and `public/uploads/` if the app stores files there).

Worker-mode rules: do not keep per-request data in `static` properties, and do not
enable `$configCacheEnabled` / `$locatorCacheEnabled` in `app/Config/Optimize.php`.
`public/frankenphp-worker.php` is generated on every build from
`vendor/codeigniter4/framework/system/Commands/Worker/Views/frankenphp-worker.php.tpl`, so it always matches the installed CodeIgniter.

Background jobs (replace crontab lines): add a second PM2 process with `npm run scheduler`.
`scripts/lh/spark-loop.mjs <spark command> <seconds>` runs a spark command on an interval with the embedded PHP.

## Pelican Deployment Manager processes

| Process | Command | Replaces |
|---|---|---|
| web | `npm start` | OpenLiteSpeed vhost pelican.legacyhosting.xyz |
| worker-1, worker-2 | `npm run worker` | `pelican-deployment-worker@1/@2` (`spark jobs:work --sleep=3`) |
| update-scheduler | `npm run update-scheduler` | `pelican-automatic-update-scheduler.timer` (every minute) |
| server-refresh | `npm run server-refresh` | `pelican-server-refresh.timer` (every 15 minutes) |

Configuration is not read from `.env`: it lives in `../pelican-deployment-manager-config/application.php`
(next to the app directory, outside the repository). For the managed MySQL add `'encrypt' => ['ssl_verify' => false]`
and `'port' => 25060` to its `database` section.
