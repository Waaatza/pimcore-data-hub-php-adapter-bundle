<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Run;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Location of generated export files. They live below var/, outside the public document root.
 */
final readonly class ExportFiles
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/data-hub-php-adapter/exports')]
        private string $directory,
    ) {
    }

    public function fileName(string $configuration, int $runId, string $extension): string
    {
        return $configuration . '/' . $runId . '.' . $extension;
    }

    public function path(string $fileName): string
    {
        if (str_contains($fileName, '..')) {
            throw new \InvalidArgumentException('Invalid export file name.');
        }

        return $this->directory . '/' . $fileName;
    }

    public function prepare(string $fileName): string
    {
        $path = $this->path($fileName);
        $directory = \dirname($path);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create directory "%s".', $directory));
        }

        return $path;
    }

    /**
     * @param list<string> $fileNames
     */
    public function delete(array $fileNames): void
    {
        foreach ($fileNames as $fileName) {
            $path = $this->path($fileName);
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    public function deleteForRun(string $configuration, int $runId): void
    {
        foreach (glob($this->path($configuration . '/' . $runId) . '.*') ?: [] as $path) {
            @unlink($path);
        }
    }

    public function downloadName(string $configuration, int $createdAt, string $fileName): string
    {
        return sprintf('%s-%s.%s', $configuration, date('Ymd-His', $createdAt), pathinfo($fileName, PATHINFO_EXTENSION));
    }
}
