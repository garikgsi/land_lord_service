<?php

declare(strict_types=1);

namespace App\Event;

enum ContractHistoryAction: string
{
    case ContractVersion = 'contract_version';
    case SpaceVersion = 'space_version';
    case AccrualCreated = 'accrual_created';
    case AccrualRecalculated = 'accrual_recalculated';
    case AccrualCorrected = 'accrual_corrected';
    case DepositRecalculated = 'deposit_recalculated';
    case AccrualDeleted = 'accrual_deleted';
    case UtilityAccrualDeleted = 'utility_accrual_deleted';
    case DiscountApplied = 'discount_applied';
    case HolidayGranted = 'holiday_granted';
    case PaymentRecorded = 'payment_recorded';
    case PaymentCancelled = 'payment_cancelled';
    case AccrualRestored = 'accrual_restored';
    case DepositCharged = 'deposit_charged';
    case DepositReceived = 'deposit_received';
    case WalletCredited = 'wallet_credited';
    case WalletCreditCancelled = 'wallet_credit_cancelled';
    case DepositCredited = 'deposit_credited';
    case DepositReceiptCancelled = 'deposit_receipt_cancelled';
    case DepositCreditCancelled = 'deposit_credit_cancelled';
    case UtilityAccrualCreated = 'utility_accrual_created';
    case UtilityPartialPayment = 'utility_partial_payment';
    case UtilityFullPayment = 'utility_full_payment';
    case UtilityAccrualCancelled = 'utility_accrual_cancelled';
}
