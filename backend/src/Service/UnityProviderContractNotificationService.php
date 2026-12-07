<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Entity\UnityProviderContract;
use App\Notification\NotificationChannel;
use App\Notification\NotificationKind;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class UnityProviderContractNotificationService
{
    public function __construct(
        private EntityManagerInterface $em,
        private NotificationTypeService $types,
        private NotificationService $notifications,
        #[Autowire('%env(csv:NOTIFICATION_CHANNELS)%')]
        private array $channels,
    ) {
    }

    public function generate(?\DateTimeImmutable $today = null, ?RoleCalendarService $calendar = null): int
    {
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $type = $this->types->configuration(NotificationKind::SupplierContractExpiry);
        if (null === $type || !$type->isActive()) {
            return 0;
        }
        $recipients = null === $calendar ? $this->types->recipients($type) : [];
        if (null === $calendar && [] === $recipients) {
            return 0;
        }
        $records = $this->em->getRepository(UnityProviderContract::class)->createQueryBuilder('c')
            ->andWhere('c.expiryDate >= :today AND c.expiryDate <= :end')
            ->setParameter('today', $today)->setParameter('end', $today->modify('+'.$type->getDays().' days'))->getQuery()->getResult();
        $channels = null === $calendar
            ? array_map(static fn (string $channel): NotificationChannel => NotificationChannel::from(trim($channel)), $this->channels)
            : [];
        $created = 0;
        foreach ($records as $record) {
            $kind = NotificationKind::SupplierContractExpiry->code();
            $due = $record->getExpiryDate();
            $key = $kind.':'.$record->getId().':'.$due->format('Y-m-d');
            $title = 'Продление договора: '.$record->getUnityProvider()->getName();
            $message = $title.'. Объект: '.$record->getObject()->getName().'. Срок: '.$due->format('d.m.Y').'.';
            $path = '/unity-provider-contracts/'.$record->getId();
            if (null !== $calendar) {
                $created += $calendar->publish(
                    CalendarScope::Lawyer,
                    $key,
                    $kind,
                    'supplier-contract',
                    $record->getId(),
                    $this->notifications->calendarReminder($kind, $title, $message, $due, $path),
                );
                continue;
            }

            foreach ($recipients as $recipient) {
                if (false !== $this->em->getConnection()->fetchOne('SELECT id FROM notifications WHERE user_id = ? AND deduplication_key = ?', [$recipient->getId(), $key])) {
                    continue;
                }
                $this->notifications->notify(
                    $recipient,
                    $kind,
                    $title,
                    $message,
                    $due,
                    $path,
                    $channels,
                    $key
                );
                ++$created;
            }
        }

        return $created;
    }
}
