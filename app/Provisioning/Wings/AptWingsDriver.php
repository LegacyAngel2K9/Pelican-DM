<?php

declare(strict_types=1);

namespace App\Provisioning\Wings;

final readonly class AptWingsDriver implements WingsOperatingSystemDriverInterface
{
    public function __construct(private string $distribution, private array $versions)
    {
    }

    public function id(): string
    {
        return $this->distribution . '-docker-apt';
    }

    public function supports(string $distribution, string $version): bool
    {
        return strtolower($distribution) === $this->distribution && in_array($version, $this->versions, true);
    }

    public function dockerInstallationScript(): string
    {
        $repositoryDistribution = $this->distribution;

        return <<<BASH
pdm_wait_for_apt() {
    deadline="\$((\$(date +%s) + 600))"
    while :; do
        busy=0
        if command -v fuser >/dev/null 2>&1; then
            for lock in /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock /var/cache/apt/archives/lock; do
                if test -e "\$lock" && fuser "\$lock" >/dev/null 2>&1; then busy=1; break; fi
            done
        elif ps -eo comm= | grep -Eq '^(apt|apt-get|dpkg|unattended-upgr)\$'; then
            busy=1
        fi
        if test "\$busy" -eq 0; then return 0; fi
        if test "\$(date +%s)" -ge "\$deadline"; then
            echo 'APT/dpkg is still busy after 10 minutes. Try again later.' >&2
            return 61
        fi
        echo 'Waiting for the active APT/dpkg operation…'
        sleep 5
    done
}
pdm_apt_get() {
    pdm_wait_for_apt
    apt-get -o DPkg::Lock::Timeout=600 "\$@"
}
if command -v docker >/dev/null 2>&1; then
    systemctl is-active --quiet docker
    docker info --format '{{.ServerVersion}}'
    exit 0
fi
for conflicting in docker.io docker-compose docker-compose-v2 docker-doc docker-buildx podman-docker containerd runc; do
    if dpkg-query -W -f='\${Status}' "\$conflicting" 2>/dev/null | grep -q 'install ok installed'; then
        echo "Conflicting package \$conflicting is installed. Manual review is required." >&2
        exit 51
    fi
done
if test -d /var/lib/docker && test -n "\$(find /var/lib/docker -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)"; then
    echo 'Existing Docker data was found without a working Docker CLI.' >&2
    exit 52
fi
export DEBIAN_FRONTEND=noninteractive
pdm_apt_get update
pdm_apt_get install -y ca-certificates curl
install -m 0755 -d /etc/apt/keyrings
curl --fail --silent --show-error --location --proto '=https' --proto-redir '=https' --tlsv1.2 \
    https://download.docker.com/linux/{$repositoryDistribution}/gpg -o /etc/apt/keyrings/docker.asc
chmod a+r /etc/apt/keyrings/docker.asc
. /etc/os-release
codename="\${UBUNTU_CODENAME:-\$VERSION_CODENAME}"
test -n "\$codename"
cat > /etc/apt/sources.list.d/docker.sources <<SOURCES
Types: deb
URIs: https://download.docker.com/linux/{$repositoryDistribution}
Suites: \$codename
Components: stable
Architectures: \$(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/docker.asc
SOURCES
pdm_apt_get update
pdm_apt_get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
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
pdm_wait_for_apt() {
    deadline="$(( $(date +%s) + 600 ))"
    while :; do
        busy=0
        if command -v fuser >/dev/null 2>&1; then
            for lock in /var/lib/dpkg/lock-frontend /var/lib/dpkg/lock /var/lib/apt/lists/lock /var/cache/apt/archives/lock; do
                if test -e "$lock" && fuser "$lock" >/dev/null 2>&1; then busy=1; break; fi
            done
        elif ps -eo comm= | grep -Eq '^(apt|apt-get|dpkg|unattended-upgr)$'; then
            busy=1
        fi
        if test "$busy" -eq 0; then return 0; fi
        if test "$(date +%s)" -ge "$deadline"; then
            echo 'APT/dpkg is still busy after 10 minutes. Try again later.' >&2
            return 61
        fi
        echo 'Waiting for the active APT/dpkg operation…'
        sleep 5
    done
}
pdm_apt_get() {
    pdm_wait_for_apt
    apt-get -o DPkg::Lock::Timeout=600 "$@"
}
export DEBIAN_FRONTEND=noninteractive
pdm_apt_get update
pdm_apt_get install -y __PACKAGES__
certbot --version
__PLUGIN_CHECK__
BASH;

        return str_replace(['__PACKAGES__', '__PLUGIN_CHECK__'], [$packages, $pluginCheck], $script);
    }
}
