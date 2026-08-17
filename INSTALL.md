# Installation and operations guide

This guide installs Pelican Deployment Manager on a dedicated Linux web host.
It covers the application, persistent workers, scheduled checks,
CyberPanel/OpenLiteSpeed, and the first safe connection to managed servers.

Pelican Deployment Manager can execute privileged operations on remote hosts.
Read the complete guide, use an isolated test environment first, and maintain
independent backups of every production system.

## 1. Requirements

### Management host

- A maintained 64-bit Linux distribution with systemd
- PHP 8.2 or newer
- PHP extensions: `curl`, `intl`, `json`, `mbstring`, `mysqli`, and `openssl`
- Composer 2
- MariaDB 10.5+ or MySQL 8+
- Apache, Nginx, or OpenLiteSpeed
- HTTPS for every production deployment
- Outbound HTTPS access to GitHub, Cloudflare, Let's Encrypt, and managed
  Pelican endpoints
- SSH network access from the manager to every managed server

The web server's document root must point directly to the repository's
`public/` directory. Never expose the repository root as the production web
root.

### Managed servers

The current target policy recognizes:

- Ubuntu 22.04, 24.04, and 26.04
- Debian 11, 12, and 13
- AlmaLinux 8, 9, and 10
- Rocky Linux 8, 9, and 10
- CentOS Stream 10

Targets require an SSH account with sufficient `sudo` or root access for the
operations you approve. A server can still be registered and inspected before
you authorize any installation or update.

## 2. Obtain the source

Use the personal repository owned by Angel Knutsen Aune:

```bash
git clone https://github.com/LegacyAngel2K9/Pelican-DM.git pelican-deployment-manager
cd pelican-deployment-manager
```

Install production dependencies:

```bash
composer install --no-dev --classmap-authoritative --no-interaction
```

Do not commit or upload a pre-existing `vendor/` directory from another
machine. Composer must resolve the locked dependencies for the production
host.

## 3. Create the database

Create a dedicated database and user. Replace the example identifiers and
enter the password interactively through your database administration tool.

```sql
CREATE DATABASE pelican_deployment_manager
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

CREATE USER 'pelican_manager'@'127.0.0.1'
    IDENTIFIED BY 'replace-with-a-strong-random-password';

GRANT ALL PRIVILEGES
    ON pelican_deployment_manager.*
    TO 'pelican_manager'@'127.0.0.1';

FLUSH PRIVILEGES;
```

The application account needs schema-change privileges because migrations run
during installation and upgrades. Scope those privileges to this database
only. For a remote database, require a private network or verified TLS and
restrict the user to the management host.

## 4. Generate external configuration

The application intentionally does not read `.env` files. Database credentials
and encryption keys are loaded from a PHP configuration file outside both the
repository and the web root.

By default, the generator creates:

```text
<parent-of-repository>/pelican-deployment-manager-config/application.php
```

Create a temporary password file without placing the password in shell history:

```bash
sudo install -m 600 /dev/null /run/pdm-database-password
sudo editor /run/pdm-database-password
```

Generate the configuration:

```bash
php scripts/create-config.php \
  --base-url=https://deploy.example.com \
  --database-host=127.0.0.1 \
  --database-port=3306 \
  --database-name=pelican_deployment_manager \
  --database-user=pelican_manager \
  --database-password-file=/run/pdm-database-password \
  --disable-registration
```

Delete the temporary password file immediately:

```bash
sudo rm -f /run/pdm-database-password
```

The generator:

- refuses to overwrite an existing configuration;
- generates a random 256-bit encryption key;
- never prints the database password or encryption key;
- creates the directory with mode `700` and the file with mode `600` on Linux;
- enables secure cookies and HTTPS for production URLs.

Verify the result:

```bash
stat -c '%U:%G %a %n' \
  ../pelican-deployment-manager-config \
  ../pelican-deployment-manager-config/application.php
```

Back up `application.php` securely. Losing its encryption key makes stored
credentials unreadable. Anyone who obtains the file and database may be able to
decrypt infrastructure credentials.

If a different path is required, change only the non-secret
`PDM_EXTERNAL_CONFIG` path in `app/Config/Constants.php`. Do not place the
configuration in the repository, `public/`, MariaDB, JavaScript, logs, or a
container image.

### Optional GitHub API token

Public Pelican releases can be monitored without a GitHub token. A token is
needed only for private repositories or a higher API rate limit.

