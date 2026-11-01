<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Run;

use Pimcore\Model\User;

/**
 * Converts a run row into the JSON shape used by the Studio UI.
 */
final readonly class RunPresenter
{
    /**
     * @param array<string, mixed> $run
     *
     * @return array<string, mixed>
     */
    public function present(array $run): array
    {
        $toInt = static fn (mixed $value): ?int => $value === null ? null : (int) $value;
        $userId = $toInt($run['user_id'] ?? null);

        return [
            'id' => (int) ($run['id'] ?? 0),
            'trigger' => $run['trigger_type'] ?? null,
            'status' => $run['status'] ?? null,
            'user' => $userId === null ? null : User::getById($userId)?->getName(),
            'createdAt' => $toInt($run['created_at'] ?? null),
            'startedAt' => $toInt($run['started_at'] ?? null),
            'finishedAt' => $toInt($run['finished_at'] ?? null),
            'rowCount' => $toInt($run['row_count'] ?? null),
            'fileSize' => $toInt($run['file_size'] ?? null),
            'hasFile' => ($run['status'] ?? null) === RunRepository::STATUS_SUCCEEDED && ($run['file_name'] ?? null) !== null,
            'error' => $run['error'] ?? null,
            'log' => $run['log'] ?? null,
        ];
    }
}
