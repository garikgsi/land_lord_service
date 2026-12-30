import type { ContractPaymentOrder } from './Contract';

export interface UtilityPaymentSettings {
  paymentOrder: ContractPaymentOrder;
  paymentDueDay: number | null;
}

export interface ServiceSettings {
  meterReadingsEnabled: boolean;
}
