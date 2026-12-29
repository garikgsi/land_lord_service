<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'contract_accruals')]
#[ORM\Index(name: 'idx_contract_accruals_period', columns: ['period_month'])]
#[ORM\UniqueConstraint(name: 'uq_contract_accruals_month', columns: ['contract_id', 'period_month', 'is_security_deposit'], options: ['where' => '((utility_status IS NULL) AND (billing_months = 1) AND (deleted_at IS NULL))'])]
#[ORM\UniqueConstraint(name: 'uq_contract_accruals_long_period', columns: ['contract_id', 'period_month', 'is_holiday'], options: ['where' => '((utility_status IS NULL) AND (billing_months > 1) AND (deleted_at IS NULL))'])]
#[ORM\UniqueConstraint(name: 'uq_contract_utility_accruals_month', columns: ['contract_id', 'period_month'], options: ['where' => '((utility_status IS NOT NULL) AND (deleted_at IS NULL))'])]
#[ORM\UniqueConstraint(name: 'uq_contract_accruals_security_deposit', columns: ['contract_id'], options: ['where' => '(is_security_deposit AND (deleted_at IS NULL))'])]
class ContractAccrual
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE, options: ['default' => 'CURRENT_TIMESTAMP'])]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(name: 'deleted_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $deletedAt = null;

    #[ORM\Column(name: 'is_holiday', options: ['default' => false])]
    private bool $isHoliday = false;

    #[ORM\Column(name: 'is_security_deposit', options: ['default' => false])]
    private bool $isSecurityDeposit = false;

    #[ORM\Column(name: 'utility_status', length: 16, nullable: true, enumType: UtilityAccrualStatus::class)]
    private ?UtilityAccrualStatus $utilityStatus = null;

    #[ORM\Column(name: 'payment_due_date', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $paymentDueDate = null;

    #[ORM\Column(name: 'billing_months', type: Types::SMALLINT, options: ['default' => 1])]
    private int $billingMonths = 1;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'contract_id', nullable: false, onDelete: 'RESTRICT')]
        private Contract $contract,
        #[ORM\Column(name: 'period_month', type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $periodMonth,
        #[ORM\Column(name: 'period_start', type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $periodStart,
        #[ORM\Column(name: 'period_end', type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $periodEnd,
        #[ORM\Column(name: 'monthly_payment', type: Types::DECIMAL, nullable: true, columnDefinition: 'NUMERIC')]
        private ?string $monthlyPayment,
        #[ORM\Column(name: 'amount', type: Types::DECIMAL, nullable: true, columnDefinition: 'NUMERIC')]
        private ?string $amount,
    ) {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getContract(): Contract
    {
        return $this->contract;
    }

    public function setContract(Contract $contract): void
    {
        $this->contract = $contract;
    }

    public function getPeriodMonth(): \DateTimeImmutable
    {
        return $this->periodMonth;
    }

    public function setPeriodMonth(\DateTimeImmutable $periodMonth): void
    {
        $this->periodMonth = $periodMonth;
    }

    public function getPeriodStart(): \DateTimeImmutable
    {
        return $this->periodStart;
    }

    public function setPeriodStart(\DateTimeImmutable $periodStart): void
    {
        $this->periodStart = $periodStart;
    }

    public function getPeriodEnd(): \DateTimeImmutable
    {
        return $this->periodEnd;
    }

    public function setPeriodEnd(\DateTimeImmutable $periodEnd): void
    {
        $this->periodEnd = $periodEnd;
    }

    public function getMonthlyPayment(): ?string
    {
        return $this->monthlyPayment;
    }

    public function setMonthlyPayment(string $monthlyPayment): void
    {
        $this->monthlyPayment = $monthlyPayment;
    }

    public function getAmount(): ?string
    {
        return $this->amount;
    }

    public function getAccrualType(): ContractAccrualType
    {
        return ContractAccrualType::classify($this->isSecurityDeposit, $this->utilityStatus);
    }

    public function setAmount(string $amount): void
    {
        $this->amount = $amount;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
