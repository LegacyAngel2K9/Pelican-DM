<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Entities\CredentialException;
use App\Entities\CredentialNotFoundException;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;

final class CloudflareAccountsController extends BaseController
{
    public function new(): string
    {
        return view('credentials/cloudflare_form', [
            'user'    => Services::authService()->currentUser(),
            'account' => null,
        ]);
    }

    public function create(): RedirectResponse
    {
        $name = trim($this->postString('name'));

        try {
            Services::cloudflareAccountService()->create(
                $this->userId(),
                $name,
                $this->postString('api_token'),
                $this->request->getIPAddress(),
                $this->postString('account_identifier'),
            );
        } catch (CredentialException $exception) {
            service('session')->setFlashdata('error', $exception->getMessage());
            service('session')->setFlashdata('safe_input', [
                'name'               => $name,
                'account_identifier' => trim($this->postString('account_identifier')),
            ]);

            return redirect()->to(site_url('credentials/cloudflare/new'));
        }

        return redirect()->to(site_url('credentials'))->with('success', 'The Cloudflare account has been stored encrypted.');
    }

    public function edit(string $accountId): string
    {
        try {
            $account = Services::cloudflareAccountService()->findForUser((int) $accountId, $this->userId());
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('credentials/cloudflare_form', [
            'user'    => Services::authService()->currentUser(),
            'account' => $account,
        ]);
    }

    public function update(string $accountId): RedirectResponse
    {
        $accountId = (int) $accountId;

        try {
            Services::cloudflareAccountService()->update(
                $accountId,
                $this->userId(),
                trim($this->postString('name')),
                $this->postString('api_token'),
                $this->request->getIPAddress(),
                $this->postString('account_identifier'),
            );
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials/cloudflare/' . $accountId . '/edit'))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('credentials'))->with('success', 'The Cloudflare account has been updated.');
    }

    public function delete(string $accountId): RedirectResponse
    {
        try {
            Services::cloudflareAccountService()->delete((int) $accountId, $this->userId(), $this->request->getIPAddress());
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials'))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('credentials'))->with('success', 'The Cloudflare account has been deleted.');
    }

    public function validateConnection(string $accountId): RedirectResponse
    {
        $accountId = (int) $accountId;
        try {
            $result = Services::cloudflareConnectionService()->validateForUser(
                $accountId, $this->userId(), $this->request->getIPAddress(),
            );
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials'))->with('error', $exception->getMessage());
        }

        $permission = 'The token, zones, and DNS read access have been verified. DNS Write is checked during an explicitly confirmed operation.';
        return redirect()->to(site_url('credentials'))->with(
            'success', 'The Cloudflare token is active and ' . $result['zone_count'] . ' zones were read. ' . $permission,
        );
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
