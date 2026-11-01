<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Run;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Watza\DataHubPhpAdapterBundle\Export\CodeCompiler;

/**
 * Runs a claimed export in a separate PHP process (bin/console data-hub-php:export:run).
 */
final readonly class ExportProcessRunner
{
    public function __construct(
        private RunRepository $runs,
        private ExportFiles $files,
        private LoggerInterface $logger,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDirectory,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    /**
     * @return array<string, mixed> The run after the process finished
     */
    public function run(int $runId, int $timeout): array
    {
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $process = new Process(
            [$php, $this->projectDirectory . '/bin/console', 'data-hub-php:export:run', (string) $runId, '--env=' . $this->environment, '--no-interaction'],
            $this->projectDirectory,
            timeout: $timeout
        );

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            $this->runs->markFailed($runId, sprintf('The export exceeded the time limit of %d seconds.', $timeout));
        }

        $run = $this->runs->get($runId) ?? [];

        // A fatal error ends the process before the run could be marked or its file removed.
        if (in_array($run['status'] ?? null, [RunRepository::STATUS_QUEUED, RunRepository::STATUS_RUNNING], true)) {
            $this->runs->markFailed($runId, $this->describeCrash(
                trim($process->getErrorOutput() . "\n" . $process->getOutput()),
                $process->getExitCode()
            ));
            $run = $this->runs->get($runId) ?? [];
        }

        if (($run['status'] ?? null) === RunRepository::STATUS_FAILED && isset($run['configuration'])) {
            $this->files->deleteForRun((string) $run['configuration'], $runId);
        }

        if (($run['status'] ?? null) === RunRepository::STATUS_FAILED) {
            $this->logger->warning('Data Hub PHP export failed', ['run' => $runId, 'configuration' => $run['configuration'] ?? null, 'error' => $run['error'] ?? null]);
        }

        return $run;
    }

    /**
     * Extracts the fatal error message from the process output and maps cache file lines to the
     * line numbers of the stored code.
     */
    private function describeCrash(string $output, ?int $exitCode): string
    {
        if (
            preg_match('/Fatal Error: (.+?)(?:\s+\["exception"|$)/m', $output, $match)
            || preg_match('/PHP Fatal error:\s+(.+)$/m', $output, $match)
        ) {
            $message = 'PHP fatal error: ' . trim($match[1]);
        } elseif ($output !== '') {
            $message = mb_substr($output, 0, 4000);
        } else {
            return sprintf('The export process exited with code %s.', (string) $exitCode);
        }

        return (string) preg_replace_callback(
            '#\S*/data_hub_php_adapter/[a-f0-9]{64}\.php(?::| on line )(\d+)#',
            static fn (array $line): string => 'line ' . max(1, (int) $line[1] - CodeCompiler::LINE_OFFSET),
            $message
        );
    }
}
