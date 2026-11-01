<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Pimcore\Db;
use Pimcore\Extension\Bundle\Installer\SettingsStoreAwareInstaller;
use Pimcore\Model\User\Permission\Definition;
use Symfony\Component\HttpKernel\Bundle\BundleInterface;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientRepository;
use Watza\DataHubPhpAdapterBundle\Migrations\Version20261101130000;
use Watza\DataHubPhpAdapterBundle\Run\RunRepository;

/**
 * @internal
 */
final class Installer extends SettingsStoreAwareInstaller
{
    private const PERMISSION_CATEGORY = 'Datahub';

    public function __construct(BundleInterface $bundle)
    {
        parent::__construct($bundle);
    }

    public function install(): void
    {
        try {
            Definition::create(PimcoreDataHubPhpAdapterBundle::ADAPTER_PERMISSION)
                ->setCategory(self::PERMISSION_CATEGORY)
                ->save();
        } catch (UniqueConstraintViolationException) {
        }

        Db::get()->executeStatement(RunRepository::createTableSql());
        Db::get()->executeStatement(ApiClientRepository::createTableSql());

        parent::install();
    }

    public function getLastMigrationVersionClassName(): ?string
    {
        return Version20261101130000::class;
    }

    public function needsReloadAfterInstall(): bool
    {
        return true;
    }
}
