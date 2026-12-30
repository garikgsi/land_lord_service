import type { Space } from './Space';
import type { Renter } from './Renter';
import type { LandLord } from './LandLord';
import type { ContractType } from './ContractType';

export type ContractUtilityPayment = 'agent' | 'variable' | 'independent' | 'not_accrued';

export type ContractPaymentOrder = 'advance' | 'credit';
export type ContractPaymentPeriod = 'month' | 'quarter' | 'year';

export type ContractStatus = 'active' | 'upcoming' | 'finished' | 'cancelled';

export interface ContractAttentionDates {
  expiry: string | null;
  indexation: string | null;
}

export interface SecurityDepositBalance {
  missing: boolean;
  charged: `${number}`;
  debt: `${number}`;
  available: `${number}`;
}

export interface Contract {
  isDeleted?: boolean;
  id: number;
  validFrom: string | null;
  isSigned: boolean;
  contractNum: string;
  contractDate: string;
  expiryDate: string;
  annulmentDate: string | null;
  effectiveEnd: string;
  monthlyPayment: string;
  paymentOrder: ContractPaymentOrder;
  paymentPeriod: ContractPaymentPeriod;
  paymentDueDay: number | null;
  paymentDueLastDay: boolean;
  paymentDueDate: string | null;
  utilityPayment: ContractUtilityPayment;
  hasHoliday: boolean;
  holidayUntil: string | null;
  indexationOnRenewal: boolean;
  securityPayment: string;
  walletBalance?: string;
  securityBalance?: SecurityDepositBalance | null;
  lastIndexationDate: string | null;
  increaseDate: string | null;
  increasePercent: string | null;
  increaseIntervalMonths: number | null;
  nextIndexationReminderDate: string | null;
  space: Space;
  renter: Renter;
  landLord: LandLord;
  contractType: ContractType;
  status: ContractStatus;
  canRecontract: boolean;
  attentionDates: ContractAttentionDates;
}
