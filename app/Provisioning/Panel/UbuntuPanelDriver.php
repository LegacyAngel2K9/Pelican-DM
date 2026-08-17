<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

final class UbuntuPanelDriver extends AbstractPanelOperatingSystemDriver
{
    protected function distribution(): string
    {
        return 'ubuntu';
    }

    protected function supportedVersions(): array
    {
        return ['22.04', '24.04', '26.04'];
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
apt-get install -y ca-certificates curl gnupg software-properties-common tar unzip
if ! apt-cache show php8.5-cli >/dev/null 2>&1; then
    add-apt-repository -y ppa:ondrej/php
    apt-get update
fi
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
