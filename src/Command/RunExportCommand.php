<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Watza\DataHubPhpAdapterBundle\Export\ExportExecutor;

/**
 * @internal Started by ExportProcessRunner for a claimed run; not meant to be called manually.
 */
#[AsCommand(name: 'data-hub-php:export:run', description: 'Executes a claimed Data Hub PHP export run.', hidden: true)]
final class RunExportCommand extends Command
{
    public function __construct(private readonly ExportExecutor $executor)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('run', InputArgument::REQUIRED, 'Run id');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        set_time_limit(0);

        return $this->executor->execute((int) $input->getArgument('run')) ? self::SUCCESS : self::FAILURE;
    }
}
