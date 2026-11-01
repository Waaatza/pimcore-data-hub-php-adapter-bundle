<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Scheduler;

use Cron\CronExpression;
use Pimcore\Bundle\DataHubBundle\Configuration;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Watza\DataHubPhpAdapterBundle\Export\ExportSettings;
use Watza\DataHubPhpAdapterBundle\PimcoreDataHubPhpAdapterBundle;
use Watza\DataHubPhpAdapterBundle\Run\ExportProcessRunner;
use Watza\DataHubPhpAdapterBundle\Run\RunRepository;
use Watza\DataHubPhpAdapterBundle\Support\DataHubConfigurationCache;

/**
 * Every tick: queue due scheduled exports, then execute the oldest queued run (one per tick).
 *
 * @internal
 */
#[AsMessageHandler]
final readonly class TickHandler
{
    public function __construct(
        private RunRepository $runs,
        private ExportProcessRunner $processRunner,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
        #[Autowire('%data_hub_php_adapter.background_timeout%')]
        private int $timeout,
    ) {
    }

    public function __invoke(Tick $tick): void
    {
        $lock = $this->lockFactory->createLock('data_hub_php_adapter_tick', $this->timeout + 60);

        if (!$lock->acquire()) {
            return;
        }

        try {
            DataHubConfigurationCache::reset();
            $this->runs->failStale($this->timeout + 60);
            $this->queueDueSchedules(new \DateTimeImmutable());

            $run = $this->runs->claimNextQueued();
            if ($run !== null) {
                $this->processRunner->run((int) $run['id'], $this->timeout);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * True if the cron expression had a run time after $since (unix time) and not after $now.
     * $since is the later of "schedule last changed" and "last scheduled run", so a new schedule
     * does not fire for times before it was set, and every due time fires at most once.
     */
    public static function isDue(string $schedule, \DateTimeImmutable $now, int $since, ?string $timezone = null): bool
    {
        $due = (new CronExpression($schedule))
            ->getPreviousRunDate($now, 0, true, $timezone ?? date_default_timezone_get())
            ->getTimestamp();

        return $due > $since;
    }

    private function queueDueSchedules(\DateTimeImmutable $now): void
    {
        foreach (Configuration::getList() as $configuration) {
            if (
                !$configuration instanceof Configuration
                || $configuration->getType() !== PimcoreDataHubPhpAdapterBundle::ADAPTER_TYPE
                || !$configuration->isActive()
            ) {
                continue;
            }

            $settings = ExportSettings::fromConfiguration($configuration->getConfiguration());

            if (!$settings->hasSchedule() || !CronExpression::isValidExpression($settings->schedule)) {
                continue;
            }

            $name = (string) $configuration->getName();
            $since = max($settings->scheduleUpdatedAt ?? 0, $this->runs->lastCreatedAt($name, RunRepository::TRIGGER_SCHEDULE) ?? 0);

            if (!self::isDue($settings->schedule, $now, $since) || $this->runs->hasActive($name)) {
                continue;
            }

            $this->runs->create($name, RunRepository::TRIGGER_SCHEDULE);
            $this->logger->info('Data Hub PHP export scheduled', ['configuration' => $name, 'schedule' => $settings->schedule]);
        }
    }
}
