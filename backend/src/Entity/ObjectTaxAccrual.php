<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'object_tax_accruals')]
#[ORM\UniqueConstraint(name: 'uq_object_tax_accruals_period', columns: ['object_tax_id', 'period_start'])]
#[ORM\Index(name: 'idx_object_tax_accruals_object_tax', columns: ['object_tax_id'])]
#[ORM\Index(name: 'idx_object_tax_accruals_creator', columns: ['created_by_id'])]
class ObjectTaxAccrual
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'object_tax_id', nullable: false, onDelete: 'RESTRICT')]
        public readonly ObjectTax $objectTax,
        #[ORM\Column(name: 'period_start', type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $periodStart,
        #[ORM\Column(name: 'coverage_start', type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $coverageStart,
        #[ORM\Column(name: 'period_end', type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $periodEnd,
        #[ORM\Column(name: 'expected_on', type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $expectedOn,
        #[ORM\Column(name: 'payment_due_date', type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $paymentDueDate,
        #[ORM\Column(type: Types::DECIMAL)]
        public readonly string $amount,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'created_by_id', nullable: false, onDelete: 'RESTRICT')]
        public readonly User $createdBy,
        #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}
