import type { ContractPaymentOrder, ContractPaymentPeriod } from './Contract';

export interface Tax {
  id: number;
  name: string;
  period: ContractPaymentPeriod;
  periodId: number;
  paymentOrder: ContractPaymentOrder;
  paymentDueDay: number | null;
  paymentDueLastDay: boolean;
  periodLocked: boolean;
}

export interface TaxList {
  items: Tax[];
  canCreateTypes: boolean;
  canEditTypes: boolean;
  today: string;
}

