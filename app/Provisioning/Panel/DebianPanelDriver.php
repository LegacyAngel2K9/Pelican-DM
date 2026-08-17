<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

final class DebianPanelDriver extends AbstractPanelOperatingSystemDriver
{
    protected function distribution(): string
    {
        return 'debian';
    }

    protected function supportedVersions(): array
    {
        return ['11', '12', '13'];
    }

    public function webUser(): string
    {
        return 'www-data';
    }

    public function phpFpmSocket(): string
    {
        return '/run/php/php8.5-fpm.sock';
    }

    public function nginxConfigurationPath(): string
    {
        return '/etc/nginx/sites-available/pelican.conf';
    }

    public function packageInstallationScript(): string
    {
        return <<<'BASH'
export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y lsb-release ca-certificates curl gnupg tar unzip
curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --tlsv1.2 --output /tmp/debsuryorg-archive-keyring.deb https://packages.sury.org/debsuryorg-archive-keyring.deb
dpkg -i /tmp/debsuryorg-archive-keyring.deb
printf 'deb [signed-by=/usr/share/keyrings/debsuryorg-archive-keyring.gpg] https://packages.sury.org/php/ %s main\n' "$(lsb_release -sc)" > /etc/apt/sources.list.d/php.list
if grep -q '^VERSION_ID="\?11"\?$' /etc/os-release; then
    curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --tlsv1.2 --output /tmp/mariadb_repo_setup https://r.mariadb.com/downloads/mariadb_repo_setup
    bash /tmp/mariadb_repo_setup --mariadb-server-version=mariadb-11.8 --skip-maxscale
fi
apt-get update
apt-get install -y nginx cron mariadb-server mariadb-client python3-certbot-nginx php8.5-cli php8.5-fpm php8.5-gd php8.5-mysql php8.5-mbstring php8.5-bcmath php8.5-xml php8.5-curl php8.5-zip php8.5-intl php8.5-sqlite3
systemctl enable --now mariadb nginx php8.5-fpm cron
BASH . "\n" . $this->verificationScript();
    }

    public function nginxActivationScript(): string
    {
        return <<<'BASH'
ln -sfn /etc/nginx/sites-available/pelican.conf /etc/nginx/sites-enabled/pelican.conf
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx
BASH;
    }
}
