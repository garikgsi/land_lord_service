<?php

declare(strict_types=1);

namespace App\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

#[AsDoctrineListener(ToolEvents::postGenerateSchema)]
final class UnityProviderContractMeterSchema
{
    private const TABLE = 'unity_provider_contract_meters';

    public function postGenerateSchema(GenerateSchemaEventArgs $event): void
    {
        $schema = $event->getSchema();
        if (!$schema->hasTable(self::TABLE)) {
            return;
        }

        // Declare the existing index explicitly so DBAL does not generate a name for it.
        $event->setSchema($schema->edit()->modifyTableByUnquotedName(
            self::TABLE,
            static function (TableEditor $table): void {
                $table->addIndex(Index::editor()
                    ->setUnquotedName('idx_provider_contract_meters_meter')
                    ->setUnquotedColumnNames('meter_id'));
            },
        )->create());
    }
}
