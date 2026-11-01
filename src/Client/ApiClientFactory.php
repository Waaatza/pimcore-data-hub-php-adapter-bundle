<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Client;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Builds a preconfigured, authenticated HTTP client for an API client configuration.
 *
 * Relative URLs passed to request() are resolved against the base URL.
 */
final readonly class ApiClientFactory
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private CacheInterface $cache,
    ) {
    }

    public function create(ApiClientConfig $client): HttpClientInterface
    {
        $options = [
            'base_uri' => rtrim($client->baseUrl, '/') . '/',
            'timeout' => $client->timeout,
            'headers' => $client->headers,
        ];

        switch ($client->authType) {
            case ApiClientConfig::AUTH_API_KEY:
                $header = $client->option('headerName') ?: 'X-API-Key';
                $options['headers'][$header] = $client->credential('apiKey');
                break;

            case ApiClientConfig::AUTH_BEARER:
                $options['auth_bearer'] = $client->credential('token');
                break;

            case ApiClientConfig::AUTH_BASIC:
                $options['auth_basic'] = [$client->option('username'), $client->credential('password')];
                break;

            case ApiClientConfig::AUTH_OAUTH2:
                $options['auth_bearer'] = $this->oauthToken($client);
                break;
        }

        return $this->httpClient->withOptions($options);
    }

    /**
     * Fetches an OAuth2 client-credentials token, cached until shortly before it expires.
     */
    public function oauthToken(ApiClientConfig $client, bool $refresh = false): string
    {
        $key = 'data_hub_php_adapter_oauth_' . hash('sha256', $client->name . "\0" . $client->option('tokenUrl')
            . "\0" . $client->option('clientId') . "\0" . $client->credential('clientSecret') . "\0" . $client->option('scope'));

        if ($refresh) {
            $this->cache->delete($key);
        }

        return $this->cache->get($key, function (ItemInterface $item) use ($client): string {
            $body = [
                'grant_type' => 'client_credentials',
                'client_id' => $client->option('clientId'),
                'client_secret' => $client->credential('clientSecret'),
            ];

            if ($client->option('scope') !== '') {
                $body['scope'] = $client->option('scope');
            }

            $response = $this->httpClient->request('POST', $this->tokenUrl($client), [
                'body' => $body,
                'timeout' => $client->timeout,
                'headers' => ['Accept' => 'application/json'],
            ]);

            $status = $response->getStatusCode();
            $data = $status === 200 ? json_decode($response->getContent(false), true) : null;

            if (!is_array($data) || !is_string($data['access_token'] ?? null) || $data['access_token'] === '') {
                throw new \RuntimeException(sprintf('OAuth token request for API client "%s" failed (HTTP %d).', $client->name, $status));
            }

            $item->expiresAfter(max(30, (int) ($data['expires_in'] ?? 3600) - 60));

            return $data['access_token'];
        });
    }

    /**
     * @return array{success: bool, status: int|null, durationMs: int, message: string}
     */
    public function test(ApiClientConfig $client): array
    {
        $start = microtime(true);

        try {
            $response = $this->create($client)->request('GET', ltrim($client->testPath, '/'));
            $status = $response->getStatusCode();

            return [
                'success' => $status >= 200 && $status < 400,
                'status' => $status,
                'durationMs' => (int) round((microtime(true) - $start) * 1000),
                'message' => sprintf('HTTP %d', $status),
            ];
        } catch (\Throwable $exception) {
            return [
                'success' => false,
                'status' => null,
                'durationMs' => (int) round((microtime(true) - $start) * 1000),
                'message' => $exception->getMessage(),
            ];
        }
    }

    private function tokenUrl(ApiClientConfig $client): string
    {
        $url = $client->option('tokenUrl');

        return preg_match('#^https?://#i', $url) ? $url : rtrim($client->baseUrl, '/') . '/' . ltrim($url, '/');
    }
}
