<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class UserPreferenceService
{
    public const THEME = 'theme';
    public const DASHBOARD_WIDGETS = ['dashboard.debt-report', 'dashboard.accrual-report', 'dashboard.contracts'];

    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, bool|string> */
    public function read(User $user): array
    {
        if (!$this->isAvailable()) {
            return [];
        }

        $values = [];
        foreach ($this->connection->fetchAllKeyValue(
            'SELECT preference_key, preference_value FROM user_preferences WHERE user_id = ?',
            [$user->getId()],
        ) as $key => $value) {
            $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

            if (is_bool($decoded) || is_string($decoded)) {
                $values[$key] = $decoded;
            }
        }

        return $values;
    }

    public function save(User $user, string $key, mixed $value): void
    {
        if (self::THEME === $key) {
            if (!in_array($value, ['light', 'dark'], true)) {
                throw new UnprocessableEntityHttpException('Выберите светлую или тёмную тему.');
            }
        } elseif (in_array($key, self::DASHBOARD_WIDGETS, true)) {
            if (!is_bool($value)) {
                throw new UnprocessableEntityHttpException('Состояние виджета должно быть true или false.');
            }
        } else {
            throw new NotFoundHttpException('Личная настройка не найдена.');
        }

        if (!$this->isAvailable()) {
            throw new ConflictHttpException('Обновите базу данных, чтобы сохранять личные настройки.');
        }

        $this->connection->executeStatement(
            <<<'SQL'
            INSERT INTO user_preferences (user_id, preference_key, preference_value)
            VALUES (?, ?, CAST(? AS jsonb))
            ON CONFLICT (user_id, preference_key) DO UPDATE SET preference_value = excluded.preference_value
            SQL,
            [$user->getId(), $key, json_encode($value, JSON_THROW_ON_ERROR)],
        );
    }

    private function isAvailable(): bool
    {
        return (bool) $this->connection->fetchOne("SELECT to_regclass('user_preferences') IS NOT NULL");
    }
}
