<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\NotificationListQuery;
use App\Entity\Contract;
use App\Entity\Notification;
use App\Entity\RentalObject;
use App\Entity\UnityProviderContract;
use App\Entity\User;
use App\Notification\ContractNotificationEvent;
use App\Notification\NotificationChannel;
use App\Notification\NotificationKind;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class NotificationService
{
    public function __construct(
        private EntityManagerInterface $em,
        private NotificationDeliveryService $deliveries,
        private ServiceSettingsService $settings,
        private ContractService $contracts,
        private RoleCalendarService $roleCalendar,
    ) {
    }

    /** @param list<NotificationChannel> $channels First creation wins for a deduplication key. */
    public function notify(
        User $recipient,
        string $kind,
        string $title,
        string $message,
        ?\DateTimeImmutable $dueDate = null,
        ?string $sourcePath = null,
        array $channels = [NotificationChannel::Db],
        ?string $deduplicationKey = null
    ): Notification {
        if (null === $recipient->getId() || '' === trim($title) || '' === trim($message) || '' === trim($kind) || strlen($kind) > 80) {
            throw new \InvalidArgumentException('A persisted recipient, kind, title and message are required.');
        }
        if (null !== $deduplicationKey && ('' === $deduplicationKey || strlen($deduplicationKey) > 190)) {
            throw new \InvalidArgumentException('Invalid notification deduplication key.');
        }
        if (null !== $sourcePath && (strlen($sourcePath) > 255 || !preg_match('~^/(?!/)[a-zA-Z0-9/_-]*$~D', $sourcePath))) {
            throw new \InvalidArgumentException('The source must be an internal application path.');
        }
        if ([] === $channels || array_any($channels, static fn ($channel): bool => !$channel instanceof NotificationChannel)) {
            throw new \InvalidArgumentException('Choose supported notification channels.');
        }

        return $this->em->getConnection()->transactional(function () use ($recipient, $kind, $title, $message, $dueDate, $sourcePath, $channels, $deduplicationKey): Notification {
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            $timestamp = $now->format('Y-m-d H:i:s.u');
            $id = $this->em->getConnection()->fetchOne(
                'INSERT INTO notifications (user_id, kind, title, message, source_path, deduplication_key, due_date, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT (user_id, deduplication_key) DO NOTHING RETURNING id',
                [$recipient->getId(), $kind, trim($title), trim($message), $sourcePath, $deduplicationKey, $dueDate?->format('Y-m-d'), $timestamp],
            );
            if (false === $id) {
                $id = $this->em->getConnection()->fetchOne('SELECT id FROM notifications WHERE user_id = ? AND deduplication_key = ?', [$recipient->getId(), $deduplicationKey]);
            } else {
                $this->deliveries->enqueue((int) $id, $channels, $now, str_starts_with($deduplicationKey ?? '', 'personal:'));
            }

            return $this->em->find(Notification::class, (int) $id);
        });
    }

    public function present(Notification $record): array
    {
        return [
            'id' => $record->getId(), 'kind' => $record->getKind(),
            'title' => $record->getTitle(), 'message' => $record->getMessage(),
            'sourcePath' => $record->getSourcePath(), 'taskPath' => $record->getTaskPath(), 'dueDate' => $record->getDueDate()?->format('Y-m-d'),
            'createdAt' => $record->getCreatedAt()->format('Y-m-d\TH:i:s.u\Z'),
            'readAt' => $record->getReadAt()?->format('Y-m-d\TH:i:s.u\Z'),
        ];
    }

    public function owned(int $id, User $user): Notification
    {
        $record = $this->visibleFor($user)->andWhere('n.id = :id')->setParameter('id', $id)
            ->getQuery()->getOneOrNullResult() ?? throw new NotFoundHttpException('Уведомление не найдено.');
        $this->em->refresh($record);

        return $record;
    }

    public function unreadCount(User $user): int
    {
        return (int) $this->visibleFor($user)->select('COUNT(n.id)')->andWhere('n.readAt IS NULL')->getQuery()->getSingleScalarResult();
    }

    public function list(User $user, NotificationListQuery $input): array
    {
        $query = $this->visibleFor($user);
        if ('unread' === $input->status) {
            $query->andWhere('n.readAt IS NULL');
        }
        if ('' !== trim($input->query)) {
            $query->andWhere('LOWER(n.title) LIKE :query OR LOWER(n.message) LIKE :query')
                ->setParameter('query', '%'.mb_strtolower(trim($input->query)).'%');
        }
        $total = (int) (clone $query)->select('COUNT(n.id)')->getQuery()->getSingleScalarResult();
        ListSort::apply($query, $input->sort, ['title' => 'LOWER(n.title)', 'dateLabel' => 'n.createdAt', 'dueLabel' => 'n.dueDate', 'readAt' => 'CASE WHEN n.readAt IS NULL THEN 0 ELSE 1 END']);
        $items = $query->addOrderBy('n.createdAt', 'DESC')->addOrderBy('n.id', 'DESC')
            ->setFirstResult(($input->page - 1) * $input->pageSize)->setMaxResults($input->pageSize)->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return ['items' => array_map($this->present(...), $items), 'total' => $total, 'page' => $input->page, 'pageSize' => $input->pageSize];
    }

    public function markRead(int $id, User $user): Notification
    {
        $record = $this->owned($id, $user);
        $this->em->getConnection()->executeStatement(
            "UPDATE notifications SET read_at = clock_timestamp() AT TIME ZONE 'UTC' WHERE id = ? AND user_id = ? AND read_at IS NULL",
            [$id, $user->getId()],
        );
        $this->em->refresh($record);

        return $record;
    }

    public function markAllRead(User $user): void
    {
        $sql = "UPDATE notifications SET read_at = clock_timestamp() AT TIME ZONE 'UTC' WHERE user_id = ? AND read_at IS NULL";
        $parameters = [$user->getId()];
        if (!$this->settings->meterReadingsEnabled()) {
            $sql .= ' AND kind <> ?';
            $parameters[] = NotificationKind::MeterReading->code();
        }
        if ($this->roleCalendar->isAvailable()) {
            $kinds = NotificationKind::legacyCalendarCodes();
            $sql .= " AND (deduplication_key LIKE 'personal:%' OR kind NOT IN (".implode(', ', array_fill(0, count($kinds), '?')).'))';
            $parameters = [...$parameters, ...$kinds];
        }
        $this->em->getConnection()->executeStatement($sql, $parameters);
    }

    public function calendar(User $user, \DateTimeImmutable $start, \DateTimeImmutable $end): array
    {
        $records = $this->visibleFor($user)->andWhere('n.dueDate >= :start AND n.dueDate < :end')
            ->setParameter('start', $start)->setParameter('end', $end)
            ->orderBy('n.dueDate', 'ASC')->addOrderBy('n.id', 'ASC')->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();

        return array_map($this->calendarEvent(...), $records);
    }

    private function calendarEvent(Notification $record): array
    {
        return [
            'id' => 'notification-'.$record->getId(),
            'url' => '/notifications/'.$record->getId(),
            'color' => null === $record->getReadAt() ? '#206bc4' : '#2fb344',
            'notificationId' => $record->getId(), 'status' => null === $record->getReadAt() ? 'pending' : 'completed',
            ...$this->calendarReminder($record->getKind(), $record->getTitle(), $record->getMessage(), $record->getDueDate(), $record->getSourcePath()),
        ];
    }

    public function calendarReminder(string $kind, string $title, string $message, \DateTimeImmutable $dueDate, ?string $source): array
    {
        $category = match ($kind) {
            NotificationKind::ContractExpiry->code(), NotificationKind::SupplierContractExpiry->code() => 'contract-renewal',
            NotificationKind::ContractIndexation->code() => 'contract-indexation',
            NotificationKind::UnsignedContract->code(), ContractNotificationEvent::Signing->value => 'contract-signing',
            NotificationKind::MeterReading->code() => 'meter-reading',
            NotificationKind::MeterVerification->code() => 'meter-verification',
            NotificationKind::ObjectTaxPayment->code() => 'object-tax-payment',
            default => 'other',
        };
        $calendarLabel = ['text' => $title];
        $links = null === $source ? [] : [['path' => $source, 'label' => 'Связанная запись']];
        if (null !== $source && preg_match('~^/contracts/([1-9][0-9]*)$~D', $source, $matches)) {
            $contract = $this->em->find(Contract::class, (int) $matches[1]);
            if (null !== $contract) {
                $links = $this->contracts->calendarLinks($contract);
                $action = match ($kind) {
                    NotificationKind::ContractExpiry->code() => 'Заканчивается договор',
                    NotificationKind::ContractIndexation->code() => 'Индексация договора № '.$contract->getContractNum(),
                    NotificationKind::UnsignedContract->code() => 'Не подписан договор',
                    ContractNotificationEvent::Signing->value => 'Подписать договор',
                    default => null,
                };
                if (null !== $action) {
                    $calendarLabel = [
                        'text' => $action.' '.$contract->getRenter()->getName(),
                        'objectName' => $contract->getSpace()->getObject()->getName(),
                    ];
                }
                if (NotificationKind::ContractExpiry->code() === $kind && $contract->getAnnulmentDate() == $dueDate && $contract->getEffectiveEnd() == $dueDate) {
                    $category = 'contract-termination';
                }
            }
        } elseif (null !== $source && preg_match('~^/unity-provider-contracts/([1-9][0-9]*)$~D', $source, $matches)) {
            $contract = $this->em->find(UnityProviderContract::class, (int) $matches[1]);
            if (null !== $contract) {
                $object = $contract->getObject();
                if (NotificationKind::SupplierContractExpiry->code() === $kind) {
                    $calendarLabel = [
                        'text' => 'Продление договора: '.$contract->getUnityProvider()->getName(),
                        'objectName' => $object->getName(),
                    ];
                }
                $links = [
                    ['path' => $source, 'label' => 'Договор поставщика'.(null === $contract->getContractNum() ? '' : ' № '.$contract->getContractNum())],
                    ['path' => '/objects/'.$object->getId(), 'label' => $object->getName()],
                ];
            }
        } elseif (null !== $source && preg_match('~^/objects/([1-9][0-9]*)$~D', $source, $matches)) {
            $object = $this->em->find(RentalObject::class, (int) $matches[1]);
            if (null !== $object) {
                $links = [['path' => $source, 'label' => $object->getName()]];
                if (NotificationKind::MeterReading->code() === $kind) {
                    $calendarLabel = ['text' => 'Передать показания', 'objectName' => $object->getName()];
                    // Use the communications recorded when the reminder was sent.
                    if (preg_match('/^Счётчики без показаний за [0-9]{2}\.[0-9]{4}:\R(.+)$/msu', $message, $details)
                        && preg_match_all('/^([^\r\n]+) — [1-9][0-9]*\r?$/mu', $details[1], $communications)) {
                        $calendarLabel = [
                            'text' => 'Передать показания', 'communication' => implode(', ', $communications[1]),
                            'objectName' => $object->getName(),
                        ];
                    }
                }
            }
        }

        return [
            'title' => 'Уведомление: '.$title, 'summary' => $title,
            'start' => $dueDate->format('Y-m-d'), 'allDay' => true,
            'category' => $category, 'calendarLabel' => $calendarLabel,
            'description' => $message, 'links' => $links,
        ];
    }

    private function visibleFor(User $user): QueryBuilder
    {
        $query = $this->em->getRepository(Notification::class)->createQueryBuilder('n')
            ->andWhere('n.user = :user')->setParameter('user', $user);
        if ($this->roleCalendar->isAvailable()) {
            $query->andWhere("(n.deduplicationKey LIKE 'personal:%' OR n.kind NOT IN (:roleKinds))")->setParameter('roleKinds', NotificationKind::legacyCalendarCodes());
        }
        if (!$this->settings->meterReadingsEnabled()) {
            $query->andWhere('n.kind <> :readingKind')->setParameter('readingKind', NotificationKind::MeterReading->code());
        }

        return $query;
    }
}
