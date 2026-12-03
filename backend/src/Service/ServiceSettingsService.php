<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final readonly class ServiceSettingsService
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function meterReadingsEnabled(): bool
    {
        if (!$this->isAvailable()) {
            return true;
        }

        return (bool) $this->em->getConnection()->fetchOne('SELECT meter_readings_enabled FROM service_settings WHERE id = 1');
    }

    public function update(bool $meterReadingsEnabled): void
    {
        if (!$this->isAvailable()) {
            throw new ConflictHttpException('Обновите базу данных, чтобы сохранять настройки сервиса.');
        }

        $this->em->getConnection()->executeStatement(
            'UPDATE service_settings SET meter_readings_enabled = ? WHERE id = 1',
            [$meterReadingsEnabled],
            [ParameterType::BOOLEAN],
        );
    }

    private function isAvailable(): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT to_regclass('service_settings') IS NOT NULL");
    }
}
