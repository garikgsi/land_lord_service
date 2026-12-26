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
    public const DASHBOARD_WIDGETS = [
        'dashboard.debt-report', 'dashboard.accrual-report', 'dashboard.object-tax-accruals',
        'dashboard.contracts', 'dashboard.meter-verifications',
    ];

    private const TABLES = [
        'accrual-detail', 'accrual-types', 'accruals', 'admin-users', 'contract-accruals', 'contract-files',
        'contract-history', 'contract-meters', 'contract-types', 'contracts', 'dashboard-accruals',
        'dashboard-contracts', 'dashboard-debts', 'dashboard-meter-verifications', 'land-lords', 'legal-rental-contracts',
        'legal-utility-contracts',
        'meter-readings', 'meter-verifications', 'meters', 'notification-types', 'notifications',
        'object-contracts', 'object-egrn-files', 'object-meters', 'object-tax-accruals-object',
        'object-tax-accruals-registry', 'object-utilities', 'objects', 'ownerships',
        'provider-contracts', 'provider-meters', 'renter-contacts', 'renters', 'space-contracts', 'space-meters',
        'taxes', 'unities', 'unity-provider-contracts', 'unity-providers',
    ];

    public function __construct(private Connection $connection)
    {
    }

    /** @return array<string, bool|int|string|list<string>> */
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

            $values[$key] = $decoded;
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
        } elseif (1 === preg_match('/^object-tax\.[1-9][0-9]{0,9}\.expanded$/D', $key)) {
            if (!is_bool($value)) {
                throw new UnprocessableEntityHttpException('Состояние обязательства должно быть true или false.');
            }
        } else {
            $this->validateTablePreference($key, $value);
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

    private function validateTablePreference(string $key, mixed $value): void
    {
        if (!preg_match('/^table\.([a-z-]+)\.(hidden-columns|sort|show-deleted|page-size)$/D', $key, $matches)
            || !in_array($matches[1], self::TABLES, true)) {
            throw new NotFoundHttpException('Личная настройка не найдена.');
        }

        $valid = match ($matches[2]) {
            'hidden-columns' => $this->validHiddenColumns($value),
            'sort' => is_string($value) && ('' === $value || 1 === preg_match('/^-?[a-zA-Z][a-zA-Z0-9]{0,40}$/D', $value)),
            'show-deleted' => is_bool($value),
            'page-size' => is_int($value) && 1 <= $value && $value <= 100,
        };
        if (!$valid) {
            throw new UnprocessableEntityHttpException('Недопустимое значение настройки таблицы.');
        }
    }

    private function validHiddenColumns(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 50) {
            return false;
        }

        foreach ($value as $column) {
            if (!is_string($column) || !preg_match('/^[a-zA-Z][a-zA-Z0-9]{0,40}$/D', $column)) {
                return false;
            }
        }

        return count($value) === count(array_unique($value));
    }

    private function isAvailable(): bool
    {
        return (bool) $this->connection->fetchOne("SELECT to_regclass('user_preferences') IS NOT NULL");
    }
}
