<?php

declare(strict_types=1);

namespace App\Dto;

final readonly class PersonalCalendarEventView implements \JsonSerializable
{
    /**
     * @param array{id: int, name: string}|null                              $responsible
     * @param array{userId: int, userName: string, completedAt: string}|null $completion
     */
    public function __construct(
        private int $eventId,
        private string $title,
        private string $description,
        private ?string $color,
        private string $date,
        private bool $canEdit,
        private ?array $responsible = null,
        private bool $canComplete = false,
        private ?array $completion = null,
        private ?string $createdByName = null,
        private ?string $createdAt = null,
    ) {
    }

    public function jsonSerialize(): array
    {
        $event = [
            'id' => 'personal-'.$this->eventId,
            'personalEventId' => $this->eventId,
            'scope' => 'personal',
            'title' => $this->title,
            'description' => $this->description,
            'color' => $this->color,
            'category' => 'personal',
            'start' => $this->date,
            'allDay' => true,
            'links' => [],
            'canEdit' => $this->canEdit,
            'responsible' => $this->responsible,
        ];
        if (null !== $this->createdByName) {
            $event['createdByName'] = $this->createdByName;
        }
        if (null !== $this->createdAt) {
            $event['createdAt'] = $this->createdAt;
        }
        if ($this->canComplete || null !== $this->completion || null !== $this->responsible) {
            $event['status'] = null === $this->completion ? 'pending' : 'completed';
            $event['canComplete'] = $this->canComplete && null === $this->completion;
            $event['completion'] = null === $this->completion ? null : [
                'kind' => null === $this->responsible ? 'personal.event' : 'personal.assignment',
                'subjectType' => 'personal_calendar_event',
                'subjectId' => $this->eventId,
                ...$this->completion,
            ];
        }

        return $event;
    }
}
