import type { ContractPaymentOrder, ContractPaymentPeriod, ContractUtilityPayment } from '../models/Contract';

export interface ContractDraft {
  objectId: number | null;
  renterId: number | null;
  contractTypeId: number | null;
  isSigned: boolean;
  contractNum: string;
  contractDate: string;
  expiryDate: string;
  monthlyPayment: string;
  paymentOrder: ContractPaymentOrder;
  paymentPeriod: ContractPaymentPeriod;
  paymentDueDay: string;
  paymentDueLastDay: boolean;
  utilityPayment: ContractUtilityPayment;
  hasHoliday: boolean;
  holidayUntil: string;
  indexationOnRenewal: boolean;
  securityPayment: string;
  square: string;
  spaceName: string;
  increaseDate: string;
  increasePercent: string;
}