When required, add a least-privileged read-only token directly to the external
configuration:

```php
'github' => [
    'apiToken' => 'replace-with-a-read-only-token',
],
```

Never add that token to `app/Config/Github.php`, Git, MariaDB, frontend code, or
logs.

## 5. File ownership and permissions

The PHP web process and CLI workers must be able to read the application and
external configuration. Only `writable/` should be writable by the application
user.

The exact account depends on the host. The examples in `deploy/` use
`pelican-deploy`. Replace it with the CyberPanel site user or another dedicated
unprivileged account.

If the host does not already provide a site account, create one:

```bash
sudo useradd --system --create-home \
  --home-dir /var/lib/pelican-deploy \
  --shell /usr/sbin/nologin \
  pelican-deploy
```

Example for `/var/www/pelican-deployment-manager`:

```bash
sudo chown -R root:pelican-deploy /var/www/pelican-deployment-manager
sudo find /var/www/pelican-deployment-manager -type d -exec chmod 750 {} \;
sudo find /var/www/pelican-deployment-manager -type f -exec chmod 640 {} \;
sudo chmod 750 /var/www/pelican-deployment-manager/spark
sudo chown -R pelican-deploy:pelican-deploy /var/www/pelican-deployment-manager/writable
sudo chmod -R u=rwX,g=rwX,o= /var/www/pelican-deployment-manager/writable
sudo chown -R pelican-deploy:pelican-deploy /var/www/pelican-deployment-manager-config
sudo chmod 700 /var/www/pelican-deployment-manager-config
sudo chmod 600 /var/www/pelican-deployment-manager-config/application.php
```

Do not give the web or worker account write access to application source files.

## 6. Run migrations and create the administrator

Run all commands as the same unprivileged account used by the web application
and workers:

```bash
php spark migrate
php spark db:seed RolesSeeder
```

Create the first administrator with a temporary mode-`600` password file:

```bash
sudo install -m 600 /dev/null /run/pdm-admin-password
sudo editor /run/pdm-admin-password

php spark auth:create-admin \
  admin@example.com \
  "Administrator" \
  --password-file /run/pdm-admin-password

sudo rm -f /run/pdm-admin-password
```

Passwords are never accepted as a command-line argument and are not printed.
Public registration creates only regular customer accounts. Keep registration
disabled unless it is intentionally required.

## 7. Configure the web server

### CyberPanel and OpenLiteSpeed

Set the virtual host document root to the absolute `public/` directory, for
example:

```text
/home/example.com/pelican-deployment-manager/public
```

In the virtual host configuration:

```text
index  {
  useServer  0
  indexFiles index.php, index.html
}

rewrite  {
  enable           1
  autoLoadHtaccess 1
}
```

Use the correct CyberPanel LSAPI handler and site user. Restart OpenLiteSpeed
after changing the document root or virtual-host configuration:

```bash
sudo systemctl restart lsws
```

Set `CI_ENVIRONMENT=production` in the virtual host's LSAPI environment. If it
is omitted, CodeIgniter normally defaults to production, but setting it
explicitly prevents accidental development error output.

The included `public/.htaccess` serves existing assets directly and sends all
other requests to CodeIgniter. A successful configuration returns `200` for
`/login`; requiring `/index.php/login` means rewriting is not active.

Do not enable public full-page caching for this application. Authenticated
pages, CSRF tokens, job state, and user-specific server data must never be
served from a shared OpenLiteSpeed cache. Static files under `public/assets/`
may be cached.

### Apache

Point `DocumentRoot` to `public/`, enable `mod_rewrite`, and allow the included
rules:

```apache
<Directory /var/www/pelican-deployment-manager/public>
    AllowOverride All
    Options -Indexes
    Require all granted
</Directory>

SetEnv CI_ENVIRONMENT production
```

Restart Apache after enabling the site.

### Nginx

Point `root` to `public/` and route missing files through the front controller:

```nginx
root /var/www/pelican-deployment-manager/public;
index index.php;

location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location ~ ^/index\.php(?:/|$) {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/index.php;
    fastcgi_param SCRIPT_NAME /index.php;
    fastcgi_param CI_ENVIRONMENT production;
    fastcgi_pass unix:/run/php/php-fpm.sock;
}

location ~ \.php$ {
    return 404;
}
```

Replace the PHP-FPM socket with the one provided by your distribution. Validate
the Nginx configuration before reloading it.

## 8. Install the worker and timers

