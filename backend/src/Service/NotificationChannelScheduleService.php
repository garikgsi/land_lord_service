<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\NotificationChannelSchedule;
use App\Dto\NotificationDeliveryWindow;
use App\Dto\PersonalNotificationScheduleChange;
use App\Entity\User;
use App\Notification\NotificationChannel;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class NotificationChannelScheduleService
{
    public function __construct(private Connection $connection)
    {
    }

    /** @return list<NotificationChannelSchedule> */
    public function list(?User $user = null): array
    {
        $this->requireStorage();
        $common = $this->connection->fetchAllKeyValue('SELECT channel, schedule FROM notification_channel_schedules');
        $personal = null === $user ? [] : $this->connection->fetchAllKeyValue(
            'SELECT channel, schedule FROM user_notification_channel_schedules WHERE user_id = ?',
            [$user->getId()],
        );

        $channels = [];
        foreach (NotificationChannel::cases() as $channel) {
            if (NotificationChannel::Db === $channel) {
                continue;
            }

            $channels[] = new NotificationChannelSchedule(
                $channel,
                match ($channel) {
                    NotificationChannel::Push => 'Push',
                    NotificationChannel::Email => 'Электронная почта',
                    default => $channel->value,
                },
                isset($common[$channel->value]) ? $this->decode($common[$channel->value]) : NotificationDeliveryWindow::standard(),
                isset($personal[$channel->value]) ? $this->decode($personal[$channel->value]) : null,
            );
        }

        return $channels;
    }

    public function saveCommon(NotificationChannel $channel, ?NotificationDeliveryWindow $schedule): void
    {
        $this->requireExternalChannel($channel);
        $this->requireStorage();
        if (null === $schedule || !$schedule->enabled) {
            throw new UnprocessableEntityHttpException('Укажите общее окно отправки.');
        }

        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO notification_channel_schedules (channel, schedule) VALUES (?, CAST(? AS jsonb))
                ON CONFLICT (channel) DO UPDATE SET schedule = notification_channel_schedules.schedule || excluded.schedule
                SQL,
            [$channel->value, $this->encode($schedule)],
        );
    }

    public function savePersonal(User $user, NotificationChannel $channel, ?NotificationDeliveryWindow $schedule): void
    {
        $this->requireExternalChannel($channel);
        $this->requireStorage();
        if (null === $schedule) {
            $this->connection->delete('user_notification_channel_schedules', [
                'user_id' => $user->getId(),
                'channel' => $channel->value,
            ]);

            return;
        }

        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO user_notification_channel_schedules (user_id, channel, schedule)
                VALUES (?, ?, CAST(? AS jsonb))
                ON CONFLICT (user_id, channel) DO UPDATE SET schedule = user_notification_channel_schedules.schedule || excluded.schedule
                SQL,
            [$user->getId(), $channel->value, $this->encode($schedule)],
        );
    }

    /** @param list<PersonalNotificationScheduleChange> $changes */
    public function savePersonalChanges(User $user, array $changes): void
    {
        $channels = array_map(static fn (PersonalNotificationScheduleChange $change) => $change->channel->value, $changes);
        if (count(array_unique($channels)) !== count($channels)) {
            throw new UnprocessableEntityHttpException('Каждый канал можно изменить один раз за запрос.');
        }

        $this->connection->transactional(function () use ($user, $changes): void {
            foreach ($changes as $change) {
                $this->savePersonal($user, $change->channel, $change->schedule);
            }
        });
    }

    private function encode(NotificationDeliveryWindow $schedule): string
    {
        // An older client can still update the time without overwriting configured days.
        return json_encode(array_filter(get_object_vars($schedule), static fn (mixed $value): bool => null !== $value), JSON_THROW_ON_ERROR);
    }

    private function decode(string $value): NotificationDeliveryWindow
    {
        $data = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

        return new NotificationDeliveryWindow(
            $data['start'],
            $data['end'],
            $data['enabled'],
            $data['weekdays'] ?? NotificationDeliveryWindow::WORKWEEK,
            $data['excludeHolidays'] ?? true,
        );
    }

    private function requireExternalChannel(NotificationChannel $channel): void
    {
        if (NotificationChannel::Db === $channel) {
            throw new NotFoundHttpException('Канал отправки не найден.');
        }
    }

    private function requireStorage(): void
    {
        if (!$this->connection->fetchOne("SELECT to_regclass('notification_channel_schedules') IS NOT NULL")) {
            throw new ConflictHttpException('Обновите базу данных, чтобы настроить расписание уведомлений.');
        }
    }
}
