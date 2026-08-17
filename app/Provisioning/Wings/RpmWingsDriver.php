<?php

declare(strict_types=1);

namespace App\Provisioning\Wings;

final class RpmWingsDriver implements WingsOperatingSystemDriverInterface
{
    public function id(): string
    {
        return 'enterprise-linux-docker-dnf';
    }

    public function supports(string $distribution, string $version): bool
    {
        return in_array(strtolower($distribution), ['almalinux', 'rocky', 'centos'], true)
            && in_array(explode('.', $version, 2)[0], ['8', '9', '10'], true);
    }

    public function dockerInstallationScript(): string
    {
        return <<<'BASH'
if command -v docker >/dev/null 2>&1; then
    systemctl is-active --quiet docker
    docker info --format '{{.ServerVersion}}'
    exit 0
fi
for conflicting in podman-docker docker docker-client docker-client-latest docker-common docker-latest docker-latest-logrotate docker-logrotate docker-engine runc; do
    if rpm -q "$conflicting" >/dev/null 2>&1; then
        echo "Conflicting package $conflicting is installed. Manual review is required." >&2
        exit 51
    fi
done
if test -d /var/lib/docker && test -n "$(find /var/lib/docker -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)"; then
    echo 'Existing Docker data was found without a working Docker CLI.' >&2
    exit 52
fi
dnf -y install dnf-plugins-core ca-certificates curl
dnf config-manager --add-repo https://download.docker.com/linux/centos/docker-ce.repo
dnf -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
systemctl enable --now docker
systemctl is-active --quiet docker
docker info --format '{{.ServerVersion}}'
BASH;
    }

    public function certificatePackageScript(bool $includeCloudflareDns = false): string
    {
        $packages = $includeCloudflareDns ? 'certbot python3-certbot-dns-cloudflare' : 'certbot';
        $pluginCheck = $includeCloudflareDns ? "certbot plugins | grep -q 'dns-cloudflare'" : '';

        $script = <<<'BASH'
dnf -y install epel-release
dnf -y install __PACKAGES__
certbot --version
__PLUGIN_CHECK__
BASH;

        return str_replace(['__PACKAGES__', '__PLUGIN_CHECK__'], [$packages, $pluginCheck], $script);
    }
}
