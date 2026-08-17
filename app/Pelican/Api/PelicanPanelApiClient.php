<?php

declare(strict_types=1);

namespace App\Pelican\Api;

use JsonException;
use RuntimeException;

final readonly class PelicanPanelApiClient implements PelicanPanelApiClientInterface
{
    private const MAX_RESPONSE_BYTES = 2_097_152;

    public function __construct(private PublicEndpointResolver $resolver)
    {
    }

    public function request(
        string $baseUrl,
        string $apiKey,
        string $method,
        string $path,
        array $query = [],
        ?array $json = null,
    ): PelicanPanelApiResponse {
        $method = strtoupper($method);
        if (! in_array($method, ['GET', 'POST'], true)) {
            throw new RuntimeException('The Pelican API method is not allowed.');
        }

        if (preg_match('#^/api/application/[A-Za-z0-9/_-]+$#', $path) !== 1 || str_contains($path, '..')) {
            throw new RuntimeException('The Pelican API path is not allowed.');
        }

        $parts = parse_url($baseUrl);
        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || ! isset($parts['host'])) {
            throw new RuntimeException('The Pelican Panel URL is invalid.');
        }

        $host = strtolower((string) $parts['host']);
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        $addresses = $this->resolver->resolve($host);
        $url = rtrim($baseUrl, '/') . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $lastError = 'unknown network error';
        foreach ($addresses as $address) {
            $body = '';
            $headers = [];
            $responseTooLarge = false;
            $handle = curl_init($url);
            if ($handle === false) {
                throw new RuntimeException('Could not initialize the HTTPS client.');
            }

            $resolvedAddress = str_contains($address, ':') ? '[' . $address . ']' : $address;
            $options = [
                CURLOPT_CUSTOMREQUEST      => $method,
                CURLOPT_HTTPHEADER         => [
                    'Accept: application/json',
                    'Authorization: Bearer ' . $apiKey,
                    'User-Agent: Pelican-Deployment-Manager',
                ],
                CURLOPT_CONNECTTIMEOUT     => 5,
                CURLOPT_TIMEOUT            => 15,
                CURLOPT_FOLLOWLOCATION     => false,
                CURLOPT_MAXREDIRS          => 0,
                CURLOPT_SSL_VERIFYPEER     => true,
                CURLOPT_SSL_VERIFYHOST     => 2,
                CURLOPT_PROTOCOLS          => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS    => CURLPROTO_HTTPS,
                CURLOPT_PROXY              => '',
                CURLOPT_RESOLVE            => [sprintf('%s:%d:%s', $host, $port, $resolvedAddress)],
                CURLOPT_HEADERFUNCTION     => static function ($curl, string $line) use (&$headers): int {
                    $separator = strpos($line, ':');
                    if ($separator !== false) {
                        $name = strtolower(trim(substr($line, 0, $separator)));
                        $value = trim(substr($line, $separator + 1));
                        if ($name !== '' && preg_match('/[\r\n]/', $value) !== 1) {
                            $headers[$name] = mb_substr($value, 0, 512, 'UTF-8');
                        }
                    }

                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION      => static function ($curl, string $chunk) use (&$body, &$responseTooLarge): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        $responseTooLarge = true;
                        return 0;
                    }

                    $body .= $chunk;

                    return strlen($chunk);
                },
            ];

            if ($json !== null) {
                try {
                    $payload = json_encode($json === [] ? (object) [] : $json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                } catch (JsonException $exception) {
                    curl_close($handle);
                    throw new RuntimeException('The Pelican API payload could not be encoded.', previous: $exception);
                }
                $options[CURLOPT_POSTFIELDS] = $payload;
                $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
            }

            curl_setopt_array($handle, $options);
            $success = curl_exec($handle);
            $statusCode = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $lastError = curl_error($handle);
            curl_close($handle);

            if ($success !== false) {
                return new PelicanPanelApiResponse($statusCode, $body, $headers);
            }

            if ($responseTooLarge) {
                throw new RuntimeException('The Pelican API response exceeded the safe size limit.');
            }
        }

        throw new RuntimeException('The secure HTTPS connection to Pelican Panel failed: ' . ($lastError === '' ? 'no response' : $lastError));
    }
}
