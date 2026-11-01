<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Run;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Run history of PHP exports, stored in the data_hub_php_adapter_run table.
 */
final readonly class RunRepository
{
    public const string TABLE = 'data_hub_php_adapter_run';

    public const string STATUS_QUEUED = 'queued';

    public const string STATUS_RUNNING = 'running';

    public const string STATUS_SUCCEEDED = 'succeeded';

    public const string STATUS_FAILED = 'failed';

    public const string TRIGGER_MANUAL = 'manual';

    public const string TRIGGER_HTTP = 'http';

    public const string TRIGGER_SCHEDULE = 'schedule';

    public function __construct(private Connection $connection)
    {
    }

    public static function createTableSql(): string
    {
        return 'CREATE TABLE IF NOT EXISTS `' . self::TABLE . '` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `configuration` VARCHAR(190) NOT NULL,
            `trigger_type` VARCHAR(16) NOT NULL,
            `status` VARCHAR(16) NOT NULL,
            `user_id` INT UNSIGNED NULL,
            `parameters` LONGTEXT NULL,
            `created_at` INT UNSIGNED NOT NULL,
            `started_at` INT UNSIGNED NULL,
            `finished_at` INT UNSIGNED NULL,
            `row_count` INT UNSIGNED NULL,
            `file_name` VARCHAR(255) NULL,
            `file_size` BIGINT UNSIGNED NULL,
            `error` LONGTEXT NULL,
            `log` LONGTEXT NULL,
            PRIMARY KEY (`id`),
            INDEX `configuration_id` (`configuration`, `id`),
            INDEX `status` (`status`)
        ) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci';
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function create(string $configuration, string $trigger, ?int $userId = null, array $parameters = []): int
    {
        $this->connection->insert(self::TABLE, [
            'configuration' => $configuration,
            'trigger_type' => $trigger,
            'status' => self::STATUS_QUEUED,
            'user_id' => $userId,
            'parameters' => json_encode($parameters, JSON_THROW_ON_ERROR),
            'created_at' => time(),
        ]);

        return (int) $this->connection->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $id): ?array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `' . self::TABLE . '` WHERE `id` = ?', [$id]);

        return $row === false ? null : $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function latest(string $configuration, int $limit = 10): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT * FROM `' . self::TABLE . '` WHERE `configuration` = ? ORDER BY `id` DESC LIMIT ?',
            [$configuration, $limit],
            [ParameterType::STRING, ParameterType::INTEGER]
        );
    }

    /**
     * Atomically takes the oldest queued run. Concurrent workers never claim the same run.
     *
     * @return array<string, mixed>|null
     */
    public function claimNextQueued(): ?array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT `id` FROM `' . self::TABLE . '` WHERE `status` = ? ORDER BY `id` LIMIT 5',
            [self::STATUS_QUEUED]
        );

        foreach ($ids as $id) {
            if ($this->claim((int) $id)) {
                return $this->get((int) $id);
            }
        }

        return null;
    }

    /**
     * Marks a queued run as running. Returns false if another process claimed it first.
     */
    public function claim(int $id): bool
    {
        return $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '` SET `status` = ?, `started_at` = ? WHERE `id` = ? AND `status` = ?',
            [self::STATUS_RUNNING, time(), $id, self::STATUS_QUEUED]
        ) === 1;
    }

    /**
     * @param list<string> $log
     */
    public function markSucceeded(int $id, ?string $fileName, ?int $fileSize, int $rowCount, array $log): void
    {
        $this->connection->update(self::TABLE, [
            'status' => self::STATUS_SUCCEEDED,
            'finished_at' => time(),
            'file_name' => $fileName,
            'file_size' => $fileSize,
            'row_count' => $rowCount,
            'log' => implode("\n", $log),
        ], ['id' => $id]);
    }

    /**
     * Only queued or running runs are changed, so a late failure never overwrites a result.
     *
     * @param list<string> $log
     */
    public function markFailed(int $id, string $error, array $log = []): void
    {
        $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '` SET `status` = ?, `finished_at` = ?, `error` = ?, `log` = COALESCE(?, `log`)
             WHERE `id` = ? AND `status` IN (?, ?)',
            [
                self::STATUS_FAILED,
                time(),
                mb_substr($error, 0, 10000),
                $log === [] ? null : implode("\n", $log),
                $id,
                self::STATUS_QUEUED,
                self::STATUS_RUNNING,
            ]
        );
    }

    /**
     * Fails runs that have been running for longer than the given number of seconds (crashed worker).
     */
    public function failStale(int $maxRuntime): void
    {
        $this->connection->executeStatement(
            'UPDATE `' . self::TABLE . '` SET `status` = ?, `finished_at` = ?, `error` = ?
             WHERE `status` = ? AND `started_at` < ?',
            [self::STATUS_FAILED, time(), 'The export process did not finish (timeout or crash).', self::STATUS_RUNNING, time() - $maxRuntime]
        );
    }

    public function hasActive(string $configuration): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM `' . self::TABLE . '` WHERE `configuration` = ? AND `status` IN (?, ?) LIMIT 1',
            [$configuration, self::STATUS_QUEUED, self::STATUS_RUNNING]
        );
    }

    public function lastCreatedAt(string $configuration, string $trigger): ?int
    {
        $value = $this->connection->fetchOne(
            'SELECT MAX(`created_at`) FROM `' . self::TABLE . '` WHERE `configuration` = ? AND `trigger_type` = ?',
            [$configuration, $trigger]
        );

        return $value === null || $value === false ? null : (int) $value;
    }

    /**
     * Deletes all but the newest $keep finished runs and returns their file names.
     *
     * @return list<string>
     */
    public function prune(string $configuration, int $keep): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT `id`, `file_name` FROM `' . self::TABLE . '`
             WHERE `configuration` = ? AND `status` IN (?, ?) ORDER BY `id` DESC LIMIT 1000 OFFSET ?',
            [$configuration, self::STATUS_SUCCEEDED, self::STATUS_FAILED, $keep],
            [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER]
        );

        return $this->delete($rows);
    }

    /**
     * @return list<string> File names of the deleted runs
     */
    public function deleteForConfiguration(string $configuration): array
    {
        return $this->delete($this->connection->fetchAllAssociative(
            'SELECT `id`, `file_name` FROM `' . self::TABLE . '` WHERE `configuration` = ?',
            [$configuration]
        ));
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<string>
     */
    private function delete(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $this->connection->executeStatement(
            'DELETE FROM `' . self::TABLE . '` WHERE `id` IN (?)',
            [array_map(static fn (array $row): int => (int) $row['id'], $rows)],
            [\Doctrine\DBAL\ArrayParameterType::INTEGER]
        );

        return array_values(array_filter(array_map(static fn (array $row): ?string => $row['file_name'], $rows)));
    }
}
