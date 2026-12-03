<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'contract_payment_allocations')]
#[ORM\Index(name: 'idx_contract_payment_allocations_accrual', columns: ['contract_accrual_id'])]
class ContractPaymentAllocation
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'contract_payment_id', nullable: false, onDelete: 'RESTRICT')]
        private ContractPayment $contractPayment,
        #[ORM\Id]
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'contract_accrual_id', nullable: false, onDelete: 'RESTRICT')]
        private ContractAccrual $contractAccrual,
        #[ORM\Column(type: Types::DECIMAL, columnDefinition: 'NUMERIC')]
        private string $amount,
    ) {
    }
}
