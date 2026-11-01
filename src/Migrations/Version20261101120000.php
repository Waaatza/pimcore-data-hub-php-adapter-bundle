<?php
declare(strict_types=1);

namespace Watza\DataHubPhpAdapterBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Watza\DataHubPhpAdapterBundle\Run\RunRepository;

final class Version20261101120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the run history table of the Data Hub PHP adapter.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(RunRepository::createTableSql());
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS `' . RunRepository::TABLE . '`');
    }
}
