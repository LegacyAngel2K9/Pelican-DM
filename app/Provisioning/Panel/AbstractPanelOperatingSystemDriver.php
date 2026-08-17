<?php

declare(strict_types=1);

namespace App\Provisioning\Panel;

abstract class AbstractPanelOperatingSystemDriver implements PanelOperatingSystemDriverInterface
{
    /** @return list<string> */
    abstract protected function supportedVersions(): array;

    abstract protected function distribution(): string;

    final public function id(): string
    {
        return $this->distribution();
    }

    final public function supports(string $distribution, string $version): bool
    {
        if (strtolower(trim($distribution)) !== $this->distribution()) {
            return false;
        }

        $version = trim($version);
        $major = strtok($version, '.') ?: $version;

        return in_array($version, $this->supportedVersions(), true)
            || in_array($major, $this->supportedVersions(), true);
    }

    final public function certificatePackageInstallationScript(bool $includeCloudflareDns = false): string
    {
        $aptPackages = $includeCloudflareDns
            ? 'python3-certbot-nginx python3-certbot-dns-cloudflare'
            : 'python3-certbot-nginx';
        $rpmPackages = $includeCloudflareDns
            ? 'certbot python3-certbot-nginx python3-certbot-dns-cloudflare'
            : 'certbot python3-certbot-nginx';
        $pluginCheck = $includeCloudflareDns ? "certbot plugins | grep -q 'dns-cloudflare'" : '';

        if (in_array($this->distribution(), ['ubuntu', 'debian'], true)) {
            $script = <<<'BASH'
pdm_wait_for_apt() {
    deadline="$(( $(date +%s) + 600 ))"
    while :; do
        busy=0
        if command -v fuser >/dev/null 2>&1; then
            for lock in /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock /var/cache/apt/archives/lock; do
                if test -e "$lock" && fuser "$lock" >/dev/null 2>&1; then busy=1; break; fi
            done
        elif ps -eo comm= | grep -Eq '^(apt|apt-get|dpkg|unattended-upgr)$'; then busy=1; fi
        if test "$busy" -eq 0; then return 0; fi
        if test "$(date +%s)" -ge "$deadline"; then echo 'APT/dpkg is still busy after 10 minutes.' >&2; return 61; fi
        echo 'Waiting for the active APT/dpkg operation…'
        sleep 5
    done
}
pdm_wait_for_apt
export DEBIAN_FRONTEND=noninteractive
apt-get -o DPkg::Lock::Timeout=600 install -y __PACKAGES__
certbot --version
certbot plugins | grep -q 'nginx'
__PLUGIN_CHECK__
BASH;

            return str_replace(['__PACKAGES__', '__PLUGIN_CHECK__'], [$aptPackages, $pluginCheck], $script);
        }

        $script = <<<'BASH'
dnf -y install epel-release
dnf -y install __PACKAGES__
certbot --version
certbot plugins | grep -q 'nginx'
__PLUGIN_CHECK__
BASH;

        return str_replace(['__PACKAGES__', '__PLUGIN_CHECK__'], [$rpmPackages, $pluginCheck], $script);
    }

    protected function verificationScript(): string
    {
        return <<<'BASH'
php -r 'exit(PHP_VERSION_ID >= 80300 && PHP_VERSION_ID < 80600 ? 0 : 1);' || {
    echo 'Pelican requires PHP 8.3, 8.4, or 8.5.' >&2
    exit 41
}
db_version="$(mariadb --protocol=socket -Nse 'SELECT VERSION()' | cut -d- -f1)"
lowest="$(printf '%s\n%s\n' '10.6' "$db_version" | sort -V | head -n1)"
test "$lowest" = '10.6' || {
    echo 'Pelican requires MariaDB 10.6 or newer.' >&2
    exit 42
}
BASH;
    }
}
