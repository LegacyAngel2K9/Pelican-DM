<?php

declare(strict_types=1);

namespace App\Provisioning\Ssl;

use App\Provisioning\Panel\PanelRemoteCommandRunner;
use InvalidArgumentException;

final class CertbotCertificateScript
{
    public const CLOUDFLARE_CREDENTIALS_PATH = '/etc/letsencrypt/pdm/cloudflare.ini';

    public static function issue(
        string $domain,
        string $email,
        string $httpAuthenticator,
        ?string $cloudflareToken = null,
    ): string {
        if (! in_array($httpAuthenticator, ['nginx', 'standalone'], true)) {
            throw new InvalidArgumentException('Invalid Certbot HTTP authentication.');
        }

        $domainArgument = PanelRemoteCommandRunner::shellQuote($domain);
        $emailArgument = PanelRemoteCommandRunner::shellQuote($email);
        $cloudflare = is_string($cloudflareToken) && $cloudflareToken !== '';
        $expectedAuthenticator = $cloudflare ? 'dns-cloudflare' : $httpAuthenticator;
        $credentialSetup = '';
        $authenticatorArguments = '--' . $httpAuthenticator;

        if ($cloudflare) {
            $encodedCredentials = PanelRemoteCommandRunner::shellQuote(base64_encode(
                "# Managed by Pelican Deployment Manager\n"
                . 'dns_cloudflare_api_token = ' . $cloudflareToken . "\n",
            ));
            $credentialsPath = PanelRemoteCommandRunner::shellQuote(self::CLOUDFLARE_CREDENTIALS_PATH);
            $credentialSetup = <<<BASH
install -d -o root -g root -m 0700 /etc/letsencrypt/pdm
credentials_tmp="\$(mktemp /etc/letsencrypt/pdm/.cloudflare.XXXXXX)"
trap 'rm -f "\$credentials_tmp"' EXIT
printf '%s' {$encodedCredentials} | base64 -d > "\$credentials_tmp"
chown root:root "\$credentials_tmp"
chmod 0600 "\$credentials_tmp"
mv -f "\$credentials_tmp" {$credentialsPath}
trap - EXIT
BASH;
            $authenticatorArguments = '--dns-cloudflare'
                . ' --dns-cloudflare-credentials ' . $credentialsPath
                . ' --dns-cloudflare-propagation-seconds 30';
        }

        $standaloneGuard = $httpAuthenticator === 'standalone' && ! $cloudflare ? <<<'BASH'
    if ss -H -lnt 2>/dev/null | awk '{print $4}' | grep -Eq '(^|[.:])80$'; then
        echo 'Port 80 is in use; standalone ACME cannot run safely.' >&2
        exit 57
    fi
    if command -v ufw >/dev/null 2>&1 && ufw status | grep -q '^Status: active'; then ufw allow 80/tcp; fi
    if command -v firewall-cmd >/dev/null 2>&1 && firewall-cmd --state >/dev/null 2>&1; then firewall-cmd --permanent --add-service=http; firewall-cmd --reload; fi
BASH : '';

        return <<<BASH
certificate_domain={$domainArgument}
renewal_config="/etc/letsencrypt/renewal/\${certificate_domain}.conf"
{$credentialSetup}
force_option=''
issue_certificate=0
if ! test -s "/etc/letsencrypt/live/\${certificate_domain}/fullchain.pem" || ! test -s "/etc/letsencrypt/live/\${certificate_domain}/privkey.pem"; then
    issue_certificate=1
elif ! test -s "\$renewal_config" || ! grep -Eq '^[[:space:]]*authenticator[[:space:]]*=[[:space:]]*{$expectedAuthenticator}[[:space:]]*$' "\$renewal_config"; then
    issue_certificate=1
    force_option='--force-renewal'
fi
if test "\$issue_certificate" -eq 1; then
{$standaloneGuard}
    certbot certonly {$authenticatorArguments} --non-interactive --agree-tos --no-eff-email --email {$emailArgument} --cert-name "\$certificate_domain" -d "\$certificate_domain" \$force_option
else
    certbot renew --cert-name "\$certificate_domain" --non-interactive --quiet
fi
openssl x509 -in "/etc/letsencrypt/live/\${certificate_domain}/fullchain.pem" -noout -checkend 86400
openssl x509 -in "/etc/letsencrypt/live/\${certificate_domain}/fullchain.pem" -noout -ext subjectAltName | grep -F "DNS:\${certificate_domain}"
BASH;
    }

