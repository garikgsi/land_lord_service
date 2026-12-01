<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'object_egrn_files')]
#[ORM\Index(name: 'idx_egrn_object_date', columns: ['object_id', 'document_date', 'id'])]
#[ORM\Index(name: 'idx_egrn_author', columns: ['author_id'])]
class ObjectEgrnFile
{
    use HasDeletion;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'object_id', nullable: false, onDelete: 'RESTRICT')]
        public readonly RentalObject $object,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'author_id', nullable: false, onDelete: 'RESTRICT')]
        public readonly User $author,
        #[ORM\Column(name: 'document_date', type: Types::DATE_IMMUTABLE)]
        public private(set) \DateTimeImmutable $date,
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $name,
        #[ORM\Column(name: 'storage_name', type: Types::TEXT, unique: true)]
        public readonly string $storageName,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function canDelete(User $user, bool $admin): bool
    {
        return $admin || $this->author === $user || (null !== $user->getId() && $this->author->getId() === $user->getId());
    }
}
