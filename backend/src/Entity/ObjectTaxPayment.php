<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'object_tax_payments')]
#[ORM\Index(name: 'idx_object_tax_payments_accrual', columns: ['object_tax_accrual_id'])]
#[ORM\Index(name: 'idx_object_tax_payments_creator', columns: ['created_by_id'])]
class ObjectTaxPayment
{
    use HasDeletion;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'object_tax_accrual_id', nullable: false, onDelete: 'RESTRICT')]
        public readonly ObjectTaxAccrual $objectTaxAccrual,
        #[ORM\Column(name: 'payment_date', type: Types::DATE_IMMUTABLE)]
        public readonly \DateTimeImmutable $paymentDate,
        #[ORM\Column(name: 'payment_sum', type: Types::DECIMAL)]
        public readonly string $paymentSum,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'created_by_id', nullable: false, onDelete: 'RESTRICT')]
        public readonly User $createdBy,
        #[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
    ) {
    }
}
