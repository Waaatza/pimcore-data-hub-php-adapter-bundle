<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Export;

use Pimcore\Bundle\DataHubBundle\Configuration;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientFactory;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientRepository;
use Watza\DataHubPhpAdapterBundle\Export\Writer\RowWriter;
use Watza\DataHubPhpAdapterBundle\PimcoreDataHubPhpAdapterBundle;
use Watza\DataHubPhpAdapterBundle\Run\ExportFiles;
use Watza\DataHubPhpAdapterBundle\Run\RunRepository;

/**
 * Executes one claimed run in the current process.
 *
 * Only called from the data-hub-php:export:run console command, i.e. always in a separate PHP process
 * started by ExportProcessRunner, so fatal errors in export code cannot take down a web or queue worker.
 */
final readonly class ExportExecutor
{
    public const int KEEP_RUNS = 10;

    public function __construct(
        private RunRepository $runs,
        private ExportFiles $files,
        private CodeCompiler $compiler,
        private ApiClientRepository $clients,
        private ApiClientFactory $clientFactory,
        private ObjectSelectionResolver $objectResolver,
        #[Autowire(service: 'service_container')]
        private ContainerInterface $container,
    ) {
    }

    public function execute(int $runId): bool
    {
        $run = $this->runs->get($runId);

        if ($run === null || $run['status'] !== RunRepository::STATUS_RUNNING) {
            throw new \RuntimeException(sprintf('Run %d is not claimed for execution.', $runId));
        }

        $name = (string) $run['configuration'];
        $settings = null;
        $context = null;
        $fileName = null;

        try {
            $configuration = Configuration::getByName($name);

            if (!$configuration instanceof Configuration || $configuration->getType() !== PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE) {
                throw new \RuntimeException(sprintf('PHP Data Hub configuration "%s" not found.', $name));
            }

            $settings = ExportSettings::fromConfiguration($configuration->getConfiguration());
            $context = $this->context($run, $settings);

            if (trim($settings->code) === '') {
                throw new \RuntimeException('No export code configured.');
            }

            $rows = $this->compiler->compile($settings->code)($context);

            if ($rows === null && !$settings->writesFile()) {
                $rows = [];
            }

            if (!is_iterable($rows)) {
                throw new \UnexpectedValueException('The export code must yield rows or return an iterable of rows.');
            }

            $path = null;
            if ($settings->writesFile()) {
                $fileName = $this->files->fileName($name, $runId, $settings->fileExtension());
                $path = $this->files->prepare($fileName);
            }

            $handle = fopen($path ?? 'php://memory', 'wb');

            if ($handle === false) {
                throw new \RuntimeException('Could not create the export file.');
            }

            try {
                $writer = RowWriter::create($settings, $handle);
                $index = 0;

                foreach ($rows as $row) {
                    ++$index;

                    if ($row instanceof \JsonSerializable) {
                        $row = $row->jsonSerialize();
                    }

                    if (!is_array($row)) {
                        throw new \UnexpectedValueException(sprintf('Row %d must be an array, got %s.', $index, get_debug_type($row)));
                    }

                    $writer->write($row);
                }

                $writer->finish();
            } finally {
                fclose($handle);
            }

            $context->log(sprintf('%d rows %s.', $writer->rowCount(), $settings->writesFile() ? 'exported' : 'processed'));
            $this->runs->markSucceeded(
                $runId,
                $fileName,
                $path === null ? null : (int) filesize($path),
                $writer->rowCount(),
                $context->logs()
            );

            return true;
        } catch (\Throwable $throwable) {
            if ($fileName !== null) {
                $this->files->delete([$fileName]);
            }

            $this->runs->markFailed($runId, $this->compiler->mapThrowable($throwable), $context?->logs() ?? []);

            return false;
        } finally {
            $this->files->delete($this->runs->prune($name, self::KEEP_RUNS));
        }
    }

    /**
     * @param array<string, mixed> $run
     */
    private function context(array $run, ExportSettings $settings): ExportContext
    {
        return new ExportContext(
            (string) $run['configuration'],
            (string) $run['trigger_type'],
            json_decode((string) ($run['parameters'] ?? '[]'), true) ?: [],
            $this->container,
            function (string $client) {
                $config = $this->clients->find($client);

                if ($config === null) {
                    throw new \InvalidArgumentException(sprintf('API client "%s" is not configured.', $client));
                }

                return $this->clientFactory->create($config);
            },
            fn () => $this->objectResolver->objects($settings->objects),
        );
    }
}
