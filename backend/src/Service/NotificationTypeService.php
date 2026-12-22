<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\NotificationTypeInput;
use App\Entity\ContractType;
use App\Entity\NotificationType;
use App\Entity\User;
use App\Exception\InputException;
use App\Notification\NotificationKind;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;

final readonly class NotificationTypeService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function configuration(NotificationKind $kind): ?NotificationType
    {
        return $this->em->getRepository(NotificationType::class)->createQueryBuilder('n')
            ->where('n.id = :id')->setParameter('id', $kind->value)
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getOneOrNullResult();
    }

    /** @return array{shared: array<string, NotificationType>, custom: array<int, array<string, NotificationType>>} */
    public function activeContractConfigurations(): array
    {
        $rules = $this->em->getRepository(NotificationType::class)->createQueryBuilder('n')
            ->where('n.event IS NOT NULL AND n.isActive = true')
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $configurations = ['shared' => [], 'custom' => []];
        foreach ($rules as $rule) {
            $contractType = $rule->getContractType();
            $event = $rule->getEvent()->value;
            if (null === $contractType) {
                $configurations['shared'][$event] = $rule;
            } else {
                $configurations['custom'][$contractType->getId()][$event] = $rule;
            }
        }

        return $configurations;
    }

    /** @return list<User> */
    public function recipients(NotificationType $type): array
    {
        if (!$type->isActive() || [] === $type->getRoles()) {
            return [];
        }

        return array_values(array_filter(
            $this->em->getRepository(User::class)->findBy(['active' => true, 'blocked' => false]),
            static fn (User $user): bool => [] !== array_intersect($type->getRoles(), $user->getRoles()),
        ));
    }

    public function notificationDate(NotificationType $type, \DateTimeImmutable $due): \DateTimeImmutable
    {
        return $due->setTime(0, 0)->modify('-'.$type->getDays().' days');
    }

    public function present(NotificationType $type): array
    {
        return [
            'id' => $type->getId(),
            'name' => $type->getName(),
            'days' => $type->getDays(),
            'roles' => $type->getRoles(),
            'isActive' => $type->isActive(),
            'timing' => NotificationKind::UnsignedContract->value === $type->getId() ? 'repeat' : 'lead',
            'contractTypeId' => $type->getContractType()?->getId(),
            'contractTypeName' => $type->getContractType()?->getName(),
            'event' => $type->getEvent()?->value,
        ];
    }

    public function list(?string $sort = null): array
    {
        $records = $this->em->getRepository(NotificationType::class)->createQueryBuilder('n')
            ->leftJoin('n.contractType', 'c')->addSelect('c')->orderBy('n.id', 'ASC')
            ->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $items = array_map($this->present(...), $records);
        ListSort::rows($items, $sort, [
            'name' => static fn (array $item) => $item['name'],
            'contractTypeName' => static fn (array $item) => $item['contractTypeName'] ?? '',
            'dayLabel' => static fn (array $item) => $item['days'],
            'roleLabels' => static fn (array $item) => implode(', ', $item['roles']),
            'statusLabel' => static fn (array $item) => (int) $item['isActive'],
        ]);

        return ['items' => $items];
    }

    public function save(NotificationTypeInput $input, ?NotificationType $type = null): NotificationType
    {
        if (NotificationKind::UnsignedContract->value === $type?->getId() && $input->days < 1) {
            throw new InputException('days', 'Интервал повторения должен быть не меньше одного дня.');
        }

        $custom = null === $type || null !== $type->getContractType();
        if ($custom) {
            if (null === $input->contractTypeId) {
                throw new InputException('contractTypeId', 'Выберите тип договора.');
            }
            if (null === $input->event) {
                throw new InputException('event', 'Выберите событие.');
            }
            $contractType = $this->em->find(ContractType::class, $input->contractTypeId);
            if (null === $contractType || $contractType->isDeleted()) {
                throw new InputException('contractTypeId', 'Тип договора не найден.');
            }
            $existing = $this->em->getRepository(NotificationType::class)->findOneBy([
                'contractType' => $contractType, 'event' => $input->event,
            ]);
            if (null !== $existing && $existing->getId() !== $type?->getId()) {
                throw new InputException('event', 'Для этого типа договора и события уже есть уведомление.');
            }
        } elseif (null !== $input->contractTypeId || null !== $input->event) {
            throw new InputException('event', 'Для этого системного уведомления событие задано в приложении.');
        }

        if (null === $type) {
            $type = new NotificationType($input->name, $input->days, $input->roles, $input->isActive);
        } else {
            $type->configure($input->name, $input->days, $input->roles, $input->isActive);
        }
        if ($custom) {
            $type->configureEvent($contractType, $input->event);
        }

        $this->em->persist($type);
        try {
            $this->em->flush();
        } catch (UniqueConstraintViolationException) {
            throw new InputException('event', 'Для этого типа договора и события уже есть уведомление.');
        }

        return $type;
    }
}
