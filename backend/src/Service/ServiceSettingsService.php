<?php

declare(strict_types=1);

namespace App\Service;

use App\Dto\UtilityPaymentSettings;
use App\Entity\ContractPaymentOrder;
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

    public function utilityPayment(): UtilityPaymentSettings
    {
        if (!$this->utilityPaymentAvailable()) {
            return new UtilityPaymentSettings(ContractPaymentOrder::Credit, 18);
        }

        $row = $this->em->getConnection()->fetchAssociative('SELECT utility_payment_order, utility_payment_due_day FROM service_settings WHERE id = 1');

        return new UtilityPaymentSettings(
            ContractPaymentOrder::from($row['utility_payment_order']),
            null === $row['utility_payment_due_day'] ? null : (int) $row['utility_payment_due_day'],
        );
    }

    public function updateUtilityPayment(UtilityPaymentSettings $input): void
    {
        if (!$this->utilityPaymentAvailable()) {
            throw new ConflictHttpException('Обновите базу данных, чтобы сохранять настройки расчёта коммуналки.');
        }

        $this->em->getConnection()->update('service_settings', [
            'utility_payment_order' => $input->paymentOrder->value,
            'utility_payment_due_day' => $input->paymentDueDay,
        ], ['id' => 1]);
    }

    private function utilityPaymentAvailable(): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT EXISTS (SELECT 1 FROM pg_attribute WHERE attrelid = to_regclass('service_settings') AND attname = 'utility_payment_order' AND NOT attisdropped)");
    }

    private function isAvailable(): bool
    {
        return (bool) $this->em->getConnection()->fetchOne("SELECT to_regclass('service_settings') IS NOT NULL");
    }
}
