<?php

declare(strict_types=1);

namespace DomainMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Configure the payment reminder for property accruals';
    }

    public function up(Schema $schema): void
    {
        $this->updateConstraint(true);
        // Keep the identity sequence and all existing custom notification IDs intact.
        $this->addSql(<<<'SQL'
            INSERT INTO notification_types (id, name, days, roles, is_active)
            VALUES (-1, 'Оплата имущественного начисления', 7, '["ROLE_ACCOUNTANT"]', true)
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM notification_types WHERE id = -1');
        $this->updateConstraint(false);
    }

    private function updateConstraint(bool $includePayment): void
    {
        $systemIds = $includePayment ? '-1, 3, 4, 5' : '3, 4, 5';
        $this->addSql('ALTER TABLE notification_types DROP CONSTRAINT chk_notification_types_contract_event');
        $this->addSql(<<<SQL
            ALTER TABLE notification_types ADD CONSTRAINT chk_notification_types_contract_event CHECK (
                (id = 1 AND contract_type_id IS NULL AND event IS NOT DISTINCT FROM 'contract.expiry')
                OR (id = 2 AND contract_type_id IS NULL AND event IS NOT DISTINCT FROM 'contract.indexation')
                OR (id IN ($systemIds) AND contract_type_id IS NULL AND event IS NULL)
                OR (id > 5 AND contract_type_id IS NOT NULL AND event IS NOT NULL
                    AND event IN ('contract.expiry', 'contract.signing', 'contract.indexation'))
            )
            SQL);
    }
}
