<?php

declare(strict_types=1);

namespace App\Provisioning\Status;

use App\Provisioning\Panel\PanelRemoteCommandRunner;
use InvalidArgumentException;

final class ServerStatusCommandSet
{
    public static function inspect(?string $domain, bool $checkPanel, bool $checkWings, int $wingsPort = 8080): string
    {
        if ($domain !== null && preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+\z/', $domain) !== 1) {
            throw new InvalidArgumentException('Status domain must be a validated ASCII FQDN.');
        }
        if ($wingsPort < 1 || $wingsPort > 65_535) {
            throw new InvalidArgumentException('Wings port must be between 1 and 65535.');
        }

        $domainValue = PanelRemoteCommandRunner::shellQuote($domain ?? '');
        $panelFlag = $checkPanel ? 'yes' : 'no';
        $wingsFlag = $checkWings ? 'yes' : 'no';

        return <<<BASH
printf 'PDM_SECTION:meta\n'
printf 'marker=PDM_STATUS_V1\n'

printf 'PDM_SECTION:memory\n'
if test -r /proc/meminfo; then grep -E '^(MemTotal|MemAvailable|SwapTotal|SwapFree):' /proc/meminfo; fi

printf 'PDM_SECTION:disks\n'
df -PT -B1 2>/dev/null | sed -n '1,200p'

printf 'PDM_SECTION:docker\n'
if command -v docker >/dev/null 2>&1; then
    printf 'installed=yes\n'
    docker_version="\$(docker --version 2>/dev/null | sed -n 's/^Docker version \\([^,]*\\).*/\\1/p' | head -n 1)"
    printf 'version_b64='; printf '%s' "\$docker_version" | base64 | tr -d '\n'; printf '\n'
    if command -v systemctl >/dev/null 2>&1; then
        if systemctl is-active --quiet docker.service 2>/dev/null; then docker_service='active';
        elif test "\$(systemctl show docker.service -p LoadState --value 2>/dev/null)" != 'not-found'; then docker_service='inactive';
        else docker_service='not_found'; fi
    else docker_service='unknown'; fi
    if docker info >/dev/null 2>&1; then docker_engine='reachable'; else docker_engine='unreachable'; fi
else
    printf 'installed=no\nversion_b64=\n'
    docker_service='not_found'
    docker_engine='not_installed'
fi
printf 'service_status=%s\n' "\$docker_service"
printf 'engine_status=%s\n' "\$docker_engine"

printf 'PDM_SECTION:http\n'
status_domain={$domainValue}
panel_http='not_checked'
wings_http='not_checked'
if test -n "\$status_domain" && command -v curl >/dev/null 2>&1; then
    if test '{$panelFlag}' = 'yes'; then
        panel_http="\$(curl --noproxy '*' --silent --show-error --max-time 15 --output /dev/null --write-out '%{http_code}' --resolve "\${status_domain}:443:127.0.0.1" "https://\${status_domain}/" 2>/dev/null || true)"
        case "\$panel_http" in [0-9][0-9][0-9]) ;; *) panel_http='000';; esac
    fi
    if test '{$wingsFlag}' = 'yes'; then
        wings_http="\$(curl --noproxy '*' --silent --show-error --max-time 15 --output /dev/null --write-out '%{http_code}' --resolve "\${status_domain}:{$wingsPort}:127.0.0.1" "https://\${status_domain}:{$wingsPort}/api/system" 2>/dev/null || true)"
        case "\$wings_http" in [0-9][0-9][0-9]) ;; *) wings_http='000';; esac
    fi
fi
printf 'panel_http=%s\n' "\$panel_http"
printf 'wings_http=%s\n' "\$wings_http"

printf 'PDM_SECTION:ssl\n'
ssl_state='not_checked'
ssl_expiry=''
if test -n "\$status_domain" && { test '{$panelFlag}' = 'yes' || test '{$wingsFlag}' = 'yes'; }; then
    cert="/etc/letsencrypt/live/\${status_domain}/fullchain.pem"
    if test -r "\$cert" && command -v openssl >/dev/null 2>&1; then
        ssl_expiry="\$(openssl x509 -in "\$cert" -noout -enddate 2>/dev/null | sed 's/^notAfter=//')"
        if test -n "\$ssl_expiry"; then ssl_state='present'; else ssl_state='invalid'; fi
    else
        ssl_state='absent'
    fi
fi
printf 'state=%s\n' "\$ssl_state"
printf 'expiry_b64='; printf '%s' "\$ssl_expiry" | base64 | tr -d '\n'; printf '\n'
BASH;
    }
}
