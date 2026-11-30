<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261130140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the next meter verification date explicitly';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE meters ADD next_verification_date DATE');
        $this->addSql('UPDATE meters SET next_verification_date = COALESCE(verification_date, create_date) + verification_interval_days');
        $this->addSql('ALTER TABLE meters ALTER COLUMN next_verification_date SET NOT NULL');
        $this->addSql('ALTER TABLE meter_verifications ADD next_verification_date DATE');
        $this->addSql('UPDATE meter_verifications v SET next_verification_date = m.next_verification_date FROM meters m WHERE m.id = v.meter_id AND v.verification_date = m.verification_date');
        $this->addSql('ALTER TABLE meters DROP COLUMN verification_interval_days');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Manually recorded deadlines cannot be converted into fixed intervals.');
    }
}