Long-running jobs must not execute in web requests. A persistent worker is
required for preflight, installation, update, DNS, SSL, and health jobs.

Copy the example units and replace their user, group, PHP binary, working
directory, and writable path:

```bash
sudo cp deploy/pelican-deployment-worker.service.example \
  /etc/systemd/system/pelican-deployment-worker.service

sudo cp deploy/pelican-release-monitor.service.example \
  /etc/systemd/system/pelican-release-monitor.service
sudo cp deploy/pelican-release-monitor.timer.example \
  /etc/systemd/system/pelican-release-monitor.timer

sudo cp deploy/pelican-automatic-update-scheduler.service.example \
  /etc/systemd/system/pelican-automatic-update-scheduler.service
sudo cp deploy/pelican-automatic-update-scheduler.timer.example \
  /etc/systemd/system/pelican-automatic-update-scheduler.timer

sudo cp deploy/pelican-server-refresh.service.example \
  /etc/systemd/system/pelican-server-refresh.service
sudo cp deploy/pelican-server-refresh.timer.example \
  /etc/systemd/system/pelican-server-refresh.timer
```

Find the real CLI PHP binary before editing `ExecStart`:

```bash
command -v php
readlink -f "$(command -v php)"
```

CyberPanel commonly uses an LSAPI binary under `/usr/local/lsws/`. The CLI
binary must include the same required extensions as the web runtime.

If the project or external configuration is under `/home`, change
`ProtectHome=true` in the examples to `ProtectHome=read-only`; otherwise
systemd hides the application from the service. Keep `ProtectSystem=strict` and
grant write access only to `writable/` through `ReadWritePaths`.

Enable the services:

```bash
sudo systemctl daemon-reload
sudo systemctl enable --now pelican-deployment-worker.service
sudo systemctl enable --now pelican-release-monitor.timer
sudo systemctl enable --now pelican-automatic-update-scheduler.timer
sudo systemctl enable --now pelican-server-refresh.timer
```

The supplied schedules are:

- release check: daily at `00:00` in the host's system timezone;
- automatic-update policy evaluation: every minute;
- read-only server health refresh: every 15 minutes.

Automatic component updates remain disabled until explicitly enabled for a
specific component and server in the web interface.

Inspect status and logs:

```bash
systemctl is-active \
  pelican-deployment-worker.service \
  pelican-release-monitor.timer \
  pelican-automatic-update-scheduler.timer \
  pelican-server-refresh.timer

systemctl list-timers \
  pelican-release-monitor.timer \
  pelican-automatic-update-scheduler.timer \
  pelican-server-refresh.timer \
  --all

journalctl -u pelican-deployment-worker.service -n 100 --no-pager
```

One worker is enough for a small installation. Additional workers are safe
because jobs use atomic claims and per-server leases, but each worker must run
as a separately named systemd service using the same application user.

## 9. Verify the deployment

Run the built-in readiness check:

```bash
php spark deployment:check
```

It verifies external configuration, database connectivity, migrations,
authenticated encryption, production discovery safeguards, dashboard queries,
and the service graph without printing secrets.

Also verify the public endpoints:

```bash
curl -sS -o /dev/null -w 'Login: %{http_code}\n' \
  https://deploy.example.com/login

curl -sS -o /dev/null -w 'Asset: %{http_code}\n' \
  https://deploy.example.com/assets/app.css
```

Both should return `200`. Sign in, confirm that the dashboard renders, and
check that the worker claims a harmless read-only job.

## 10. First managed server

Use this order for every server:

1. Add an SSH credential under **Credentials**.
2. Register the server and select **Panel**, **Node**, or **Panel + Node**.
3. Discover its SSH host key.
4. Compare the displayed SHA-256 fingerprint with the provider console or a
   trusted out-of-band source.
5. Trust the fingerprint only after it matches.
6. Test SSH.
7. Run the read-only preflight.
8. Review detected addresses, operating system, resources, and existing
   Pelican components.
9. Add and test any existing Pelican Panel or Cloudflare credentials.
10. Approve only the lifecycle action relevant to the server's role and actual
    discovered state.

Preflight never installs software. Existing, partial, conflicting, or unknown
installations block destructive automation until the operator resolves the
state deliberately.

### Existing Pelican Panel

Create a Pelican Application API key with only the node and allocation
permissions required by the manager. Register the Panel under **Credentials**,
test it, and explicitly associate it with the correct registered Panel server.

