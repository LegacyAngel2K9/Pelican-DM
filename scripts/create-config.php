<?php

declare(strict_types=1);

/**
 * Creates the machine-local configuration outside the repository/webroot.
 * It never prints the database password or generated master key.
 */

$options = getopt('', [
    'output::',
    'base-url:',
    'database-host::',
    'database-port::',
    'database-name::',
    'database-user::',
    'database-password-file::',
    'allow-http',
    'disable-registration',
]);

$baseUrl = isset($options['base-url']) && is_string($options['base-url'])
    ? rtrim($options['base-url'], '/') . '/'
    : '';

if ($baseUrl === '' || filter_var($baseUrl, FILTER_VALIDATE_URL) === false) {
    fwrite(STDERR, "A valid --base-url is required.\n");
    exit(1);
}

$allowHttp = array_key_exists('allow-http', $options);
$scheme    = strtolower((string) parse_url($baseUrl, PHP_URL_SCHEME));

if ($scheme !== 'https' && ! $allowHttp) {
    fwrite(STDERR, "HTTPS is required unless --allow-http is explicitly supplied for local development.\n");
    exit(1);
}

$root = dirname(__DIR__);
$outputPath = isset($options['output']) && is_string($options['output'])
    ? $options['output']
    : dirname($root) . DIRECTORY_SEPARATOR . 'pelican-deployment-manager-config' . DIRECTORY_SEPARATOR . 'application.php';

if (file_exists($outputPath)) {
    fwrite(STDERR, "Configuration already exists; refusing to overwrite it.\n");
    exit(1);
}

$databaseName = isset($options['database-name']) && is_string($options['database-name'])
    ? $options['database-name']
    : 'pelicaninstall';

if (! preg_match('/\A[a-zA-Z0-9_]+\z/', $databaseName)) {
    fwrite(STDERR, "The database name may only contain letters, digits and underscores.\n");
    exit(1);
}

$password = '';
$passwordFile = $options['database-password-file'] ?? null;

if (is_string($passwordFile) && $passwordFile !== '') {
    $resolvedPasswordFile = realpath($passwordFile);

    if ($resolvedPasswordFile === false || ! is_file($resolvedPasswordFile) || ! is_readable($resolvedPasswordFile)) {
        fwrite(STDERR, "The database password file is not readable.\n");
        exit(1);
    }

    if (DIRECTORY_SEPARATOR === '/') {
        $permissions = fileperms($resolvedPasswordFile);

        if ($permissions !== false && ($permissions & 0o077) !== 0) {
            fwrite(STDERR, "The database password file must have mode 600 or stricter.\n");
            exit(1);
        }
    }

    $password = rtrim((string) file_get_contents($resolvedPasswordFile), "\r\n");
}

$keyId = 'key-' . gmdate('Ymd-His');
$configuration = [
    'app' => [
        'baseURL'            => $baseUrl,
        'allowedHostnames'   => [],
        'forceHTTPS'         => ! $allowHttp,
        'cookieSecure'       => ! $allowHttp,
        'cookieDomain'       => '',
        'publicRegistration' => ! array_key_exists('disable-registration', $options),
    ],
    'database' => [
        'hostname' => is_string($options['database-host'] ?? null) ? $options['database-host'] : '127.0.0.1',
        'port'     => isset($options['database-port']) ? (int) $options['database-port'] : 3306,
        'database' => $databaseName,
        'username' => is_string($options['database-user'] ?? null) ? $options['database-user'] : 'root',
        'password' => $password,
    ],
    'encryption' => [
        'primaryKeyId' => $keyId,
        'keys'         => [
            $keyId => 'base64:' . base64_encode(random_bytes(32)),
        ],
    ],
];

$directory = dirname($outputPath);

if (! is_dir($directory) && ! mkdir($directory, 0o700, true) && ! is_dir($directory)) {
    fwrite(STDERR, "Could not create the configuration directory.\n");
    exit(1);
}

$temporaryPath = $directory . DIRECTORY_SEPARATOR . '.application.php.' . bin2hex(random_bytes(8)) . '.tmp';
$contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($configuration, true) . ";\n";

if (file_put_contents($temporaryPath, $contents, LOCK_EX) === false) {
    fwrite(STDERR, "Could not write the temporary configuration file.\n");
    exit(1);
}

@chmod($temporaryPath, 0o600);

if (! rename($temporaryPath, $outputPath)) {
    @unlink($temporaryPath);
    fwrite(STDERR, "Could not move the configuration into place.\n");
    exit(1);
}

@chmod($outputPath, 0o600);

fwrite(STDOUT, "External configuration created at: {$outputPath}\n");
fwrite(STDOUT, "The generated encryption key was not printed. Back up this file securely.\n");
