<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping as ORM;

// Historical accruals and relinking need access to removed assignments.
#[ORM\Entity(repositoryClass: EntityRepository::class)]
#[ORM\Table(name: 'object_taxes')]
#[ORM\UniqueConstraint(name: 'uq_object_tax', columns: ['object_id', 'tax_id'])]
#[ORM\Index(name: 'idx_object_taxes_tax', columns: ['tax_id'])]
#[ORM\Index(name: 'idx_object_taxes_contractor', columns: ['contractor_id'])]
class ObjectTax
{
    use HasDeletion;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) ?int $id = null;

    #[ORM\Column(name: 'is_active')]
    public bool $active;

    #[ORM\Column(name: 'valid_from', type: Types::DATE_IMMUTABLE)]
    public \DateTimeImmutable $validFrom;

    #[ORM\Column(name: 'valid_until', type: Types::DATE_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $validUntil;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'object_id', nullable: false, onDelete: 'RESTRICT')]
        public readonly RentalObject $object,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'tax_id', nullable: false, onDelete: 'RESTRICT')]
        public readonly Tax $tax,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'contractor_id', nullable: false, onDelete: 'RESTRICT')]
        public Contractor $contractor,
    ) {
    }

    public function creationDate(\DateTimeImmutable $periodStart): \DateTimeImmutable
    {
        return ContractPaymentOrder::Credit === $this->tax->paymentOrder
            ? $this->tax->period->calendarPeriod()->next($periodStart)
            : max($periodStart, $this->validFrom);
    }
}
