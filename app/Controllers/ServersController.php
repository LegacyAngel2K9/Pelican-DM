<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Entities\ServerException;
use App\Entities\ServerNotFoundException;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;

final class ServersController extends BaseController
{
    public function index(): string
    {
        $overview = Services::dashboardService()->overviewForUser($this->userId());

        return view('servers/index', [
            'user'    => Services::authService()->currentUser(),
            'servers' => $overview['servers'],
            'metrics' => $overview['metrics'],
        ]);
    }

    public function new(): string
    {
        return view('servers/form', $this->formData(null));
    }

    public function create(): RedirectResponse
    {
        $input = $this->safeInput();

        try {
            $serverId = Services::serverService()->create(
                $this->userId(),
                $input + ['sudo_password' => $this->postString('sudo_password')],
                $this->request->getIPAddress(),
            );
        } catch (ServerException $exception) {
            service('session')->setFlashdata('safe_input', $input);

            return redirect()->to(site_url('servers/new'))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('servers/' . $serverId))->with(
            'success',
            'The server has been registered as unprovisioned. Confirm the SSH fingerprint as the next step.',
        );
    }

    public function show(string $serverId): string
    {
        return view('servers/show', $this->showData((int) $serverId));
    }

    public function edit(string $serverId): string
    {
        try {
            $server = Services::serverService()->findForUser((int) $serverId, $this->userId());
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('servers/form', $this->formData($server));
    }

    public function update(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;

        try {
            Services::serverService()->update(
                $serverId,
                $this->userId(),
                $this->safeInput() + [
                    'sudo_password'       => $this->postString('sudo_password'),
                    'clear_sudo_password' => $this->postString('clear_sudo_password') === '1',
                ],
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException $exception) {
            return redirect()->to(site_url('servers/' . $serverId . '/edit'))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('servers/' . $serverId))->with('success', 'The server has been updated.');
    }

    public function delete(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;

        try {
            $server = Services::serverService()->findForUser($serverId, $this->userId());
            if (! hash_equals((string) $server['name'], trim($this->postString('confirmation_name')))) {
                return redirect()->to(site_url('servers/' . $serverId . '#tab-settings'))->with('error', 'Enter the exact server name to confirm deletion.');
            }
            Services::serverService()->delete($serverId, $this->userId(), $this->request->getIPAddress());
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException $exception) {
            return redirect()->to(site_url('servers'))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('servers'))->with('success', 'The server has been deleted.');
    }

    public function discoverFingerprint(string $serverId): string|RedirectResponse
    {
        $serverId = (int) $serverId;

        try {
            $candidate = Services::sshHostKeyService()->discoverForUser($serverId, $this->userId());
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return view('servers/show', $this->showData($serverId) + ['fingerprintCandidate' => $candidate]);
    }

    public function trustFingerprint(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;

        try {
            Services::sshHostKeyService()->trustForUser(
                $serverId,
                $this->userId(),
                $this->postString('fingerprint'),
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('servers/' . $serverId))->with('success', 'The SSH host fingerprint has been explicitly trusted.');
    }

    public function testSsh(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;

        try {
            Services::sshHostKeyService()->testConnectionForUser(
                $serverId,
                $this->userId(),
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('servers/' . $serverId))->with('success', 'The SSH connection and authentication have been verified.');
    }

    public function queuePreflight(string $serverId): RedirectResponse
    {
        $serverId=(int)$serverId;
        try{$jobId=Services::jobQueueService()->enqueuePreflight($this->userId(),$serverId,$this->request->getIPAddress());}
        catch(ServerException|\App\Entities\JobException $exception){return redirect()->to(site_url('servers/'.$serverId))->with('error',$exception->getMessage());}
        return redirect()->to(site_url('jobs/'.$jobId))->with('success','Preflight has been queued.');
    }

    public function queueStatusRefresh(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;
        try {
            $jobId = Services::jobQueueService()->enqueueStatusRefresh(
                $this->userId(),
                $serverId,
                $this->request->getIPAddress(),
            );
        } catch (ServerException|\App\Entities\JobException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('jobs/' . $jobId))->with('success', 'The read-only status refresh has been queued.');
    }

    public function updateDeploymentRole(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;

        try {
            Services::serverService()->updateDeploymentRole(
                $serverId,
                $this->userId(),
                $this->postString('deployment_role'),
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('servers/' . $serverId))->with('success', 'The server role has been updated. No installation or uninstallation was started.');
    }

    public function queuePanelInstallation(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;

        if ($this->postString('confirm_install') !== '1') {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', 'Confirm that Panel should be installed on the server.');
        }

        try {
            $jobId = Services::panelInstallationService()->queueForUser(
                $serverId,
                $this->userId(),
                [
                    'admin_email'                 => $this->postString('admin_email'),
                    'admin_username'              => $this->postString('admin_username'),
                    'admin_password'              => $this->postString('admin_password'),
                    'admin_password_confirmation' => $this->postString('admin_password_confirmation'),
                ],
                $this->request->getIPAddress(),
            );
        } catch (ServerException|\App\Entities\JobException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('jobs/' . $jobId))->with('success', 'The Panel installation has been queued.');
    }

    public function queuePanelUpdate(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;
        if ($this->postString('confirm_update_panel') !== '1') {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', 'Explicitly confirm the Panel update.');
        }
        try {
            $jobId = Services::panelUpdateService()->queueForUser(
                $serverId, $this->userId(), $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException|\App\Entities\JobException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('jobs/' . $jobId))->with(
            'success', 'The Panel update has been queued with application and database backups.',
        );
    }

    public function updateAutomaticUpdatePolicy(string $serverId, string $component): RedirectResponse
    {
        $serverId = (int) $serverId;

        try {
            Services::automaticUpdateService()->savePolicyForUser(
                $serverId,
                $this->userId(),
                $component,
                $this->postString('auto_update') === '1',
                $this->postString('auto_update_time'),
                $this->postString('auto_update_timezone'),
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException|\App\Entities\JobException|\InvalidArgumentException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('servers/' . $serverId))->with(
            'success',
            'The automatic update policy has been saved. No remote operation was started.',
        );
    }

    public function queueNodeCreation(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;

        if ($this->postString('confirm_create_node') !== '1') {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', 'Explicitly confirm that the node should be created in the selected production Panel.');
        }

        try {
            $jobId = Services::pelicanNodeProvisioningService()->queueForUser(
                $serverId,
                $this->userId(),
                [
                    'pelican_panel_id' => $this->postString('pelican_panel_id'),
                    'display_name' => $this->postString('display_name'),
                    'fqdn' => $this->postString('fqdn'),
                    'daemon_listen_port' => $this->postString('daemon_listen_port'),
                    'daemon_sftp_port' => $this->postString('daemon_sftp_port'),
                ],
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException|\App\Entities\JobException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('jobs/' . $jobId))->with('success', 'Node creation has been queued. The worker revalidates everything before changing Panel.');
    }

    public function queueWingsInstallation(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;
        if ($this->postString('confirm_install_wings') !== '1') {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', 'Explicitly confirm that Wings should be installed on the production server.');
        }
        try {
            $jobId = Services::wingsLifecycleService()->queueInstallForUser(
                $serverId,
                $this->userId(),
                $this->postString('acme_email'),
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException|\App\Entities\JobException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('jobs/' . $jobId))->with('success', 'The Wings installation has been queued. The worker revalidates everything before changing the server.');
    }

    public function queueWingsUpdate(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;
        if ($this->postString('confirm_update_wings') !== '1') {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', 'Explicitly confirm that the Wings binary should be updated.');
        }
        try {
            $jobId = Services::wingsLifecycleService()->queueUpdateForUser(
                $serverId,
                $this->userId(),
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException|\App\Entities\JobException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('jobs/' . $jobId))->with('success', 'The Wings update has been queued with a binary backup and rollback.');
    }

    public function queueDnsConfiguration(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;
        if ($this->postString('confirm_dns') !== '1') {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', 'Explicitly confirm the Cloudflare DNS changes.');
        }
        try {
            $jobId = Services::dnsSslManagementService()->queueDnsForUser(
                $serverId, $this->userId(), $this->postString('proxied') === '1',
                $this->postString('verify_renewal') === '1', $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException|\App\Entities\JobException|\App\Entities\CredentialException|\App\Cloudflare\Api\CloudflareApiException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }
        return redirect()->to(site_url('jobs/' . $jobId))->with(
            'success', 'The Cloudflare DNS/SSL operation has been queued. The worker revalidates conflicts before changing records.',
        );
    }

    public function queueSslConfiguration(string $serverId): RedirectResponse
    {
        $serverId = (int) $serverId;
        if ($this->postString('confirm_ssl_configuration') !== '1') {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', 'Confirm the SSL setup.');
        }
        try {
            $jobId = Services::dnsSslManagementService()->queueSslConfigurationForUser(
                $serverId,
                $this->userId(),
                $this->postString('acme_email'),
                $this->postString('verify_renewal') === '1',
                $this->request->getIPAddress(),
            );
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (ServerException|\App\Entities\JobException $exception) {
            return redirect()->to(site_url('servers/' . $serverId))->with('error', $exception->getMessage());
        }
        return redirect()->to(site_url('jobs/' . $jobId))->with('success', 'The Certbot SSL setup has been queued.');
    }

    /** @return array<string, mixed> */
    private function formData(?array $server): array
    {
        $userId = $this->userId();

        return [
            'user'                => Services::authService()->currentUser(),
            'server'              => $server,
            'sshCredentials'      => Services::sshCredentialService()->listForUser($userId),
            'cloudflareAccounts'  => Services::cloudflareAccountService()->listForUser($userId),
        ];
    }

    /** @return array<string, mixed> */
    private function showData(int $serverId): array
    {
        try {
            $userId = $this->userId();
            $server = Services::serverService()->findForUser($serverId, $userId);
            $wantsPanel = in_array($server['deployment_role'], ['panel', 'panel_node'], true);
            $wantsNode = in_array($server['deployment_role'], ['node', 'panel_node'], true);

            return [
                'user'                => Services::authService()->currentUser(),
                'server'              => $server,
                'trustedFingerprint'  => Services::sshHostKeyService()->trustedForUser($serverId, $userId),
                'latestPreflight'     => Services::preflightService()->latestForUser($serverId, $userId),
                'runtimeStatus'       => Services::serverStatusRefreshService()->statusForUser($serverId, $userId),
                'panelComponent'      => $panelComponent = $wantsPanel ? Services::pelicanComponentStateService()->statusForUser($serverId, $userId, 'panel') : null,
                'wingsComponent'      => $wingsComponent = $wantsNode ? Services::pelicanComponentStateService()->statusForUser($serverId, $userId, 'wings') : null,
                'sshCredentials'      => Services::sshCredentialService()->listForUser($userId),
                'cloudflareAccounts'  => Services::cloudflareAccountService()->listForUser($userId),
                'nodeProvisioning'    => $wantsNode ? Services::pelicanNodeProvisioningService()->pageStateForUser($serverId, $userId) : null,
                'wingsLifecycle'      => $wantsNode ? Services::wingsLifecycleService()->pageStateForUser($serverId, $userId) : null,
                'panelUpdate'         => $wantsPanel ? Services::panelUpdateService()->pageStateForUser($serverId, $userId) : null,
                'panelAutoUpdate'     => $wantsPanel && is_array($panelComponent)
                    ? Services::automaticUpdateService()->policyStateForUser($serverId, $userId, 'panel') : null,
                'wingsAutoUpdate'     => $wantsNode && is_array($wingsComponent)
                    ? Services::automaticUpdateService()->policyStateForUser($serverId, $userId, 'wings') : null,
                'updateHistory'       => Services::updateHistoryService()->listForUser($serverId, $userId),
                'serverJobs'          => Services::dashboardService()->jobsForServer($serverId, $userId),
                'dnsSsl'              => Services::dnsSslManagementService()->pageStateForUser($serverId, $userId),
            ];
        } catch (ServerNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        }
    }

    /** @return array<string, string> */
    private function safeInput(): array
    {
        return [
            'name'                  => trim($this->postString('name')),
            'host'                  => trim($this->postString('host')),
            'deployment_role'       => trim($this->postString('deployment_role')),
            'ssh_port'              => trim($this->postString('ssh_port')),
            'ssh_credential_id'     => trim($this->postString('ssh_credential_id')),
            'domain'                => trim($this->postString('domain')),
            'cloudflare_account_id' => trim($this->postString('cloudflare_account_id')),
            'timezone'              => trim($this->postString('timezone')),
            'notes'                 => trim($this->postString('notes')),
        ];
    }

    private function userId(): int
    {
        $userId = Services::authService()->userId();

        if ($userId === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $userId;
    }
}
