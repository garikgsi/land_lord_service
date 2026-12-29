<?php

declare(strict_types=1);

namespace App\Notification;

enum NotificationKind: int
{
    case ContractExpiry = 1;
    case ContractIndexation = 2;
    case MeterReading = 3;
    case SupplierContractExpiry = 4;
    case UnsignedContract = 5;
    case ObjectTaxPayment = -1;
    case MeterVerification = -2;

    /** @return list<string> */
    public static function legacyCalendarCodes(): array
    {
        return [
            ...array_map(
                static fn (self $kind): string => $kind->code(),
                array_filter(self::cases(), static fn (self $kind): bool => self::MeterVerification !== $kind),
            ),
            ContractNotificationEvent::Signing->value,
        ];
    }

    public function code(): string
    {
        return match ($this) {
            self::ContractExpiry => ContractNotificationEvent::Expiry->value,
            self::ContractIndexation => ContractNotificationEvent::Indexation->value,
            self::MeterReading => 'meter.reading',
            self::MeterVerification => 'meter.verification',
            self::SupplierContractExpiry => 'supplier_contract.expiry',
            self::UnsignedContract => 'contract.unsigned',
            self::ObjectTaxPayment => 'object_tax.payment',
        };
    }
}
