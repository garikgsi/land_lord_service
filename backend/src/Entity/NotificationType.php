<?php

declare(strict_types=1);

namespace App\Entity;

use App\Notification\ContractNotificationEvent;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'notification_types')]
#[ORM\UniqueConstraint(name: 'uniq_notification_types_contract_event', columns: ['contract_type_id', 'event'])]
class NotificationType
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    /** @param list<string> $roles */
    public function __construct(
        #[ORM\Column(type: Types::TEXT)]
        private string $name,
        #[ORM\Column]
        private int $days,
        #[ORM\Column(type: Types::JSONB)]
        private array $roles,
        #[ORM\Column(name: 'is_active')]
        private bool $isActive,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'contract_type_id')]
        private ?ContractType $contractType = null,
        #[ORM\Column(length: 32, nullable: true, enumType: ContractNotificationEvent::class)]
        private ?ContractNotificationEvent $event = null,
    ) {
        $this->configure($name, $days, $roles, $isActive);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getDays(): int
    {
        return $this->days;
    }

    /** @return list<string> */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function getContractType(): ?ContractType
    {
        return $this->contractType;
    }

    public function getEvent(): ?ContractNotificationEvent
    {
        return $this->event;
    }

    /** @param list<string> $roles */
    public function configure(string $name, int $days, array $roles, bool $isActive): void
    {
        $this->name = trim($name);
        $this->days = $days;
        $this->roles = array_values(array_unique($roles));
        $this->isActive = $isActive;
    }

    public function configureEvent(ContractType $contractType, ContractNotificationEvent $event): void
    {
        $this->contractType = $contractType;
        $this->event = $event;
    }
}
