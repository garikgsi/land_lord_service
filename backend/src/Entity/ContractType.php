<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'contract_types')]
class ContractType implements VersionedEntity
{
    use HasDeletion;

    use HasValidity;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\Column(name: 'name', type: Types::TEXT)]
        private string $name,
        #[ORM\Column(name: 'uses_area', options: ['default' => false])]
        private bool $usesArea = false,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function usesArea(): bool
    {
        return $this->usesArea;
    }

    public function setUsesArea(bool $usesArea): void
    {
        $this->usesArea = $usesArea;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}
