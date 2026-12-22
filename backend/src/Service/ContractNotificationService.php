<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Entity\Contract;
use App\Entity\NotificationType;
use App\Entity\User;
use App\Notification\ContractNotificationEvent;
use App\Notification\NotificationChannel;
use App\Notification\NotificationKind;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ContractNotificationService
{
    /** @param list<string> $channels */
    public function __construct(
        private EntityManagerInterface $em,
        private ContractService $contracts,
        private NotificationService $notifications,
        private NotificationTypeService $types,
        #[Autowire('%env(csv:NOTIFICATION_CHANNELS)%')]
        private array $channels,
    ) {
    }

    public function generate(?\DateTimeImmutable $today = null, ?RoleCalendarService $calendar = null): int
    {
        $today = ($today ?? new \DateTimeImmutable('today'))->setTime(0, 0);
        $channels = [NotificationChannel::Db, ...array_map(static fn (string $channel): NotificationChannel => NotificationChannel::from(trim($channel)), $this->channels)];
        $rules = $this->types->activeContractConfigurations();
        $unsignedType = $this->types->configuration(NotificationKind::UnsignedContract);
        if ([] === $rules['shared'] && [] === $rules['custom'] && !$unsignedType?->isActive()) {
            return 0;
        }
        $records = $this->em->getRepository(Contract::class)->createQueryBuilder('c')
            ->andWhere('c.expiryDate >= :today')->andWhere('c.annulmentDate IS NULL OR c.annulmentDate >= :today')
            ->setParameter('today', $today)->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
        $created = 0;
        $recipients = [];
        $sharedSettings = array_map(static fn (NotificationType $rule): array => [$rule], $rules['shared']);
        if ($unsignedType?->isActive()) {
            $sharedSettings[NotificationKind::UnsignedContract->code()] = [$unsignedType];
        }

        foreach ($records as $record) {
            $settings = $sharedSettings;
            foreach ($rules['custom'][$record->getContractType()->getId()] ?? [] as $kind => $rule) {
                $settings[$kind][] = $rule;
            }
            $end = $this->contracts->effectiveEnd($record);
            if ($end < $record->getContractDate()) {
                continue;
            }
            $events = [['kind' => ContractNotificationEvent::Expiry->value, 'date' => $end, 'title' => 'Заканчивается договор № '.$record->getContractNum()]];
            if (!$record->isSigned() && $record->getContractDate() >= $today) {
                $events[] = [
                    'kind' => ContractNotificationEvent::Signing->value,
                    'date' => $record->getContractDate(),
                    'title' => 'Подписать договор № '.$record->getContractNum(),
                ];
            }
            if ($unsignedType?->isActive() && !$record->isSigned() && $record->getContractDate() <= $today) {
                $elapsedDays = (int) $record->getContractDate()->diff($today)->days;
                $periodDays = intdiv($elapsedDays, $unsignedType->getDays()) * $unsignedType->getDays();
                $occurrence = $record->getContractDate()->modify('+'.$periodDays.' days');
                $events[] = [
                    'kind' => NotificationKind::UnsignedContract->code(),
                    'date' => $occurrence,
                    'title' => 'Не подписан договор № '.$record->getContractNum(),
                    'message' => 'Срок действия договора начался '.$record->getContractDate()->format('d.m.Y').', но договор № '.$record->getContractNum().' ещё не подписан.',
                ];
            }
            $anchor = $record->getIncreaseDate();
            if (null !== $anchor && $anchor != $record->getLastIndexationDate() && $anchor >= $today && $anchor >= $record->getContractDate() && $anchor <= $end) {
                $events[] = ['kind' => ContractNotificationEvent::Indexation->value, 'date' => $anchor, 'title' => 'Индексация договора № '.$record->getContractNum()];
            }
            $indexationRules = $settings[ContractNotificationEvent::Indexation->value] ?? [];
            $reminder = [] === $indexationRules ? null : $this->contracts->reminderDate($record, $today);
            while (null !== $reminder && array_any($indexationRules, fn (NotificationType $rule): bool => $this->types->notificationDate($rule, $reminder) <= $today)) {
                $events[] = ['kind' => ContractNotificationEvent::Indexation->value, 'date' => $reminder, 'title' => 'Индексация договора № '.$record->getContractNum()];
                $reminder = $this->contracts->reminderDate($record, $reminder->modify('+1 day'));
            }
            foreach ($events as $event) {
                $deliveries = $this->scheduledRecipients(
                    $settings[$event['kind']] ?? [],
                    $event['date'],
                    $today,
                    NotificationKind::UnsignedContract->code() === $event['kind'],
                    $recipients,
                );
                if (null === $deliveries) {
                    continue;
                }
                $key = $event['kind'].':'.$record->getId().':'.$event['date']->format('Y-m-d');
                $path = '/contracts/'.$record->getId();
                $message = ($event['message'] ?? $event['title'].'. Дата: '.$event['date']->format('d.m.Y').'.')
                    .' Объект: '.$record->getSpace()->getObject()->getName().'. Арендатор: '.$record->getRenter()->getName().'.';

                if (null !== $calendar) {
                    if (NotificationKind::ContractExpiry->code() === $event['kind']
                        && $record->getAnnulmentDate() != $end
                        && $this->contracts->hasSuccessorAfterEnd($record)) {
                        continue;
                    }

                    $payload = $this->notifications->calendarReminder($event['kind'], $event['title'], $message, $event['date'], $path);
                    if (in_array($event['kind'], [ContractNotificationEvent::Expiry->value, ContractNotificationEvent::Indexation->value], true)) {
                        $payload['calendarLabel'] = $this->contracts->calendarActionLabel($record, $payload['category']);
                    }
                    $created += $this->em->getConnection()->transactional(function () use ($calendar, $key, $event, $record, $payload, $deliveries, $message, $path, $channels): int {
                        $termination = 'contract-termination' === $payload['category'];
                        $id = $calendar->publishNew(
                            CalendarScope::Lawyer,
                            $key,
                            $termination ? 'contract.termination' : $event['kind'],
                            'contract',
                            $record->getId(),
                            $payload,
                        );
                        $created = null !== $id;
                        if ($termination) {
                            return (int) $created;
                        }

                        $publication = $created ? null : $calendar->pendingPublication($key);
                        if (!$created && null === $publication) {
                            return 0;
                        }

                        $notificationKey = 'personal:'.($id ?? $publication['id']);
                        foreach ($deliveries as ['user' => $recipient, 'date' => $scheduled]) {
                            // Existing calendar entries have already passed their initial send window.
                            if (null !== $publication && $scheduled <= $publication['createdOn']) {
                                continue;
                            }
                            $this->send($recipient, $notificationKey, $scheduled, $event, $message, $path, $channels);
                        }

                        return (int) $created;
                    });
                    continue;
                }

                foreach ($deliveries as ['user' => $recipient, 'date' => $scheduled]) {
                    $created += (int) $this->send($recipient, $key, $scheduled, $event, $message, $path, $channels);
                }
            }
        }

        return $created;
    }

    /**
     * @param list<NotificationType> $rules
     * @param array<int, list<User>> $recipients
     *
     * @return array<int, array{user: User, date: string}>|null
     */
    private function scheduledRecipients(array $rules, \DateTimeImmutable $due, \DateTimeImmutable $today, bool $repeat, array &$recipients): ?array
    {
        $deliveries = null;
        foreach ($rules as $rule) {
            $scheduled = $repeat ? $due : $this->types->notificationDate($rule, $due);
            if ($scheduled > $today) {
                continue;
            }

            $deliveries ??= [];
            $day = $scheduled->format('Y-m-d');
            foreach ($recipients[$rule->getId()] ??= $this->types->recipients($rule) as $recipient) {
                $id = $recipient->getId();
                // If several lead dates have passed, send the latest reminder for this recipient.
                if (!isset($deliveries[$id]) || $deliveries[$id]['date'] < $day) {
                    $deliveries[$id] = ['user' => $recipient, 'date' => $day];
                }
            }
        }

        return $deliveries;
    }

    /**
     * @param array{kind: string, title: string, date: \DateTimeImmutable, message?: string} $event
     * @param list<NotificationChannel>                                                      $channels
     */
    private function send(User $recipient, string $key, string $scheduled, array $event, string $message, string $path, array $channels): bool
    {
        $scheduledKey = $key.':'.$scheduled;
        $exists = $this->em->getConnection()->fetchOne(
            'SELECT 1 FROM notifications WHERE user_id = ?
               AND (deduplication_key = ? OR (deduplication_key = ? AND created_at >= CAST(? AS DATE)))',
            [$recipient->getId(), $scheduledKey, $key, $scheduled],
        );
        if (false !== $exists) {
            return false;
        }

        $this->notifications->notify(
            $recipient,
            $event['kind'],
            $event['title'],
            $message,
            $event['date'],
            $path,
            $channels,
            $scheduledKey,
        );

        return true;
    }
}
