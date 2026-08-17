<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Entities\CredentialException;
use App\Entities\CredentialNotFoundException;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;

final class PelicanPanelsController extends BaseController
{
    public function new(): string
    {
        return view('credentials/panel_form', [
            'user'  => Services::authService()->currentUser(),
            'panel' => null,
        ]);
    }

    public function create(): RedirectResponse
    {
        $safeInput = [
            'name'     => trim($this->postString('name')),
            'base_url' => trim($this->postString('base_url')),
        ];

        try {
            Services::pelicanPanelService()->create(
                $this->userId(),
                $safeInput['name'],
                $safeInput['base_url'],
                $this->postString('application_api_key'),
                $this->request->getIPAddress(),
            );
        } catch (CredentialException $exception) {
            service('session')->setFlashdata('error', $exception->getMessage());
            service('session')->setFlashdata('safe_input', $safeInput);

            return redirect()->to(site_url('credentials/panels/new'));
        }

        return redirect()->to(site_url('credentials'))->with('success', 'Pelican Panel has been stored encrypted.');
    }

    public function show(string $panelId): string
    {
        try {
            $panel = Services::pelicanPanelConnectionService()->detailsForUser((int) $panelId, $this->userId());
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('credentials/panel_show', [
            'user'  => Services::authService()->currentUser(),
            'panel' => $panel,
        ]);
    }

    public function edit(string $panelId): string
    {
        try {
            $panel = Services::pelicanPanelService()->findForUser((int) $panelId, $this->userId());
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('credentials/panel_form', [
            'user'  => Services::authService()->currentUser(),
            'panel' => $panel,
        ]);
    }

    public function update(string $panelId): RedirectResponse
    {
        $panelId = (int) $panelId;

        try {
            Services::pelicanPanelService()->update(
                $panelId,
                $this->userId(),
                trim($this->postString('name')),
                trim($this->postString('base_url')),
                $this->postString('application_api_key'),
                $this->request->getIPAddress(),
            );
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials/panels/' . $panelId . '/edit'))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('credentials'))->with('success', 'Pelican Panel has been updated.');
    }

    public function delete(string $panelId): RedirectResponse
    {
        try {
            Services::pelicanPanelService()->delete((int) $panelId, $this->userId(), $this->request->getIPAddress());
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials'))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('credentials'))->with('success', 'Pelican Panel has been deleted.');
    }

    public function validateConnection(string $panelId): RedirectResponse
    {
        $panelId = (int) $panelId;

        try {
            $details = Services::pelicanPanelConnectionService()->validateAndSynchronize(
                $panelId,
                $this->userId(),
                $this->request->getIPAddress(),
            );
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials/panels/' . $panelId))->with('error', $exception->getMessage());
        }

        $message = $details['connection_status'] === 'connected'
            ? 'The Panel connection, TLS, and all required API permissions have been validated.'
            : 'The Panel responded, but some API permissions could not be confirmed. See the details below.';

        return redirect()->to(site_url('credentials/panels/' . $panelId))->with('success', $message);
    }

    public function assignServer(string $panelId): RedirectResponse
    {
        $panelId = (int) $panelId;
        $serverInput = trim($this->postString('server_id'));

        try {
            Services::pelicanPanelConnectionService()->assignPanelServer(
                $panelId,
                $this->userId(),
                $serverInput === '' ? null : (int) $serverInput,
                $this->request->getIPAddress(),
            );
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials/panels/' . $panelId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('credentials/panels/' . $panelId))->with('success', 'The Panel server link was saved without remote changes.');
    }

    public function assignNodeServer(string $panelId, string $remoteNodeId): RedirectResponse
    {
        $panelId = (int) $panelId;
        $serverInput = trim($this->postString('server_id'));

        try {
            Services::pelicanPanelConnectionService()->assignNodeServer(
                $panelId,
                (int) $remoteNodeId,
                $this->userId(),
                $serverInput === '' ? null : (int) $serverInput,
                $this->request->getIPAddress(),
            );
        } catch (CredentialNotFoundException) {
            throw PageNotFoundException::forPageNotFound();
        } catch (CredentialException $exception) {
            return redirect()->to(site_url('credentials/panels/' . $panelId))->with('error', $exception->getMessage());
        }

        return redirect()->to(site_url('credentials/panels/' . $panelId))->with('success', 'The Node server link was saved without remote changes.');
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