    public static function renewal(): string
    {
        return <<<'BASH'
cat > /usr/local/sbin/pelican-certbot-renew <<'HOOK'
#!/bin/bash
set -Eeuo pipefail
if ! python3 -c 'import socket; socket.getfqdn()' >/dev/null 2>&1; then
    command -v unshare >/dev/null 2>&1 || {
        echo 'The system hostname is invalid for Python IDNA, and unshare is unavailable.' >&2
        exit 64
    }
    exec unshare --uts --fork bash -c 'hostname pdm-certbot; exec certbot "$@"' bash "$@"
fi
exec certbot "$@"
HOOK
chown root:root /usr/local/sbin/pelican-certbot-renew
chmod 0755 /usr/local/sbin/pelican-certbot-renew
install -d -m 0755 /etc/letsencrypt/renewal-hooks/deploy
cat > /etc/letsencrypt/renewal-hooks/deploy/pelican-services-reload <<'HOOK'
#!/bin/sh
# Managed by Pelican Deployment Manager
if systemctl is-active --quiet nginx.service 2>/dev/null; then systemctl reload nginx.service; fi
if systemctl is-active --quiet wings.service 2>/dev/null; then systemctl try-restart wings.service; fi
HOOK
chmod 0755 /etc/letsencrypt/renewal-hooks/deploy/pelican-services-reload
cat > /etc/systemd/system/pelican-certbot-renew.service <<'UNIT'
[Unit]
Description=Renew Let's Encrypt certificates used by Pelican

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/pelican-certbot-renew renew --quiet
UNIT
cat > /etc/systemd/system/pelican-certbot-renew.timer <<'UNIT'
[Unit]
Description=Daily Pelican certificate renewal check

[Timer]
OnCalendar=daily
RandomizedDelaySec=3600
Persistent=true

[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now pelican-certbot-renew.timer
systemctl is-active --quiet pelican-certbot-renew.timer
BASH;
    }

    public static function renewalDryRun(string $domain): string
    {
        return '/usr/local/sbin/pelican-certbot-renew renew --cert-name '
            . PanelRemoteCommandRunner::shellQuote($domain)
            . ' --dry-run --non-interactive --no-random-sleep-on-renew';
    }

    public static function installForNginx(string $domain): string
    {
        $domainArgument = PanelRemoteCommandRunner::shellQuote($domain);

        return <<<BASH
certificate_domain={$domainArgument}
certbot install --cert-name "\$certificate_domain" --nginx --non-interactive
if command -v ip >/dev/null 2>&1 && ip -6 -o address show scope global | grep -q .; then
    if ! ss -H -lnt6 '( sport = :443 )' 2>/dev/null | grep -q .; then
        certificate_reference="/etc/letsencrypt/live/\${certificate_domain}/fullchain.pem"
        mapfile -t enabled_configs < <(
            grep -R -l -F -- "\$certificate_reference" /etc/nginx/sites-enabled /etc/nginx/conf.d 2>/dev/null \
                | sort -u
        )
        if test "\${#enabled_configs[@]}" -ne 1; then
            echo "Expected one active Nginx virtual host for \$certificate_domain, found \${#enabled_configs[@]}. IPv6 was not changed." >&2
            exit 60
        fi
        nginx_config="\$(readlink -f -- "\${enabled_configs[0]}")"
        case "\$nginx_config" in /etc/nginx/*) ;; *) echo 'Invalid Nginx configuration path.' >&2; exit 60;; esac
        install -d -o root -g root -m 0700 /var/lib/pelican/.pdm-backups/nginx
        backup="/var/lib/pelican/.pdm-backups/nginx/\$(basename "\$nginx_config").\$(date -u +%Y%m%dT%H%M%SZ).bak"
        cp --preserve=mode,ownership,timestamps -- "\$nginx_config" "\$backup"
        temporary="\$(mktemp "\${nginx_config}.pdm.XXXXXX")"
        trap 'rm -f -- "\$temporary"' EXIT
        awk '
            BEGIN { added = 0 }
            {
                print
                if (! added && \$0 ~ /^[[:space:]]*listen[[:space:]]+443([[:space:]][^;]*)?;/) {
                    match(\$0, /^[[:space:]]*/)
                    indent = substr(\$0, RSTART, RLENGTH)
                    http2 = \$0 ~ /(^|[[:space:]])http2([[:space:];]|$)/ ? " http2" : ""
                    print indent "listen [::]:443 ssl" http2 ";"
                    added = 1
                }
            }
            END { if (! added) exit 61 }
        ' "\$nginx_config" > "\$temporary" || {
            echo 'No unambiguous IPv4 HTTPS listener was found to supplement with IPv6.' >&2
            exit 61
        }
        chown --reference="\$nginx_config" "\$temporary"
        chmod --reference="\$nginx_config" "\$temporary"
        mv -f -- "\$temporary" "\$nginx_config"
        trap - EXIT
        if ! nginx -t; then
            cp --preserve=mode,ownership,timestamps -- "\$backup" "\$nginx_config"
            nginx -t
            echo 'The IPv6 listener produced an invalid Nginx configuration; the backup was restored.' >&2
            exit 62
        fi
        systemctl reload nginx
    fi
    ss -H -lnt6 '( sport = :443 )' 2>/dev/null | grep -q . || {
        echo 'Nginx is still not listening on IPv6 port 443.' >&2
        exit 63
    }
fi
nginx -t
systemctl reload nginx
expected_fingerprint="\$(openssl x509 -in "/etc/letsencrypt/live/\${certificate_domain}/fullchain.pem" -noout -fingerprint -sha256 | sed 's/^sha256 Fingerprint=//;s/^SHA256 Fingerprint=//;s/://g' | tr '[:upper:]' '[:lower:]')"
served_fingerprint="\$(printf '' | openssl s_client -connect 127.0.0.1:443 -servername "\$certificate_domain" 2>/dev/null | openssl x509 -noout -fingerprint -sha256 | sed 's/^sha256 Fingerprint=//;s/^SHA256 Fingerprint=//;s/://g' | tr '[:upper:]' '[:lower:]')"
test -n "\$expected_fingerprint"
test "\$served_fingerprint" = "\$expected_fingerprint" || {
    echo 'Nginx is not serving the newly installed Let’s Encrypt certificate.' >&2
    exit 58
}
BASH;
    }
}
