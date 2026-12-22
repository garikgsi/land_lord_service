<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Set the stored area to zero for spaces belonging exclusively to contracts without area accounting';
    }

    public function up(Schema $schema): void
    {
        // The existing versioning trigger archives the old area. A shared physical space
        // keeps its area for the contracts that use it and contributes only to their reserve.
        $this->addSql(<<<'SQL'
            UPDATE spaces AS space
            SET square = 0
            WHERE space.square <> 0
              AND EXISTS (
                  SELECT 1 FROM contracts AS contract
                  JOIN contract_types AS type ON type.id = contract.contract_type_id
                  WHERE contract.space_id = space.id AND NOT type.uses_area
              )
              AND NOT EXISTS (
                  SELECT 1 FROM contracts AS contract
                  JOIN contract_types AS type ON type.id = contract.contract_type_id
                  WHERE contract.space_id = space.id AND type.uses_area
              )
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The previous areas are archived with the original space versions.');
    }
}
