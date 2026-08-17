<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\HTTP\RedirectResponse;
use Config\ExternalConfiguration;
use Config\Services;
use DomainException;
use Throwable;

final class AuthController extends BaseController
{
    public function loginForm(): string
    {
        return view('auth/login');
    }

    public function login(): RedirectResponse
    {
        $email    = (string) $this->request->getPost('email');
        $password = (string) $this->request->getPost('password');

        if (! $this->validateData(
            ['email' => $email, 'password' => $password],
            [
                'email'    => 'required|valid_email|max_length[254]',
                'password' => 'required|max_length[4096]',
            ],
        )) {
            service('session')->setFlashdata('error', 'Enter a valid email address and password.');

            return redirect()->to(site_url('login'));
        }

        $result = Services::authService()->attempt($email, $password, $this->request->getIPAddress());

        if (! $result->successful) {
            service('session')->setFlashdata('error', $result->message);

            return redirect()->to(site_url('login'));
        }

        return redirect()->to(site_url('dashboard'));
    }

    public function registerForm(): string|RedirectResponse
    {
        if (! $this->publicRegistrationEnabled()) {
            return redirect()->to(site_url('login'))->with('error', 'New account registration is disabled.');
        }

        return view('auth/register');
    }

    public function register(): RedirectResponse
    {
        if (! $this->publicRegistrationEnabled()) {
            return redirect()->to(site_url('login'))->with('error', 'New account registration is disabled.');
        }

        $input = [
            'display_name'     => trim((string) $this->request->getPost('display_name')),
            'email'            => trim((string) $this->request->getPost('email')),
            'password'         => (string) $this->request->getPost('password'),
            'password_confirm' => (string) $this->request->getPost('password_confirm'),
        ];

        $rules = [
            'display_name'     => 'required|min_length[2]|max_length[120]',
            'email'            => 'required|valid_email|max_length[254]',
            'password'         => 'required|min_length[12]|max_length[4096]',
            'password_confirm' => 'required|matches[password]',
        ];

        if (! $this->validateData($input, $rules)) {
            service('session')->setFlashdata('errors', $this->validator?->getErrors() ?? []);
            service('session')->setFlashdata('safe_input', [
                'display_name' => $input['display_name'],
                'email'        => $input['email'],
            ]);

            return redirect()->to(site_url('register'));
        }

        try {
            Services::authService()->register(
                $input['email'],
                $input['display_name'],
                $input['password'],
                'customer',
                ipAddress: $this->request->getIPAddress(),
            );
        } catch (DomainException $exception) {
            service('session')->setFlashdata('error', $exception->getMessage());

            return redirect()->to(site_url('register'));
        } catch (Throwable) {
            service('session')->setFlashdata('error', 'The account could not be created. Try again later.');

            return redirect()->to(site_url('register'));
        }

        $login = Services::authService()->attempt(
            $input['email'],
            $input['password'],
            $this->request->getIPAddress(),
        );

        if (! $login->successful) {
            return redirect()->to(site_url('login'))->with('success', 'Your account has been created. You can now sign in.');
        }

        return redirect()->to(site_url('dashboard'))->with('success', 'Welcome! Your account has been created.');
    }

    public function logout(): RedirectResponse
    {
        Services::authService()->logout($this->request->getIPAddress());

        return redirect()->to(site_url('login'))->with('success', 'You have been signed out.');
    }

    private function publicRegistrationEnabled(): bool
    {
        $value = ExternalConfiguration::section('app')['publicRegistration'] ?? true;

        return $value === true;
    }
}
