<?php

declare(strict_types=1);

namespace App\Provisioning\Preflight;

final class PreflightCommandSet
{
    public const OS_DETECTION = <<<'SH'
if [ -r /etc/os-release ]; then
    cat /etc/os-release
elif command -v lsb_release >/dev/null 2>&1; then
    printf 'ID=%s\n' "$(lsb_release -si 2>/dev/null | tr '[:upper:]' '[:lower:]')"
    printf 'VERSION_ID=%s\n' "$(lsb_release -sr 2>/dev/null)"
    printf 'NAME=%s\n' "$(lsb_release -si 2>/dev/null)"
else
    printf 'ID=%s\n' "$(uname -s 2>/dev/null | tr '[:upper:]' '[:lower:]')"
    printf 'VERSION_ID=unknown\n'
    printf 'NAME=%s\n' "$(uname -s 2>/dev/null)"
fi
SH;

    public static function inventory(?string $domain): string
    {
        if ($domain !== null && ! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+\z/', $domain)) {
            throw new \InvalidArgumentException('Preflight domain must be a validated ASCII FQDN.');
        }

        $dnsCommand = $domain === null
            ? "printf 'not_configured\\n'"
            : "getent ahosts {$domain} 2>/dev/null | sed -n '1,100p'";

        return <<<'SH'
printf 'PDM_SECTION:system\n'
printf 'architecture='; uname -m 2>/dev/null || true
printf 'kernel='; uname -sr 2>/dev/null || true
printf 'uptime_seconds='; if [ -r /proc/uptime ]; then cut -d ' ' -f 1 /proc/uptime 2>/dev/null || printf 'unknown\n'; else printf 'unknown\n'; fi
printf 'virtualization='; if command -v systemd-detect-virt >/dev/null 2>&1; then systemd-detect-virt 2>/dev/null || printf 'none\n'; else printf 'unknown\n'; fi
printf 'package_manager='; if command -v apt-get >/dev/null 2>&1; then printf 'apt\n'; elif command -v dnf >/dev/null 2>&1; then printf 'dnf\n'; elif command -v yum >/dev/null 2>&1; then printf 'yum\n'; else printf 'unknown\n'; fi
printf 'systemd='; if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then printf 'yes\n'; else printf 'no\n'; fi
printf 'uid='; id -u 2>/dev/null || printf 'unknown\n'
printf 'sudo_passwordless='; if command -v sudo >/dev/null 2>&1 && sudo -n true >/dev/null 2>&1; then printf 'yes\n'; else printf 'no\n'; fi

printf 'PDM_SECTION:memory\n'
if [ -r /proc/meminfo ]; then grep -E '^(MemTotal|MemAvailable|SwapTotal|SwapFree):' /proc/meminfo; fi

printf 'PDM_SECTION:cpu\n'
printf 'logical_cpus='; if command -v getconf >/dev/null 2>&1; then getconf _NPROCESSORS_ONLN 2>/dev/null || printf 'unknown\n'; else grep -c '^processor' /proc/cpuinfo 2>/dev/null || printf 'unknown\n'; fi
printf 'model='; sed -n 's/^model name[[:space:]]*:[[:space:]]*//p' /proc/cpuinfo 2>/dev/null | sed -n '1p'

printf 'PDM_SECTION:disks\n'
df -PT -B1 2>/dev/null | sed -n '1,200p'

printf 'PDM_SECTION:mounts\n'
if command -v findmnt >/dev/null 2>&1; then findmnt -rn -o SOURCE,TARGET,FSTYPE,OPTIONS 2>/dev/null | sed -n '1,300p'; else sed -n '1,300p' /proc/mounts 2>/dev/null; fi

printf 'PDM_SECTION:components\n'
printf 'docker='; if command -v docker >/dev/null 2>&1; then docker --version 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'php='; if command -v php >/dev/null 2>&1; then php -v 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'composer='; if command -v composer >/dev/null 2>&1; then composer --version 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'mariadb='; if command -v mariadb >/dev/null 2>&1; then mariadb --version 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'mysql='; if command -v mysql >/dev/null 2>&1; then mysql --version 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'postgresql='; if command -v psql >/dev/null 2>&1; then psql --version 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'redis='; if command -v redis-server >/dev/null 2>&1; then redis-server --version 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'nginx='; if command -v nginx >/dev/null 2>&1; then nginx -v 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'apache='; if command -v apache2 >/dev/null 2>&1; then apache2 -v 2>&1 | sed -n '1p'; elif command -v httpd >/dev/null 2>&1; then httpd -v 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi
printf 'caddy='; if command -v caddy >/dev/null 2>&1; then caddy version 2>&1 | sed -n '1p'; else printf 'not_installed\n'; fi

printf 'PDM_SECTION:ports\n'
if command -v ss >/dev/null 2>&1; then ss -H -lntu 2>/dev/null | sed -n '1,500p'; elif command -v netstat >/dev/null 2>&1; then netstat -lntu 2>/dev/null | sed -n '1,500p'; fi

printf 'PDM_SECTION:ipv4\n'
if command -v ip >/dev/null 2>&1; then ip -o -4 addr show 2>/dev/null | sed -n '1,200p'; else hostname -I 2>/dev/null | tr ' ' '\n' | sed -n '1,200p'; fi

printf 'PDM_SECTION:ipv6\n'
if command -v ip >/dev/null 2>&1; then ip -o -6 addr show 2>/dev/null | sed -n '1,200p'; else hostname -I 2>/dev/null | tr ' ' '\n' | sed -n '1,200p'; fi

printf 'PDM_SECTION:dns\n'
SH
            . $dnsCommand . "\n";
    }
}
