import type { ContractPaymentOrder, ContractPaymentPeriod, ContractUtilityPayment } from './Contract';

export interface ContractHistoryState {
  contractNum: string;
  square: string;
  contractDate: string;
  expiryDate: string;
  monthlyPayment: string;
  paymentOrder: ContractPaymentOrder;
  paymentPeriod: ContractPaymentPeriod;
  paymentDueDay: number | null;
  utilityPayment: ContractUtilityPayment;
  indexationOnRenewal: boolean;
  securityPayment: string;
  annulmentDate: string | null;
  lastIndexationDate: string | null;
  increaseDate: string | null;
  increasePercent: string | null;
  increaseIntervalMonths: number | null;
  renter: { id: number; name: string };
  landLord: { id: number; name: string };
  contractTypeId: number;
}

export interface ContractHistory {
  id: number;
  type:
    | 'created'
    | 'amendment'
    | 'termination'
    | 'indexation'
    | 'accrual_created'
    | 'accrual_recalculated'
    | 'accrual_corrected'
    | 'deposit_recalculated'
    | 'accrual_deleted'
    | 'utility_accrual_deleted'
    | 'discount_applied'
    | 'holiday_granted'
    | 'payment_recorded'
    | 'payment_cancelled'
    | 'accrual_restored'
    | 'deposit_charged'
    | 'deposit_received'
    | 'wallet_credited'
    | 'wallet_credit_cancelled'
    | 'deposit_credited'
    | 'deposit_receipt_cancelled'
    | 'deposit_credit_cancelled'
    | 'utility_accrual_created'
    | 'utility_partial_payment'
    | 'utility_full_payment'
    | 'utility_accrual_cancelled';
  validFrom: string | null;
  validTo: string | null;
  current: boolean;
  previousData: Partial<ContractHistoryState>;
  nextData: Partial<ContractHistoryState>;
  actor: { id: number; name: string; email: string } | null;
  details: {
    periodMonth: string | null;
    amount: `${number}` | null;
    previousAmount: `${number}` | null;
    paymentDate: string | null;
    percentage: `${number}` | null;
  } | null;
}
