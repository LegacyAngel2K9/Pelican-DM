<?php

declare(strict_types=1);

namespace App\Cloudflare\Api;

use JsonException;

final class CloudflareApiClient implements CloudflareApiClientInterface
{
    private const API_ROOT = 'https://api.cloudflare.com/client/v4';
    private const MAX_RESPONSE_BYTES = 2_097_152;
    private const MAX_PAGES = 20;

    public function verifyToken(string $token, ?string $accountIdentifier = null): array
    {
        if ($accountIdentifier !== null) {
            $this->identifier($accountIdentifier, 'account');
        }
        $path = $accountIdentifier === null ? '/user/tokens/verify' : '/accounts/' . $accountIdentifier . '/tokens/verify';
        $response = $this->request($token, 'GET', $path);
        $result = $this->resultObject($response);
        $id = (string) ($result['id'] ?? '');
        $status = (string) ($result['status'] ?? '');
        if (preg_match('/\A[a-f0-9]{32}\z/i', $id) !== 1 || ! in_array($status, ['active', 'disabled', 'expired'], true)) {
            throw new CloudflareApiException('Cloudflare returned an invalid token result.', $response->statusCode);
        }

        return [
            'id' => strtolower($id),
            'status' => $status,
            'expires_on' => is_string($result['expires_on'] ?? null) && $result['expires_on'] !== '' ? $result['expires_on'] : null,
        ];
    }

    public function listZones(string $token, ?string $accountIdentifier): array
    {
        $zones = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $query = ['page' => $page, 'per_page' => 50, 'status' => 'active'];
            if ($accountIdentifier !== null) {
                $query['account.id'] = $accountIdentifier;
            }
            $response = $this->request($token, 'GET', '/zones', $query);
            $decoded = $this->decodeEnvelope($response);
            $result = $decoded['result'] ?? null;
            if (! is_array($result) || ! array_is_list($result)) {
                throw new CloudflareApiException('Cloudflare returned an invalid zone list.', $response->statusCode);
            }
            foreach ($result as $zone) {
                if (! is_array($zone)) {
                    continue;
                }
                $id = (string) ($zone['id'] ?? '');
                $name = $this->domain((string) ($zone['name'] ?? ''));
                if (preg_match('/\A[a-f0-9]{32}\z/i', $id) !== 1) {
                    throw new CloudflareApiException('The Cloudflare zone contains an invalid ID.', $response->statusCode);
                }
                $accountId = is_array($zone['account'] ?? null) ? (string) ($zone['account']['id'] ?? '') : '';
                $zones[] = [
                    'id' => strtolower($id), 'name' => $name, 'status' => (string) ($zone['status'] ?? 'unknown'),
                    'paused' => (bool) ($zone['paused'] ?? false),
                    'account_id' => preg_match('/\A[a-f0-9]{32}\z/i', $accountId) === 1 ? strtolower($accountId) : null,
                ];
            }
            $info = is_array($decoded['result_info'] ?? null) ? $decoded['result_info'] : [];
            if ($page >= max(1, (int) ($info['total_pages'] ?? 1)) || $result === []) {
                return $zones;
            }
        }

