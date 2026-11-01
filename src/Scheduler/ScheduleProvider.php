<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Scheduler;

use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * Consumed by: bin/console messenger:consume scheduler_data_hub_php_adapter
 *
 * @internal
 */
#[AsSchedule('data_hub_php_adapter')]
final readonly class ScheduleProvider implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(RecurringMessage::every('10 seconds', new Tick()));
    }
}
