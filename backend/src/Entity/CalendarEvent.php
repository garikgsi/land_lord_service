<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'personal_calendar_events')]
#[ORM\Index(name: 'idx_personal_calendar_events_date', columns: ['user_id', 'event_date', 'id'])]
#[ORM\Index(name: 'idx_personal_calendar_events_creator_date', columns: ['created_by_id', 'event_date', 'id'])]
class CalendarEvent
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
        private User $user,
        #[ORM\Column(length: 255)]
        private string $title,
        #[ORM\Column(name: 'event_date', type: Types::DATE_IMMUTABLE)]
        private \DateTimeImmutable $eventDate,
        #[ORM\Column(type: Types::TEXT, options: ['default' => ''])]
        private string $description = '',
        #[ORM\Column(length: 7, nullable: true)]
        private ?string $color = null,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(name: 'created_by_id', nullable: true, onDelete: 'SET NULL')]
        private ?User $createdBy = null,
    ) {
        $this->setColor($color);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getEventDate(): \DateTimeImmutable
    {
        return $this->eventDate;
    }

    public function setEventDate(\DateTimeImmutable $eventDate): void
    {
        $this->eventDate = $eventDate;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function setDescription(string $description): void
    {
        $this->description = $description;
    }

    public function getColor(): ?string
    {
        return $this->color;
    }

    public function setColor(?string $color): void
    {
        $this->color = null === $color ? null : strtolower($color);
    }

    public function getCreatedBy(): ?User
    {
        return $this->createdBy;
    }
}
