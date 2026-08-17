<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Entities\CredentialException;
use App\Entities\CredentialNotFoundException;
use App\Entities\SshAuthenticationType;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;

final class SshCredentialsController extends BaseController
{
    public function new(): string
    {
        return view('credentials/ssh_form', [
            'user'        => Services::authService()->currentUser(),
            'credential'  => null,
            'authTypes'   => SshAuthenticationType::cases(),
        ]);
    }

    public function create(): RedirectResponse
    {
        $safeInput = $this->safeInput();

        try {
            Services::sshCredentialService()->create(
                $this->userId(),
                $safeInput['name'],
                $safeInput['ssh_username'],
                (int) $safeInput['ssh_port'],
                $safeInput['auth_type'],
                $this->secretPost('password'),
                $this->secretPost('private_key'),
                $this->secretPost('private_key_passphrase'),
                $this->request->getIPAddress(),
            );
        } catch (CredentialException $exception) {
            service('session')->setFlashdata('error', $exception->getMessage());
            service('session')->setFlashdata('safe_input', $safeInput);

            return redirect()->to(site_url('credentials/ssh/new'));
        }

        return redirect()->to(site_url('credentials'))->with('success', 'The SSH credential has been stored encrypted.');
    }

    public function edit(string $credentialId): string
    {
        try {
            $credential = Services::sshCredentialService()->findForUser((int) $credentialId, $this->userId());
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('credentials/ssh_form', [
            'user'       => Services::authService()->currentUser(),
            'credential' => $credential,
            'authTypes'  => SshAuthenticationType::cases(),
        ]);
    }

    public function update(string $credentialId): RedirectResponse
    {
        $credentialId = (int) $credentialId;
        $safeInput    = $this->safeInput();

        try {
            Services::sshCredentialService()->update(
                $credentialId,
                $this->userId(),
                $safeInput['name'],
                $safeInput['ssh_username'],
                (int) $safeInput['ssh_port'],
                $safeInput['auth_type'],
                $this->secretPost('password'),
                $this->secretPost('private_key'),
                $this->secretPost('private_key_passphrase'),
                $this->request->getIPAddress(),
            );
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            service('session')->setFlashdata('error', $exception->getMessage());

            return redirect()->to(site_url('credentials/ssh/' . $credentialId . '/edit'));
        }

        return redirect()->to(site_url('credentials'))->with('success', 'The SSH credential has been updated.');
    }

    public function delete(string $credentialId): RedirectResponse
    {
        try {
            Services::sshCredentialService()->delete(
                (int) $credentialId,
                $this->userId(),
                $this->request->getIPAddress(),
            );
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials'))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('credentials'))->with('success', 'The SSH credential has been deleted.');
    }

    /** @return array{name: string, ssh_username: string, ssh_port: string, auth_type: string} */
    private function safeInput(): array
    {
        return [
            'name'         => trim($this->postString('name')),
            'ssh_username' => trim($this->postString('ssh_username')),
            'ssh_port'     => trim($this->postString('ssh_port')),
            'auth_type'    => trim($this->postString('auth_type')),
        ];
    }

    private function secretPost(string $field): string
    {
        return $this->postString($field);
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
