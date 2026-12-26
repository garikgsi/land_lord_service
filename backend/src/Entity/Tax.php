<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'taxes')]
#[ORM\Index(name: 'idx_taxes_period', columns: ['period_id'])]
class Tax
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(length: 255)]
    public string $name;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'period_id', nullable: false, onDelete: 'RESTRICT')]
    public Period $period;

    #[ORM\Column(name: 'payment_order', length: 7, enumType: ContractPaymentOrder::class)]
    public ContractPaymentOrder $paymentOrder;

    #[ORM\Column(name: 'payment_due_day', type: Types::SMALLINT, nullable: true)]
    public ?int $paymentDueDay;

    #[ORM\Column(name: 'payment_due_last_day')]
    public bool $paymentDueLastDay;

    public function suggestedDueDate(\DateTimeImmutable $periodStart): ?\DateTimeImmutable
    {
        if (null === $this->paymentDueDay && !$this->paymentDueLastDay) {
            return null;
        }

        return new ContractPaymentTerms($this->paymentOrder, $this->period->calendarPeriod(), $this->paymentDueDay)
            ->calendarDueDate($periodStart);
    }
}