        throw new CloudflareApiException('Cloudflare zone pagination exceeded the safety limit.');
    }

    public function listRecords(string $token, string $zoneIdentifier, string $name): array
    {
        $this->identifier($zoneIdentifier, 'sone');
        $name = $this->domain($name);
        $records = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $response = $this->request($token, 'GET', '/zones/' . $zoneIdentifier . '/dns_records', [
                'name.exact' => $name, 'page' => $page, 'per_page' => 100,
            ]);
            $decoded = $this->decodeEnvelope($response);
            $result = $decoded['result'] ?? null;
            if (! is_array($result) || ! array_is_list($result)) {
                throw new CloudflareApiException('Cloudflare returned an invalid DNS record list.', $response->statusCode);
            }
            foreach ($result as $record) {
                if (is_array($record)) {
                    $records[] = $this->record($record);
                }
            }
            $info = is_array($decoded['result_info'] ?? null) ? $decoded['result_info'] : [];
            if ($page >= max(1, (int) ($info['total_pages'] ?? 1)) || $result === []) {
                return $records;
            }
        }
        throw new CloudflareApiException('Cloudflare DNS pagination exceeded the safety limit.');
    }

    public function createRecord(string $token, string $zoneIdentifier, array $record): array
    {
        $this->identifier($zoneIdentifier, 'sone');
        return $this->record($this->resultObject($this->request(
            $token, 'POST', '/zones/' . $zoneIdentifier . '/dns_records', [], $this->recordPayload($record),
        )));
    }

    public function updateRecord(string $token, string $zoneIdentifier, string $recordIdentifier, array $record): array
    {
        $this->identifier($zoneIdentifier, 'sone');
        $this->identifier($recordIdentifier, 'DNS-record');
        return $this->record($this->resultObject($this->request(
            $token, 'PATCH', '/zones/' . $zoneIdentifier . '/dns_records/' . $recordIdentifier, [], $this->recordPayload($record),
        )));
    }

    public function deleteRecord(string $token, string $zoneIdentifier, string $recordIdentifier): void
    {
        $this->identifier($zoneIdentifier, 'sone');
        $this->identifier($recordIdentifier, 'DNS-record');
        $this->request($token, 'DELETE', '/zones/' . $zoneIdentifier . '/dns_records/' . $recordIdentifier);
    }

    private function request(string $token, string $method, string $path, array $query = [], ?array $json = null): CloudflareApiResponse
    {
        $response = $this->requestRaw($token, $method, $path, $query, $json);
        $this->decodeEnvelope($response);
        return $response;
    }

    private function requestRaw(string $token, string $method, string $path, array $query = [], ?array $json = null): CloudflareApiResponse
    {
        if ($token === '' || strlen($token) > 4096 || preg_match('/[\r\n]/', $token) === 1) {
            throw new CloudflareApiException('The Cloudflare token has an invalid format.');
        }
        $method = strtoupper($method);
        if (! in_array($method, ['GET', 'POST', 'PATCH', 'DELETE'], true)
            || preg_match('#\A/(?:user/tokens/verify|accounts/[a-f0-9]{32}/tokens/verify|zones(?:/[a-f0-9]{32}/dns_records(?:/[a-f0-9]{32})?)?)\z#i', $path) !== 1) {
            throw new CloudflareApiException('The Cloudflare API path is not allowed.');
        }
        $url = self::API_ROOT . $path . ($query === [] ? '' : '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
        $body = '';
        $tooLarge = false;
        $handle = curl_init($url);
        if ($handle === false) {
            throw new CloudflareApiException('The Cloudflare HTTPS client could not be initialized.');
        }
        $headers = ['Accept: application/json', 'Authorization: Bearer ' . $token, 'User-Agent: Pelican-Deployment-Manager'];
        $options = [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 20,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_MAXREDIRS => 0, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_PROXY => '',
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$tooLarge): int {
                if (strlen($body) + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($json !== null) {
            try {
                $options[CURLOPT_POSTFIELDS] = json_encode($json === [] ? (object) [] : $json, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (JsonException) {
                curl_close($handle);
                throw new CloudflareApiException('The Cloudflare DNS payload could not be encoded.');
            }
            $options[CURLOPT_HTTPHEADER][] = 'Content-Type: application/json';
        }
        curl_setopt_array($handle, $options);
        $success = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        curl_close($handle);
        if ($success === false) {
            if ($tooLarge) {
                throw new CloudflareApiException('The Cloudflare response exceeded the safe size limit.');
            }
            throw new CloudflareApiException('The secure HTTPS connection to Cloudflare failed' . ($error === '' ? '.' : ': ' . $error));
        }
        return new CloudflareApiResponse($status, $body);
    }

    /** @return array<string,mixed> */
    private function decodeEnvelope(CloudflareApiResponse $response): array
    {
        try {
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new CloudflareApiException('Cloudflare returned invalid JSON.', $response->statusCode);
        }
        if (! is_array($decoded) || ($decoded['success'] ?? null) !== true) {
            $message = 'Cloudflare rejected the API call.';
            $errors = is_array($decoded['errors'] ?? null) ? $decoded['errors'] : [];
            if (is_array($errors[0] ?? null)) {
                $code = filter_var($errors[0]['code'] ?? null, FILTER_VALIDATE_INT);
                $text = trim((string) ($errors[0]['message'] ?? ''));
                $message .= ($code === false ? '' : ' Kode ' . $code . '.') . ($text === '' ? '' : ' ' . mb_substr($text, 0, 300, 'UTF-8'));
            }
            throw new CloudflareApiException($message, $response->statusCode);
        }
        return $decoded;
    }

    /** @return array<string,mixed> */
    private function resultObject(CloudflareApiResponse $response): array
    {
        $decoded = $this->decodeEnvelope($response);
        if (! is_array($decoded['result'] ?? null) || array_is_list($decoded['result'])) {
            throw new CloudflareApiException('Cloudflare returned an invalid result object.', $response->statusCode);
        }
        return $decoded['result'];
    }

    /** @return array{id:string,type:string,name:string,content:string,ttl:int,proxied:bool,comment:?string} */
    private function record(array $record): array
    {
        $id = (string) ($record['id'] ?? '');
        $type = strtoupper((string) ($record['type'] ?? ''));
        if (preg_match('/\A[a-f0-9]{32}\z/i', $id) !== 1 || preg_match('/\A[A-Z][A-Z0-9]{0,15}\z/', $type) !== 1) {
            throw new CloudflareApiException('Cloudflare returned an invalid DNS record.');
        }
        $content = $record['content'] ?? '';
        if (! is_scalar($content) && $content !== null) {
            $content = '';
        }
        return [
            'id' => strtolower($id), 'type' => $type, 'name' => $this->domain((string) ($record['name'] ?? '')),
            'content' => mb_substr(trim((string) $content), 0, 255, 'UTF-8'),
            'ttl' => max(1, (int) ($record['ttl'] ?? 1)), 'proxied' => (bool) ($record['proxied'] ?? false),
            'comment' => isset($record['comment']) && is_string($record['comment']) ? mb_substr($record['comment'], 0, 500, 'UTF-8') : null,
        ];
    }

    private function recordPayload(array $record): array
    {
        $type = strtoupper((string) ($record['type'] ?? ''));
        $content = trim((string) ($record['content'] ?? ''));
        $flag = $type === 'A' ? FILTER_FLAG_IPV4 : ($type === 'AAAA' ? FILTER_FLAG_IPV6 : 0);
        if (! in_array($type, ['A', 'AAAA'], true) || filter_var($content, FILTER_VALIDATE_IP, $flag) === false) {
            throw new CloudflareApiException('Only valid A and AAAA records can be managed.');
        }
        $ttl = (int) ($record['ttl'] ?? 1);
        if ($ttl !== 1 && ($ttl < 60 || $ttl > 86400)) {
            throw new CloudflareApiException('DNS TTL must be automatic or between 60 and 86400 seconds.');
        }
        return [
            'type' => $type, 'name' => $this->domain((string) ($record['name'] ?? '')), 'content' => strtolower($content),
            'ttl' => $ttl, 'proxied' => (bool) ($record['proxied'] ?? false),
            'comment' => mb_substr(trim((string) ($record['comment'] ?? '')), 0, 500, 'UTF-8'),
        ];
    }

    private function domain(string $domain): string
    {
        $domain = strtolower(rtrim(trim($domain), '.'));
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) : $domain;
        if (! is_string($ascii) || strlen($ascii) > 253 || preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $ascii) !== 1) {
            throw new CloudflareApiException('The Cloudflare domain is invalid.');
        }
        return $ascii;
    }

    private function identifier(string $id, string $label): void
    {
        if (preg_match('/\A[a-f0-9]{32}\z/i', $id) !== 1) {
            throw new CloudflareApiException('The Cloudflare ' . $label . ' ID is invalid.');
        }
    }
}
