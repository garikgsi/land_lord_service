<?php

declare(strict_types=1);

namespace App\Service;

use App\Calendar\CalendarScope;
use App\Entity\ContractPaymentPeriod;
use App\Entity\NotificationType;
use App\Entity\ObjectTax;
use App\Notification\NotificationChannel;
use App\Notification\NotificationKind;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class ObjectTaxNotificationService
{
    public function __construct(
        private EntityManagerInterface $em,
        private ObjectTaxService $assignments,
        private ObjectTaxAccrualService $accruals,
        private ObjectTaxPaymentService $payments,
        private RoleCalendarService $calendar,
        private NotificationTypeService $types,
        private NotificationService $notifications,
        #[Autowire('%env(csv:NOTIFICATION_CHANNELS)%')]
        private array $channels,
    ) {
    }

    public function generate(NotificationType $type): int
    {
        $today = $this->payments->today();
        $created = 0;
        foreach ($this->assignments->list() as $assignment) {
            if (!$assignment->active || $assignment->isDeleted() || $assignment->validFrom > $today) {
                continue;
            }

            $created += $this->em->getConnection()->transactional(function () use ($assignment, $today): int {
                $this->em->refresh($assignment, LockMode::PESSIMISTIC_WRITE);
                $periods = $this->accruals->periods($assignment, $this->accruals->byObjectTax([$assignment])[$assignment->id] ?? [], $today);
                $created = 0;
                foreach ($periods as $period) {
                    if (null !== $period->accrual || $period->expectedOn > $today) {
                        continue;
                    }

                    $created += $this->calendar->publish(
                        CalendarScope::Accountant,
                        ObjectTaxAccrualService::creationEventKey($assignment, $period->periodStart),
                        ObjectTaxAccrualService::CREATION_EVENT,
                        'object-tax',
                        $assignment->id,
                        $this->event($assignment, $period->periodStart, $period->expectedOn, 'object-tax-accrual', 'Начислить'),
                    );
                }

                return $created;
            });
        }

        return $created + ($type->isActive() ? $this->publishPayments($type, $today) : 0);
    }

    private function publishPayments(NotificationType $type, \DateTimeImmutable $today): int
    {
        $kind = NotificationKind::ObjectTaxPayment->code();
        $recipients = $this->types->recipients($type);
        $channels = array_map(static fn (string $channel): NotificationChannel => NotificationChannel::from(trim($channel)), $this->channels);
        $created = 0;
        foreach ($this->accruals->dueBetween($today, $today->modify('+'.$type->getDays().' days')) as $accrual) {
            $created += $this->em->getConnection()->transactional(function () use ($accrual, $today, $kind, $recipients, $channels): int {
                $this->em->lock($accrual, LockMode::PESSIMISTIC_WRITE);
                if (!$this->payments->hasOutstandingBalance($accrual, $today)) {
                    return 0;
                }

                $assignment = $accrual->objectTax;
                $due = $accrual->paymentDueDate;
                $event = $this->event($assignment, $accrual->periodStart, $due, 'object-tax-payment', 'Оплатить');
                $id = $this->calendar->publishNew(
                    CalendarScope::Accountant,
                    $kind.':'.$accrual->id,
                    $kind,
                    'object-tax-accrual',
                    $accrual->id,
                    $event,
                );
                if (null === $id) {
                    return 0;
                }

                $path = $assignment->isDeleted() ? '/object-tax-accruals' : '/objects/'.$assignment->object->getId();
                foreach ($recipients as $recipient) {
                    $this->notifications->notify($recipient, $kind, $event['title'], $event['title'], $due, $path, $channels, 'personal:'.$id);
                }

                return 1;
            });
        }

        return $created;
    }

    /** @return array{title: string, summary: string, start: string, allDay: bool, category: string, description: string, links: list<array{path: string, label: string}>} */
    private function event(ObjectTax $assignment, \DateTimeImmutable $period, \DateTimeImmutable $date, string $category, string $action): array
    {
        $periodLabel = match ($assignment->tax->period->calendarPeriod()) {
            ContractPaymentPeriod::Year => $period->format('Y').' год',
            ContractPaymentPeriod::Quarter => (intdiv((int) $period->format('n') - 1, 3) + 1).'-й квартал '.$period->format('Y'),
            ContractPaymentPeriod::Month => [
                'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
                'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь',
            ][(int) $period->format('n') - 1].' '.$period->format('Y'),
        };
        $object = $assignment->object;
        $title = sprintf(
            '%s %s за %s по объекту %s%s',
            $action,
            $assignment->tax->name,
            $periodLabel,
            $object->getName(),
            'object-tax-accrual' === $category ? '.' : '',
        );
        $link = $assignment->isDeleted()
            ? ['path' => '/object-tax-accruals', 'label' => 'Имущественные начисления']
            : ['path' => '/objects/'.$object->getId().'?tab=expenses', 'label' => 'Имущество объекта'];

        return [
            'title' => $title,
            'summary' => $title,
            'start' => $date->format('Y-m-d'),
            'allDay' => true,
            'category' => $category,
            'description' => 'Срок: '.$date->format('d.m.Y').'.',
            'links' => [$link],
        ];
    }
}
