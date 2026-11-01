<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Client;

use Doctrine\DBAL\Connection;

/**
 * API clients for external systems, stored in the data_hub_php_adapter_client table.
 */
final readonly class ApiClientRepository
{
    public const string TABLE = 'data_hub_php_adapter_client';

    public function __construct(
        private Connection $connection,
        private CredentialCipher $cipher,
    ) {
    }

    public static function createTableSql(): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
            `name` VARCHAR(64) NOT NULL,
            `label` VARCHAR(190) NOT NULL,
            `base_url` VARCHAR(2048) NOT NULL,
            `auth_type` VARCHAR(32) NOT NULL,
            `options` LONGTEXT NULL,
            `headers` LONGTEXT NULL,
            `credentials` LONGTEXT NULL,
            `timeout` DOUBLE NOT NULL DEFAULT 30,
            `test_path` VARCHAR(2048) NOT NULL DEFAULT \'\',
            `modified_at` INT UNSIGNED NOT NULL,
            `modified_by` VARCHAR(190) NULL,
            PRIMARY KEY (`name`)
        ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci';
    }

    public function find(string $name): ?ApiClientConfig
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `' . self::TABLE . '` WHERE `name` = ?', [$name]);

        return $row === false ? null : $this->hydrate($row);
    }

    /**
     * @return list<array<string, mixed>> Client settings without secrets, for the Studio UI
     */
    public function listForUi(): array
    {
        $items = [];

        foreach ($this->connection->fetchAllAssociative('SELECT * FROM `' . self::TABLE . '` ORDER BY `name`') as $row) {
            $client = $this->hydrate($row);
            $items[] = [
                'name' => $client->name,
                'label' => $client->label,
                'baseUrl' => $client->baseUrl,
                'authType' => $client->authType,
                'options' => (object) $client->options,
                'headers' => (object) $client->headers,
                'timeout' => $client->timeout,
                'testPath' => $client->testPath,
                // Only which secrets are set, never their values
                'storedCredentials' => array_keys(array_filter($client->credentials, static fn (string $value): bool => $value !== '')),
                'modifiedAt' => (int) $row['modified_at'],
                'modifiedBy' => $row['modified_by'],
            ];
        }

        return $items;
    }

    public function save(ApiClientConfig $client, string $user): void
    {
        $data = [
            'label' => $client->label,
            'base_url' => $client->baseUrl,
            'auth_type' => $client->authType,
            'options' => json_encode($client->options, JSON_THROW_ON_ERROR),
            'headers' => json_encode($client->headers, JSON_THROW_ON_ERROR),
            'credentials' => $client->credentials === [] ? null : $this->cipher->encrypt($client->credentials),
            'timeout' => $client->timeout,
            'test_path' => $client->testPath,
            'modified_at' => time(),
            'modified_by' => $user,
        ];

        if ($this->exists($client->name)) {
            $this->connection->update(self::TABLE, $data, ['name' => $client->name]);
        } else {
            $this->connection->insert(self::TABLE, ['name' => $client->name, ...$data]);
        }
    }

    public function delete(string $name): bool
    {
        return $this->connection->delete(self::TABLE, ['name' => $name]) === 1;
    }

    public function exists(string $name): bool
    {
        return (bool) $this->connection->fetchOne('SELECT 1 FROM `' . self::TABLE . '` WHERE `name` = ?', [$name]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): ApiClientConfig
    {
        $decode = static function (mixed $json): array {
            $value = is_string($json) && $json !== '' ? json_decode($json, true) : [];

            return is_array($value) ? array_map('strval', $value) : [];
        };

        return new ApiClientConfig(
            name: (string) $row['name'],
            label: (string) $row['label'],
            baseUrl: (string) $row['base_url'],
            authType: (string) $row['auth_type'],
            options: $decode($row['options'] ?? null),
            headers: $decode($row['headers'] ?? null),
            credentials: $this->cipher->decrypt($row['credentials'] ?? null),
            timeout: (float) $row['timeout'],
            testPath: (string) $row['test_path'],
        );
    }
}
