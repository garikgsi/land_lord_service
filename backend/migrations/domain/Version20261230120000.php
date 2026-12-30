<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Configure the monthly utility payment deadline for all contracts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE service_settings
                ADD utility_payment_order VARCHAR(7) NOT NULL DEFAULT 'credit' CHECK (utility_payment_order IN ('credit', 'advance')),
                ADD utility_payment_due_day SMALLINT DEFAULT 18 CHECK (utility_payment_due_day BETWEEN 1 AND 31)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE service_settings DROP utility_payment_order, DROP utility_payment_due_day');
    }
}
