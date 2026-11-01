<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

use Defuse\Crypto\Key;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientConfig;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientFactory;
use Watza\DataHubPhpAdapterBundle\Client\CredentialCipher;
use Watza\DataHubPhpAdapterBundle\Export\ObjectSelection;

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

/**
 * Runs one request through a client built by the factory and returns what the server received.
 *
 * @param list<MockResponse> $extraResponses Responses served before the actual request (e.g. a token)
 *
 * @return array{method: string, url: string, headers: array<string, string>, requests: list<array{method: string, url: string, body: string}>}
 */
$capture = static function (ApiClientConfig $client, array $extraResponses = [], ?ArrayAdapter $cache = null): array {
    $requests = [];
    $responses = [...$extraResponses, new MockResponse('{}', ['http_code' => 200])];
    $last = [];

    $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, &$responses, &$last): MockResponse {
        $headers = [];
        foreach ($options['headers'] as $line) {
            [$name, $value] = explode(': ', $line, 2);
            $headers[strtolower($name)] = $value;
        }
        $requests[] = ['method' => $method, 'url' => $url, 'body' => (string) ($options['body'] ?? '')];
        $last = ['method' => $method, 'url' => $url, 'headers' => $headers];

        return array_shift($responses) ?? new MockResponse('{}');
    });

    $factory = new ApiClientFactory($http, $cache ?? new ArrayAdapter());
    $factory->create($client)->request('GET', 'api/products?limit=1')->getStatusCode();

    return [...$last, 'requests' => $requests];
};

$base = static fn (string $authType, array $options = [], array $credentials = [], array $headers = []): ApiClientConfig
    => new ApiClientConfig('shop', 'Shop', 'https://shop.example.com/v1', $authType, $options, $headers, $credentials);

// Base URL + relative path, extra headers, no auth
$request = $capture($base(ApiClientConfig::AUTH_NONE, headers: ['X-Tenant' => 'de']));
$check($request['url'] === 'https://shop.example.com/v1/api/products?limit=1', 'Base URL not applied: ' . $request['url']);
$check(($request['headers']['x-tenant'] ?? null) === 'de', 'Custom header missing.');
$check(!isset($request['headers']['authorization']), 'Unexpected authorization header.');

// API key in a custom header (default header name X-API-Key)
$request = $capture($base(ApiClientConfig::AUTH_API_KEY, ['headerName' => 'X-Shop-Key'], ['apiKey' => 'secret-key']));
$check(($request['headers']['x-shop-key'] ?? null) === 'secret-key', 'API key header missing.');
$request = $capture($base(ApiClientConfig::AUTH_API_KEY, [], ['apiKey' => 'secret-key']));
$check(($request['headers']['x-api-key'] ?? null) === 'secret-key', 'Default API key header missing.');

// Bearer and basic auth
$request = $capture($base(ApiClientConfig::AUTH_BEARER, [], ['token' => 'tok']));
$check(($request['headers']['authorization'] ?? null) === 'Bearer tok', 'Bearer header missing.');
$request = $capture($base(ApiClientConfig::AUTH_BASIC, ['username' => 'user'], ['password' => 'pass']));
$check(($request['headers']['authorization'] ?? null) === 'Basic ' . base64_encode('user:pass'), 'Basic auth header missing.');

// OAuth2 client credentials: token request first, token reused from the cache afterwards
$oauth = $base(ApiClientConfig::AUTH_OAUTH2, ['tokenUrl' => '/oauth/token', 'clientId' => 'id', 'scope' => 'read'], ['clientSecret' => 's3cret']);
$cache = new ArrayAdapter();
$request = $capture($oauth, [new MockResponse('{"access_token":"abc","expires_in":3600}', ['http_code' => 200])], $cache);
$check($request['requests'][0]['method'] === 'POST' && $request['requests'][0]['url'] === 'https://shop.example.com/v1/oauth/token', 'Token request mismatch.');
parse_str($request['requests'][0]['body'], $tokenBody);
$check($tokenBody === ['grant_type' => 'client_credentials', 'client_id' => 'id', 'client_secret' => 's3cret', 'scope' => 'read'], 'Token body mismatch.');
$check(($request['headers']['authorization'] ?? null) === 'Bearer abc', 'OAuth bearer header missing.');
$request = $capture($oauth, [], $cache);
$check(count($request['requests']) === 1, 'Cached OAuth token was not reused.');

// Failing token request is reported
try {
    $capture($oauth, [new MockResponse('{"error":"invalid_client"}', ['http_code' => 401])]);
    throw new RuntimeException('Exception expected.');
} catch (RuntimeException $exception) {
    $check(str_contains($exception->getMessage(), 'HTTP 401'), 'OAuth failure message mismatch: ' . $exception->getMessage());
}

// Connection test
$factory = new ApiClientFactory(new MockHttpClient(new MockResponse('', ['http_code' => 204])), new ArrayAdapter());
$result = $factory->test($base(ApiClientConfig::AUTH_NONE));
$check($result['success'] === true && $result['status'] === 204, 'Connection test result mismatch.');

// Credentials are encrypted and decrypted with the Pimcore secret
$cipher = new CredentialCipher(Key::createNewRandomKey()->saveToAsciiSafeString());
$encrypted = $cipher->encrypt(['token' => 'tok']);
$check(!str_contains($encrypted, 'tok') && $cipher->decrypt($encrypted) === ['token' => 'tok'], 'Cipher round trip failed.');
$check($cipher->decrypt(null) === [], 'Empty credentials must decrypt to an empty array.');

// Validation helpers
$check(ApiClientConfig::isValidName('shop-de_1') && !ApiClientConfig::isValidName('Shop DE'), 'Name validation mismatch.');
$check(ApiClientConfig::isValidUrl('https://x.example/api') && !ApiClientConfig::isValidUrl('ftp://x') && !ApiClientConfig::isValidUrl('https://u:p@x'), 'URL validation mismatch.');
$check(!ApiClientConfig::isValidUrl('https://user@x.example'), 'URL with user name must be rejected.');

// Object selection normalisation
$selection = ObjectSelection::fromArray([
    'classIds' => ['CAR', '', 'CAR'],
    'folders' => [['id' => 5, 'path' => '/Products'], ['id' => 5], ['id' => 0]],
    'objects' => [12, ['id' => '13', 'path' => '/a']],
    'onlyPublished' => false,
    'condition' => '  stock > 0 ',
]);
$check($selection->classIds === ['CAR'], 'Class ids not normalised.');
$check($selection->folders === [['id' => 5, 'path' => '/Products']], 'Folders not normalised.');
$check($selection->objects === [['id' => 12, 'path' => ''], ['id' => 13, 'path' => '/a']], 'Objects not normalised.');
$check($selection->condition === 'stock > 0' && $selection->onlyPublished === false && $selection->includeSubfolders === true, 'Flags mismatch.');
$check(ObjectSelection::fromArray(null)->isEmpty(), 'Empty selection expected.');

echo "Data Hub PHP adapter client checks passed.\n";
