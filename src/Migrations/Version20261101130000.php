<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Watza\DataHubPhpAdapterBundle\Client\ApiClientRepository;

final class Version20261101130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the API client table of the Data Hub PHP adapter.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(ApiClientRepository::createTableSql());
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS `' . ApiClientRepository::TABLE . '`');
    }
}
