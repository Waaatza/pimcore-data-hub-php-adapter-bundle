<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle;

use Pimcore\Extension\Bundle\AbstractPimcoreBundle;
use Pimcore\Extension\Bundle\Installer\InstallerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * @internal
 */
final class PimcoreDataHubPhpAdapterBundle extends AbstractPimcoreBundle
{
    public const ADAPTER_TYPE = 'php';

    public const ADAPTER_PERMISSION = 'plugin_datahub_adapter_' . self::ADAPTER_TYPE;

    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->setParameter('pimcore_data_hub_php_adapter.bundle_path', $this->getPath());
    }

    public function getInstaller(): ?InstallerInterface
    {
        return $this->container?->get(Installer::class);
    }

    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
