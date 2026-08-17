<?php

declare(strict_types=1);

namespace App\Provisioning\Pelican;

use App\Entities\ServerException;
use App\Provisioning\SSH\SshSessionInterface;
use UnexpectedValueException;

final class PelicanVersionDetector
{
    public const PANEL_PATH = '/var/www/pelican';
    public const WINGS_PATH = '/usr/local/bin/wings';

    private const DISCOVERY_MARKER = 'PDM_PELICAN_DISCOVERY_V1';

    private const DISCOVERY_COMMAND = <<<'SH'
printf 'PDM_PELICAN_DISCOVERY_V1\n'

panel_path='/var/www/pelican'
panel_state='absent'
panel_version=''
panel_queue_service='not_found'
if test -e "$panel_path"; then
    if test -f "$panel_path/artisan" && test -f "$panel_path/composer.json" && grep -Eq '"name"[[:space:]]*:[[:space:]]*"(pelican-dev|pelican)/panel"' "$panel_path/composer.json"; then
        panel_state='installed'
        if test -r "$panel_path/config/app.php"; then
            panel_version="$(sed -n "s/^[[:space:]]*'version'[[:space:]]*=>[[:space:]]*'\([^']*\)'.*/\1/p" "$panel_path/config/app.php" | head -n 1)"
        fi
        if { test -z "$panel_version" || test "$panel_version" = 'canary'; } && test -s "$panel_path/.pdm-release"; then
            panel_version="$(sed -n '1p' "$panel_path/.pdm-release")"
        fi
    else
        panel_state='incomplete'
    fi
fi
if command -v systemctl >/dev/null 2>&1; then
    if systemctl is-active --quiet pelican-queue.service 2>/dev/null; then
        panel_queue_service='active'
    elif test "$(systemctl show pelican-queue.service -p LoadState --value 2>/dev/null)" != 'not-found'; then
        panel_queue_service='inactive'
    fi
fi
printf 'panel_state=%s\n' "$panel_state"
printf 'panel_version_b64='; printf '%s' "$panel_version" | base64 | tr -d '\n'; printf '\n'
printf 'panel_service=%s\n' "$panel_queue_service"

wings_binary=''
if command -v wings >/dev/null 2>&1; then
    wings_binary="$(command -v wings)"
elif test -x /usr/local/bin/wings; then
    wings_binary='/usr/local/bin/wings'
fi
wings_config='absent'
if test -s /etc/pelican/config.yml; then wings_config='present'; fi
wings_service='not_found'
if command -v systemctl >/dev/null 2>&1; then
    if systemctl is-active --quiet wings.service 2>/dev/null; then
        wings_service='active'
    elif test "$(systemctl show wings.service -p LoadState --value 2>/dev/null)" != 'not-found'; then
        wings_service='inactive'
    fi
fi
wings_version=''
if test -n "$wings_binary"; then
    wings_version="$("$wings_binary" version 2>/dev/null | sed -n 's/^wings v\([^[:space:]]*\).*$/\1/p' | head -n 1)"
fi
if test -z "$wings_binary" && test "$wings_config" = 'absent' && test "$wings_service" = 'not_found'; then
    wings_state='absent'
elif test -n "$wings_binary" && test -n "$wings_version" && test "$wings_config" = 'present'; then
    wings_state='installed'
else
    wings_state='incomplete'
fi
printf 'wings_state=%s\n' "$wings_state"
printf 'wings_version_b64='; printf '%s' "$wings_version" | base64 | tr -d '\n'; printf '\n'
printf 'wings_service=%s\n' "$wings_service"
printf 'wings_config=%s\n' "$wings_config"
SH;

    /**
     * @return array{
     *     panel: array{component:string,state:string,version:?string,installation_path:string,service_status:string,config_status:string},
     *     wings: array{component:string,state:string,version:?string,installation_path:string,service_status:string,config_status:string}
     * }
     */
    public function inspect(SshSessionInterface $session): array
    {
        $result = $session->execute(self::DISCOVERY_COMMAND, 90);

        if ($result->exitStatus !== null && $result->exitStatus !== 0) {
            throw new ServerException('Pelican components could not be detected without changing the server.');
        }

        try {
            return $this->parse($result->output);
        } catch (UnexpectedValueException $exception) {
            throw new ServerException('The server returned an invalid Pelican discovery result.', previous: $exception);
        }
    }

    /**
     * @return array{
     *     panel: array{component:string,state:string,version:?string,installation_path:string,service_status:string,config_status:string},
     *     wings: array{component:string,state:string,version:?string,installation_path:string,service_status:string,config_status:string}
     * }
     */
    public function parse(string $output): array
    {
        $lines = preg_split('/\R/', trim($output)) ?: [];

        if (($lines[0] ?? null) !== self::DISCOVERY_MARKER) {
            throw new UnexpectedValueException('The Pelican discovery marker is missing.');
        }

        $values = [];

        foreach (array_slice($lines, 1) as $line) {
            if (! preg_match('/\A([a-z0-9_]+)=(.*)\z/', $line, $matches)) {
                continue;
            }

            $values[$matches[1]] = trim($matches[2]);
        }

        $panelState = $this->state($values['panel_state'] ?? null);
        $wingsState = $this->state($values['wings_state'] ?? null);
        $panelService = $this->serviceState($values['panel_service'] ?? null);
        $wingsService = $this->serviceState($values['wings_service'] ?? null);
        $wingsConfig = $values['wings_config'] ?? null;

        if (! in_array($wingsConfig, ['present', 'absent'], true)) {
            throw new UnexpectedValueException('Invalid Wings configuration status.');
        }

        return [
            'panel' => [
                'component'        => 'panel',
                'state'            => $panelState,
                'version'          => $this->version($values['panel_version_b64'] ?? null),
                'installation_path'=> self::PANEL_PATH,
                'service_status'   => $panelService,
                'config_status'    => $panelState === 'installed' ? 'present' : 'absent',
            ],
            'wings' => [
                'component'        => 'wings',
                'state'            => $wingsState,
                'version'          => $this->version($values['wings_version_b64'] ?? null),
                'installation_path'=> self::WINGS_PATH,
                'service_status'   => $wingsService,
                'config_status'    => $wingsConfig,
            ],
        ];
    }

    private function state(?string $state): string
    {
        if (! in_array($state, ['absent', 'installed', 'incomplete'], true)) {
            throw new UnexpectedValueException('Invalid Pelican component status.');
        }

        return $state;
    }

    private function serviceState(?string $state): string
    {
        if (! in_array($state, ['active', 'inactive', 'not_found'], true)) {
            throw new UnexpectedValueException('Invalid Pelican service status.');
        }

        return $state;
    }

    private function version(?string $encoded): ?string
    {
        if (! is_string($encoded) || preg_match('/\A[A-Za-z0-9+\/=]*\z/', $encoded) !== 1) {
            throw new UnexpectedValueException('Invalid base64-encoded version.');
        }

        $decoded = base64_decode($encoded, true);

        if (! is_string($decoded)) {
            throw new UnexpectedValueException('The Pelican version could not be decoded.');
        }

        $version = trim($decoded);

        if ($version === '') {
            return null;
        }

        if (strlen($version) > 191 || preg_match('/\A[vV]?[0-9A-Za-z][0-9A-Za-z.+() _-]*\z/', $version) !== 1) {
            throw new UnexpectedValueException('The Pelican version has an invalid format.');
        }

        return preg_replace('/\Av(?=\d)/i', '', $version) ?: $version;
    }
}
