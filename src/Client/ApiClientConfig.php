<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Client;

/**
 * Settings of one API client. Secrets live in $credentials and are only ever stored encrypted.
 */
final readonly class ApiClientConfig
{
    public const string AUTH_NONE = 'none';

    public const string AUTH_API_KEY = 'api_key';

    public const string AUTH_BEARER = 'bearer';

    public const string AUTH_BASIC = 'basic';

    public const string AUTH_OAUTH2 = 'oauth2_client_credentials';

    public const array AUTH_TYPES = [self::AUTH_NONE, self::AUTH_API_KEY, self::AUTH_BEARER, self::AUTH_BASIC, self::AUTH_OAUTH2];

    /**
     * Credential fields per auth type: the secret ones are write-only in the UI.
     */
    public const array CREDENTIAL_FIELDS = [
        self::AUTH_NONE => [],
        self::AUTH_API_KEY => ['apiKey'],
        self::AUTH_BEARER => ['token'],
        self::AUTH_BASIC => ['password'],
        self::AUTH_OAUTH2 => ['clientSecret'],
    ];

    /**
     * @param array<string, string> $options     Non-secret auth options (header name, user name, token URL, client id, scope)
     * @param array<string, string> $headers     Additional request headers
     * @param array<string, string> $credentials Decrypted secrets
     */
    public function __construct(
        public string $name,
        public string $label,
        public string $baseUrl,
        public string $authType = self::AUTH_NONE,
        public array $options = [],
        public array $headers = [],
        public array $credentials = [],
        public float $timeout = 30.0,
        public string $testPath = '',
    ) {
    }

    public function option(string $name): string
    {
        return trim($this->options[$name] ?? '');
    }

    public function credential(string $name): string
    {
        return $this->credentials[$name] ?? '';
    }

    public static function isValidName(string $name): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $name);
    }

    public static function isValidUrl(string $url): bool
    {
        $parts = parse_url($url);

        return $parts !== false
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== ''
            && !isset($parts['user'])
            && !isset($parts['pass']);
    }
}
