<?php

declare(strict_types=1);

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->get('/', 'Home::index');

$routes->group('', ['filter' => 'guest'], static function (RouteCollection $routes): void {
    $routes->get('login', 'AuthController::loginForm');
    $routes->post('login', 'AuthController::login');
    $routes->get('register', 'AuthController::registerForm');
    $routes->post('register', 'AuthController::register');
});

$routes->group('', ['filter' => 'auth'], static function (RouteCollection $routes): void {
    $routes->get('dashboard', 'DashboardController::index');
    $routes->post('logout', 'AuthController::logout');

    $routes->get('credentials', 'CredentialDashboardController::index');

    $routes->get('credentials/ssh/new', 'SshCredentialsController::new');
    $routes->post('credentials/ssh', 'SshCredentialsController::create');
    $routes->get('credentials/ssh/(:num)/edit', 'SshCredentialsController::edit/$1');
    $routes->post('credentials/ssh/(:num)', 'SshCredentialsController::update/$1');
    $routes->post('credentials/ssh/(:num)/delete', 'SshCredentialsController::delete/$1');

    $routes->get('credentials/cloudflare/new', 'CloudflareAccountsController::new');
    $routes->post('credentials/cloudflare', 'CloudflareAccountsController::create');
    $routes->get('credentials/cloudflare/(:num)/edit', 'CloudflareAccountsController::edit/$1');
    $routes->post('credentials/cloudflare/(:num)', 'CloudflareAccountsController::update/$1');
    $routes->post('credentials/cloudflare/(:num)/validate', 'CloudflareAccountsController::validateConnection/$1');
    $routes->post('credentials/cloudflare/(:num)/delete', 'CloudflareAccountsController::delete/$1');

    $routes->get('credentials/panels/new', 'PelicanPanelsController::new');
    $routes->post('credentials/panels', 'PelicanPanelsController::create');
    $routes->get('credentials/panels/(:num)', 'PelicanPanelsController::show/$1');
    $routes->get('credentials/panels/(:num)/edit', 'PelicanPanelsController::edit/$1');
    $routes->post('credentials/panels/(:num)', 'PelicanPanelsController::update/$1');
    $routes->post('credentials/panels/(:num)/validate', 'PelicanPanelsController::validateConnection/$1');
    $routes->post('credentials/panels/(:num)/server', 'PelicanPanelsController::assignServer/$1');
    $routes->post('credentials/panels/(:num)/nodes/(:num)/server', 'PelicanPanelsController::assignNodeServer/$1/$2');
    $routes->post('credentials/panels/(:num)/delete', 'PelicanPanelsController::delete/$1');

    $routes->get('servers', 'ServersController::index');
    $routes->get('servers/new', 'ServersController::new');
    $routes->post('servers', 'ServersController::create');
    $routes->get('servers/(:num)', 'ServersController::show/$1');
    $routes->get('servers/(:num)/edit', 'ServersController::edit/$1');
    $routes->post('servers/(:num)', 'ServersController::update/$1');
    $routes->post('servers/(:num)/delete', 'ServersController::delete/$1');
    $routes->post('servers/(:num)/ssh/discover', 'ServersController::discoverFingerprint/$1');
    $routes->post('servers/(:num)/ssh/trust', 'ServersController::trustFingerprint/$1');
    $routes->post('servers/(:num)/ssh/test', 'ServersController::testSsh/$1');
    $routes->post('servers/(:num)/preflight', 'ServersController::queuePreflight/$1');
    $routes->post('servers/(:num)/refresh-status', 'ServersController::queueStatusRefresh/$1');
    $routes->post('servers/(:num)/deployment-role', 'ServersController::updateDeploymentRole/$1');
    $routes->post('servers/(:num)/panel/install', 'ServersController::queuePanelInstallation/$1');
    $routes->post('servers/(:num)/panel/update', 'ServersController::queuePanelUpdate/$1');
    $routes->post('servers/(:num)/components/(:segment)/auto-update', 'ServersController::updateAutomaticUpdatePolicy/$1/$2');
    $routes->post('servers/(:num)/node/create', 'ServersController::queueNodeCreation/$1');
    $routes->post('servers/(:num)/wings/install', 'ServersController::queueWingsInstallation/$1');
    $routes->post('servers/(:num)/wings/update', 'ServersController::queueWingsUpdate/$1');
    $routes->post('servers/(:num)/dns/configure', 'ServersController::queueDnsConfiguration/$1');
    $routes->post('servers/(:num)/ssl/configure', 'ServersController::queueSslConfiguration/$1');
    $routes->get('jobs', 'JobsController::index');
    $routes->get('jobs/(:num)', 'JobsController::show/$1');
    $routes->get('jobs/(:num)/events', 'JobsController::events/$1');
    $routes->post('jobs/(:num)/cancel', 'JobsController::cancel/$1');
});

$routes->group('admin', ['filter' => ['auth', 'role:administrator']], static function (RouteCollection $routes): void {
    $routes->get('', 'AdminController::index');
    $routes->get('users', 'AdminController::users');
    $routes->get('releases', 'AdminController::releases');
    $routes->post('releases/check', 'AdminController::checkReleases');
});
