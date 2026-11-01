<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Support;

use Closure;
use Pimcore\Bundle\DataHubBundle\Configuration\Dao as DataHubConfigurationDao;
use Pimcore\Model\Dao\PimcoreLocationAwareConfigDao;

/**
 * The Data Hub keeps loaded configurations and its configuration list in static properties that are
 * never cleared. Long-running processes (queue consumers, the scheduler) call reset() so they see
 * configurations created or changed by other processes.
 *
 * Depends on private property names of the Data Hub and Pimcore DAOs; recheck after updates.
 */
final class DataHubConfigurationCache
{
    private const string SETTINGS_STORE_SCOPE = 'pimcore_data_hub';

    public static function reset(): void
    {
        Closure::bind(
            static function (string $scope): void {
                unset(self::$cache[$scope]);
            },
            null,
            PimcoreLocationAwareConfigDao::class
        )(self::SETTINGS_STORE_SCOPE);

        Closure::bind(
            static function (): void {
                self::$_config = null;
            },
            null,
            DataHubConfigurationDao::class
        )();
    }
}