Node creation is separate from Wings installation. The manager first creates
or finds the Panel node, retrieves its configuration in encrypted form, and
then offers the guarded Wings lifecycle on the target node.

### Cloudflare and certificates

Use a scoped Cloudflare API token with Zone Read and DNS Write for only the
managed zones. User-owned tokens do not require an Account ID; account-owned
tokens do.

DNS synchronization uses public addresses discovered by preflight. Unknown
records are preserved. Node hostnames remain DNS-only because standard
Cloudflare proxy ports cannot carry both Wings HTTPS and SFTP.

Certbot uses the Cloudflare DNS plugin when a validated Cloudflare account is
available. Otherwise the lifecycle uses the supported Let's Encrypt challenge
for the selected component and network configuration.

## 11. Manual operational commands

Check published Panel and Wings releases and evaluate update policies:

```bash
php spark pelican:check-releases
```

Evaluate automatic-update policies without a separate GitHub refresh:

```bash
php spark pelican:schedule-updates
```

Queue read-only status refreshes for all active servers or one server:

```bash
php spark servers:refresh-status
php spark servers:refresh-status 12
```

Run one queued job in the foreground while troubleshooting:

```bash
php spark jobs:work --once
```

Run a direct read-only preflight from the CLI:

```bash
php spark servers:preflight 12
php spark jobs:work --once
```

## 12. Backups and recovery

Back up these items together:

1. the complete application database;
2. the external `application.php` configuration and encryption keyring;
3. deployment-specific web-server and systemd configuration;
4. any operational records under `writable/` that your retention policy
   requires.

The database without the external keyring cannot decrypt stored credentials.
The keyring without the database is also insufficient for recovery. Encrypt
backups, restrict access, test restoration, and keep at least one offline copy.

Panel update jobs create target-side backups under
`/var/lib/pelican/.pdm-backups/`. These are recovery aids, not a replacement for
independent infrastructure backups.

## 13. Updating the manager

Read release notes and back up the database and external configuration before
updating:

```bash
git pull --ff-only
composer install --no-dev --classmap-authoritative --no-interaction
php spark migrate
php spark deployment:check
sudo systemctl restart pelican-deployment-worker.service
```

Reload PHP-FPM, Apache, or OpenLiteSpeed if the web runtime retains stale
opcache entries. Do not run `composer update` as part of a production deploy;
use the versions locked in `composer.lock`.

## 14. Troubleshooting

### Clean URLs return 404

- Confirm that the document root ends in `/public`.
- Confirm that OpenLiteSpeed has `autoLoadHtaccess 1`, Apache allows overrides,
  or Nginx has the front-controller `try_files` rule.
- Confirm that `/index.php/login` works. If it does while `/login` fails, the
  application is healthy and the rewrite configuration is incomplete.

### Worker does not claim jobs

- Check `systemctl status` and `journalctl` for the worker.
- Confirm that CLI PHP is the intended version and has `mysqli`, `intl`,
  `mbstring`, `curl`, and `openssl`.
- Confirm that the service can read the repository and external configuration
  and write to `writable/`.
- If installed under `/home`, inspect `ProtectHome` in the unit.

### Database connection fails

- Run `php spark deployment:check` as the worker user.
- Confirm hostname, port, database, and username in the external configuration.
- Confirm grants and network/TLS policy without printing the password.
- Never move credentials back into `app/Config/Database.php`.

### SSH host key changed

Do not simply accept the new key. Verify the change through the provider or
another trusted channel, investigate possible server replacement or
interception, and only then approve the new fingerprint.

### A job stopped after remote mutation began

Do not repeatedly retry it. Read the redacted job console, inspect the target,
and locate the recorded backup. Panel update jobs intentionally block automatic
retry after mutation begins; Wings updates use their binary rollback path when
health verification fails.

## 15. Before making the repository public

Run these checks from a clean clone:

```bash
composer validate --strict
composer install
php spark deployment:check
git status --short
```

Confirm that Git does not include:

- `vendor/`;
- `.env` or `application.php`;
- files under `writable/logs`, `writable/session`, `writable/cache`, or
  `writable/uploads` other than their protective placeholders;
- database exports, backups, archives, private keys, or credential files;
- production hostnames, passwords, API tokens, or encryption keys in config.

If any real secret has ever been committed, rotate it and remove it from the
entire Git history before publishing. Deleting it in a later commit is not
sufficient.
