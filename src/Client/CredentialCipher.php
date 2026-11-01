<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Client;

use Defuse\Crypto\Crypto;
use Defuse\Crypto\Key;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Encrypts API client secrets with the Pimcore encryption secret (pimcore.encryption.secret).
 */
final readonly class CredentialCipher
{
    public function __construct(
        #[Autowire('%pimcore.encryption.secret%')]
        private ?string $secret,
    ) {
    }

    /**
     * @param array<string, string> $credentials
     */
    public function encrypt(array $credentials): string
    {
        return Crypto::encrypt(json_encode($credentials, JSON_THROW_ON_ERROR), $this->key());
    }

    /**
     * @return array<string, string>
     */
    public function decrypt(?string $payload): array
    {
        if ($payload === null || $payload === '') {
            return [];
        }

        $credentials = json_decode(Crypto::decrypt($payload, $this->key()), true, 512, JSON_THROW_ON_ERROR);

        return is_array($credentials) ? array_map('strval', $credentials) : [];
    }

    private function key(): Key
    {
        if ($this->secret === null || $this->secret === '') {
            throw new \RuntimeException('pimcore.encryption.secret is not configured; API client credentials cannot be stored.');
        }

        return Key::loadFromAsciiSafeString($this->secret);
    }
}
