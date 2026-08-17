<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

abstract class AbstractRpmPanelDriver extends AbstractPanelOperatingSystemDriver
{
    public function webUser(): string
    {
        return 'nginx';
    }

    public function phpFpmSocket(): string
    {
        return '/run/php-fpm/www.sock';
    }

    public function nginxConfigurationPath(): string
    {
        return '/etc/nginx/conf.d/pelican.conf';
    }

    public function packageInstallationScript(): string
    {
        return <<<'BASH'
major="$(rpm -E '%{rhel}')"
case "$major" in 8|9|10) ;; *) echo 'Unsupported Enterprise Linux version.' >&2; exit 40;; esac
dnf -y install dnf-plugins-core ca-certificates curl tar unzip
dnf -y install "https://dl.fedoraproject.org/pub/epel/epel-release-latest-${major}.noarch.rpm"
dnf -y install "https://rpms.remirepo.net/enterprise/remi-release-${major}.rpm"
if command -v crb >/dev/null 2>&1; then crb enable || crb install || true; else dnf config-manager --set-enabled crb || true; fi
curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --tlsv1.2 --output /tmp/mariadb_repo_setup https://r.mariadb.com/downloads/mariadb_repo_setup
bash /tmp/mariadb_repo_setup --mariadb-server-version=mariadb-11.8 --skip-maxscale --os-type=rhel --os-version="$major"
dnf -y module reset php
dnf -y module enable php:remi-8.5
dnf -y install nginx cronie MariaDB-server MariaDB-client certbot python3-certbot-nginx policycoreutils-python-utils php php-cli php-fpm php-gd php-mysqlnd php-mbstring php-bcmath php-xml php-pecl-zip php-intl php-pdo php-opcache php-process
sed -ri 's/^user = .*/user = nginx/; s/^group = .*/group = nginx/; s/^;?listen.owner = .*/listen.owner = nginx/; s/^;?listen.group = .*/listen.group = nginx/' /etc/php-fpm.d/www.conf
systemctl enable --now mariadb nginx php-fpm crond
BASH . "\n" . $this->verificationScript();
    }

    public function nginxActivationScript(): string
    {
        return <<<'BASH'
nginx -t
systemctl reload nginx
BASH;
    }
}
